<?php

namespace App\Services\Operations;

use App\Models\PanelUpdateRun;
use App\Services\Backups\BackupRestoreManager;
use App\Services\Backups\DatabaseDumper;
use App\Services\Support\ActivityLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Self-update pipeline for the panel: pulls the configured GitHub branch,
 * installs dependencies, builds assets, runs migrations and rebuilds caches.
 * Every destructive step is preceded by a database backup and any failure
 * rolls the files and database back to the previous commit.
 */
class PanelUpdater
{
    public const CACHE_KEY = 'panel_update.remote';

    public const CACHE_ERROR_KEY = 'panel_update.error';

    private const OUTPUT_LIMIT = 30000;

    private const STEP_OUTPUT_LIMIT = 3000;

    private const BACKUP_KEEP = 5;

    public function __construct(
        private PanelUpdateAgent $agent,
        private DatabaseDumper $dumper,
        private BackupRestoreManager $restore,
        private ProcessRunner $processes,
        private ServiceAgent $services,
        private ActivityLogger $activity,
    ) {}

    public function branch(): string
    {
        return trim((string) config('panel.update_branch', 'main')) ?: 'main';
    }

    public function repo(): string
    {
        return trim((string) config('panel.update_repo', 'kazitoha/a-free-panel-for-setup-vps')) ?: 'kazitoha/a-free-panel-for-setup-vps';
    }

    public function agentAvailable(): bool
    {
        return $this->agent->available();
    }

    public function currentCommit(): ?string
    {
        $git = base_path('.git');

        if (! is_dir($git)) {
            return null;
        }

        $head = trim((string) @file_get_contents($git.'/HEAD'));

        if ($head === '') {
            return null;
        }

        $hash = $head;

        if (str_starts_with($head, 'ref: ')) {
            $ref = trim(substr($head, 5));
            $refFile = $git.'/'.$ref;
            $hash = is_file($refFile) ? trim((string) @file_get_contents($refFile)) : '';

            if ($hash === '' && is_file($git.'/packed-refs')) {
                foreach ((array) @file($git.'/packed-refs', FILE_IGNORE_NEW_LINES) as $line) {
                    if (is_string($line) && str_ends_with($line, ' '.$ref)) {
                        $hash = strtok(trim($line), ' ') ?: '';
                        break;
                    }
                }
            }
        }

        return preg_match('/^[a-f0-9]{40}$/', $hash) === 1 ? $hash : null;
    }

    public function currentShort(): ?string
    {
        $commit = $this->currentCommit();

        return $commit !== null ? substr($commit, 0, 12) : null;
    }

    /**
     * @return array{sha: string, short: string, message: string, date: ?string, url: ?string}|null
     */
    public function cachedRemote(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);

        return is_array($cached) && is_string($cached['sha'] ?? null) ? $cached : null;
    }

    public function checkError(): ?string
    {
        $error = Cache::get(self::CACHE_ERROR_KEY);

        return is_string($error) && $error !== '' ? $error : null;
    }

    public function updateAvailable(): bool
    {
        $remote = $this->cachedRemote();
        $local = $this->currentCommit();

        return $remote !== null && $local !== null && $remote['sha'] !== $local;
    }

    /**
     * Ask GitHub for the latest commit on the configured branch. Runs from the
     * web page (plain HTTP, no shell) and from the hourly CLI check.
     *
     * @return array{ok: bool, remote?: array<string, mixed>, available?: bool, error?: string}
     */
    public function checkForUpdate(): array
    {
        $url = sprintf('https://api.github.com/repos/%s/commits/%s', $this->repo(), rawurlencode($this->branch()));

        try {
            $response = Http::acceptJson()
                ->withHeaders(['User-Agent' => 'VPS-Panel'])
                ->connectTimeout(3)
                ->timeout(8)
                ->get($url);

            if (! $response->successful()) {
                throw new RuntimeException('GitHub returned HTTP '.$response->status().'.');
            }

            $json = $response->json();
            $sha = is_array($json) ? ($json['sha'] ?? null) : null;

            if (! is_string($sha) || preg_match('/^[a-f0-9]{40}$/', $sha) !== 1) {
                throw new RuntimeException('GitHub returned an invalid commit response.');
            }

            $rawMessage = is_array($json['commit'] ?? null) ? ($json['commit']['message'] ?? '') : '';
            $message = trim(explode("\n", (string) $rawMessage)[0] ?? '');
            $date = is_array($json['commit']['author'] ?? null) ? ($json['commit']['author']['date'] ?? null) : null;

            $remote = [
                'sha' => $sha,
                'short' => substr($sha, 0, 12),
                'message' => Str::limit($message, 200),
                'date' => is_string($date) ? $date : null,
                'url' => is_string($json['html_url'] ?? null) ? $json['html_url'] : null,
            ];

            Cache::put(self::CACHE_KEY, $remote, now()->addMinutes(10));
            Cache::put(self::CACHE_ERROR_KEY, null, now()->addMinutes(10));

            return [
                'ok' => true,
                'remote' => $remote,
                'available' => $this->currentCommit() !== null && $this->currentCommit() !== $sha,
            ];
        } catch (Throwable $exception) {
            $error = 'Could not check GitHub for updates: '.$exception->getMessage();
            Cache::put(self::CACHE_ERROR_KEY, $error, now()->addMinutes(10));

            return ['ok' => false, 'error' => $error];
        }
    }

    public function activeRun(): ?PanelUpdateRun
    {
        return PanelUpdateRun::query()
            ->whereIn('status', [PanelUpdateRun::STATUS_REQUESTED, PanelUpdateRun::STATUS_RUNNING])
            ->latest('id')
            ->first();
    }

    public function latestRun(): ?PanelUpdateRun
    {
        return PanelUpdateRun::query()->latest('id')->first();
    }

    /**
     * @return Collection<int, PanelUpdateRun>
     */
    public function recentRuns(int $limit = 8): Collection
    {
        return PanelUpdateRun::query()
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    public function request(string $requestedBy): PanelUpdateRun
    {
        if ($this->activeRun() !== null) {
            throw new RuntimeException('A panel update is already queued or running. Wait for it to finish.');
        }

        if (! $this->agentAvailable()) {
            throw new RuntimeException('The panel-update helper is not installed on this server.');
        }

        $run = PanelUpdateRun::query()->create([
            'requested_by' => $requestedBy !== '' ? $requestedBy : 'unknown',
            'status' => PanelUpdateRun::STATUS_REQUESTED,
        ]);

        $this->activity->log(
            'panel.update.request',
            'Queued a panel update from GitHub ('.$this->repo().'@'.$this->branch().')',
            ['run_id' => $run->getKey(), 'repo' => $this->repo(), 'branch' => $this->branch()],
            subject: $run,
            actor: $requestedBy !== '' ? $requestedBy : null,
        );

        return $run;
    }

    public function runPending(): int
    {
        $lock = Cache::lock('panel-update-runner', 1800);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $pending = PanelUpdateRun::query()
                ->where('status', PanelUpdateRun::STATUS_REQUESTED)
                ->oldest('id')
                ->get();

            foreach ($pending as $run) {
                $this->run($run);
            }

            return $pending->count();
        } finally {
            $lock->release();
        }
    }

    public function run(PanelUpdateRun $run): void
    {
        if ($run->status !== PanelUpdateRun::STATUS_REQUESTED) {
            return;
        }

        $output = '';
        $backupPath = null;
        $pulled = false;
        $assetsAttempted = false;
        $migrationAttempted = false;

        $before = $this->currentCommit();
        $after = null;
        $branch = $this->branch();
        $php = PHP_BINARY;
        $composer = $this->binary('composer', ['/usr/local/bin/composer', '/usr/bin/composer']);
        $npm = $this->binary('npm', ['/usr/bin/npm', '/usr/local/bin/npm']);

        $run->forceFill([
            'status' => PanelUpdateRun::STATUS_RUNNING,
            'started_at' => now(),
            'current_step' => 'backup',
            'message' => null,
            'output' => null,
            'from_commit' => $before,
        ])->save();

        $record = function (string $step, string $line) use (&$output, $run): void {
            $output = trim($output."\n\n[".$step.'] '.$line);
            $output = $this->trimOutput($output);
            $run->forceFill(['current_step' => $step, 'output' => $output])->save();
        };

        try {
            if ($before === null) {
                throw new RuntimeException('Could not determine the current panel commit. Is this a git checkout?');
            }

            $record('backup', 'Creating a database backup before updating...');
            $backupPath = $this->backupDatabase($run);
            $record('backup', 'Database backup created: '.basename($backupPath));

            $record('pull', 'Fetching '.$branch.' from GitHub...');
            $pull = $this->agent->pull($branch);
            $before = is_string($pull['before'] ?? null) && $pull['before'] !== '' ? $pull['before'] : $before;
            $after = is_string($pull['after'] ?? null) && $pull['after'] !== '' ? $pull['after'] : null;
            $changed = (bool) ($pull['changed'] ?? ($before !== $after));
            $subject = trim((string) ($pull['subject'] ?? ''));
            $pulled = true;
            $run->forceFill(['from_commit' => $before, 'to_commit' => $after])->save();

            $record('pull', $changed
                ? 'Updated files '.substr($before, 0, 12).' → '.substr((string) $after, 0, 12).($subject !== '' ? ' ('.$subject.')' : '')
                : 'Already up to date at '.substr($before, 0, 12).'.');

            $record('composer', 'Running composer install...');

            if ($composer === null) {
                throw new RuntimeException('Composer was not found on this server.');
            }

            $composerResult = $this->processes->run(
                [$composer, 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--optimize-autoloader'],
                base_path(),
                $this->composerEnv(),
                900,
                2,
            );

            if (! $composerResult['ok']) {
                throw new RuntimeException('composer install failed: '.$this->tail($composerResult['output']));
            }

            $record('composer', 'Composer dependencies installed.');

            $record('assets', 'Building front-end assets...');
            $assetsAttempted = true;

            if ($npm === null) {
                $record('assets', 'npm was not found on this server; skipped the front-end asset build.');
            } else {
                $npmEnv = $this->npmEnv();

                $ci = $this->processes->run(
                    [$npm, 'ci', '--ignore-scripts', '--no-audit', '--no-fund'],
                    base_path(),
                    $npmEnv,
                    900,
                    2,
                );

                if (! $ci['ok']) {
                    throw new RuntimeException('npm ci failed: '.$this->tail($ci['output']));
                }

                $build = $this->processes->run([$npm, 'run', 'build'], base_path(), $npmEnv, 900, 2);

                if (! $build['ok']) {
                    throw new RuntimeException('npm run build failed: '.$this->tail($build['output']));
                }

                $record('assets', 'Front-end assets built.');
            }

            $record('migrate', 'Running database migrations...');
            $migrationAttempted = true;

            $migrate = $this->processes->run([$php, 'artisan', 'migrate', '--force', '--no-interaction'], base_path(), [], 600);

            if (! $migrate['ok']) {
                throw new RuntimeException('php artisan migrate failed: '.$this->tail($migrate['output']));
            }

            $record('migrate', trim($migrate['output']) !== '' ? $this->tail($migrate['output']) : 'Migrations are up to date.');

            $record('finalize', 'Publishing Filament assets and rebuilding caches...');

            $filament = $this->processes->run([$php, 'artisan', 'filament:assets', '--no-interaction'], base_path(), [], 300);

            if (! $filament['ok']) {
                throw new RuntimeException('php artisan filament:assets failed: '.$this->tail($filament['output']));
            }

            $clear = $this->processes->run([$php, 'artisan', 'optimize:clear'], base_path(), [], 300);

            if (! $clear['ok']) {
                throw new RuntimeException('php artisan optimize:clear failed: '.$this->tail($clear['output']));
            }

            $optimize = $this->processes->run([$php, 'artisan', 'optimize'], base_path(), [], 300);

            if (! $optimize['ok']) {
                throw new RuntimeException('php artisan optimize failed: '.$this->tail($optimize['output']));
            }

            $record('finalize', 'Caches rebuilt.');

            $this->reloadFpm($record);

            $message = $changed
                ? 'Updated to '.substr((string) $after, 0, 12)
                : 'Already up to date at '.substr($before, 0, 12);

            $run->forceFill([
                'status' => PanelUpdateRun::STATUS_SUCCESS,
                'current_step' => 'done',
                'to_commit' => $after,
                'message' => $message,
                'output' => $this->trimOutput($output),
                'finished_at' => now(),
            ])->save();

            $this->activity->log(
                'panel.update',
                $message,
                ['run_id' => $run->getKey(), 'from' => $before, 'to' => $after, 'changed' => $changed],
                subject: $run,
            );

            $this->pruneBackups();
        } catch (Throwable $exception) {
            report($exception);

            $detail = $exception->getMessage() !== '' ? $exception->getMessage() : 'The panel update failed.';
            $record('error', $detail);

            if ($pulled && $before !== null) {
                $notes = $this->rollbackCode($before, $composer, $npm, $php, $assetsAttempted);

                foreach ($notes as $note) {
                    $output = trim($output."\n".$note);
                }
            }

            if ($migrationAttempted && $backupPath !== null && is_file($backupPath)) {
                try {
                    $this->restore->restorePanelDatabase($backupPath);
                    $output = trim($output."\nRolled back: restored the panel database from the pre-update backup.");
                } catch (Throwable $restoreException) {
                    report($restoreException);
                    $output = trim($output."\nRollback warning: could not restore the database backup (".$backupPath.'): '.$restoreException->getMessage());
                }
            }

            $run->forceFill([
                'status' => PanelUpdateRun::STATUS_FAILED,
                'current_step' => 'failed',
                'to_commit' => $after,
                'message' => Str::limit($detail, 500),
                'output' => $this->trimOutput($output),
                'finished_at' => now(),
            ])->save();

            $this->activity->log(
                'panel.update.failed',
                'Panel update failed: '.Str::limit($detail, 200),
                ['run_id' => $run->getKey(), 'from' => $before, 'to' => $after, 'backup' => $backupPath],
                subject: $run,
            );

            $this->pruneBackups();
        }
    }

    private function backupDatabase(PanelUpdateRun $run): string
    {
        $dump = $this->dumper->create();
        $directory = storage_path('app/panel-updates/backups');

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the panel update backup directory.');
        }

        $extension = str_ends_with($dump['filename'], '.sqlite') ? 'sqlite' : 'sql.gz';
        $destination = $directory.'/pre-update-'.$run->getKey().'-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.'.$extension;

        if (! @rename($dump['path'], $destination)) {
            if (! @copy($dump['path'], $destination)) {
                throw new RuntimeException('Could not store the pre-update database backup.');
            }

            @unlink($dump['path']);
        }

        if (! is_file($destination)) {
            throw new RuntimeException('Could not store the pre-update database backup.');
        }

        @chmod($destination, 0600);

        return $destination;
    }

    private function pruneBackups(): void
    {
        $files = glob(storage_path('app/panel-updates/backups/pre-update-*')) ?: [];

        if (count($files) <= self::BACKUP_KEEP) {
            return;
        }

        usort($files, fn (string $a, string $b): int => (int) @filemtime($b) <=> (int) @filemtime($a));

        foreach (array_slice($files, self::BACKUP_KEEP) as $old) {
            @unlink($old);
        }
    }

    /**
     * @return list<string>
     */
    private function rollbackCode(string $before, ?string $composer, ?string $npm, string $php, bool $assetsTouched): array
    {
        $notes = [];

        try {
            $this->agent->rollback($before);
            $notes[] = 'Rolled back files to '.substr($before, 0, 12).'.';
        } catch (Throwable $exception) {
            $notes[] = 'Rollback error: could not restore files: '.$exception->getMessage();

            return $notes;
        }

        if ($composer !== null) {
            $result = $this->processes->run(
                [$composer, 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--optimize-autoloader'],
                base_path(),
                $this->composerEnv(),
                900,
                1,
            );

            $notes[] = $result['ok']
                ? 'Rollback: restored Composer dependencies.'
                : 'Rollback warning: composer install failed: '.$this->tail($result['output']);
        }

        if ($assetsTouched && $npm !== null) {
            $npmEnv = $this->npmEnv();
            $ci = $this->processes->run([$npm, 'ci', '--ignore-scripts', '--no-audit', '--no-fund'], base_path(), $npmEnv, 900, 1);
            $build = $ci['ok']
                ? $this->processes->run([$npm, 'run', 'build'], base_path(), $npmEnv, 900, 1)
                : ['ok' => false, 'output' => 'skipped because npm ci failed'];

            $notes[] = $ci['ok'] && $build['ok']
                ? 'Rollback: rebuilt front-end assets from the previous commit.'
                : 'Rollback warning: could not rebuild front-end assets: '.$this->tail($ci['ok'] ? $build['output'] : $ci['output']);
        }

        $clear = $this->processes->run([$php, 'artisan', 'optimize:clear'], base_path(), [], 300);

        if (! $clear['ok']) {
            $notes[] = 'Rollback warning: optimize:clear failed: '.$this->tail($clear['output']);
        }

        try {
            $this->services->reload('php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'-fpm');
            $notes[] = 'Rollback: reloaded PHP-FPM.';
        } catch (Throwable $exception) {
            $notes[] = 'Rollback warning: could not reload PHP-FPM: '.$exception->getMessage();
        }

        return $notes;
    }

    /**
     * @param  callable(string, string): void  $record
     */
    private function reloadFpm(callable $record): void
    {
        $unit = 'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'-fpm';

        try {
            $this->services->reload($unit);
            $record('reload', 'Reloaded '.$unit.'.');
        } catch (Throwable $exception) {
            $record('reload', 'Warning: could not reload '.$unit.': '.$exception->getMessage());
        }
    }

    /**
     * @return array<string, string>
     */
    private function composerEnv(): array
    {
        $home = storage_path('app');
        $composerHome = $home.'/composer-home';
        @mkdir($composerHome, 0700, true);

        return [
            'HOME' => $home,
            'COMPOSER_HOME' => $composerHome,
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            'COMPOSER_MEMORY_LIMIT' => '-1',
            'COMPOSER_PROCESS_TIMEOUT' => '900',
            'COMPOSER_NO_INTERACTION' => '1',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function npmEnv(): array
    {
        $home = storage_path('app');
        $cache = $home.'/npm-cache';
        @mkdir($cache, 0700, true);

        return [
            'HOME' => $home,
            'npm_config_cache' => $cache,
            'npm_config_update_notifier' => 'false',
            'npm_config_fund' => 'false',
            'npm_config_audit' => 'false',
        ];
    }

    /**
     * @param  list<string>  $candidates
     */
    private function binary(string $name, array $candidates): ?string
    {
        $configured = trim((string) config('panel.update_'.$name.'_binary', ''));

        if ($configured !== '') {
            if (str_contains($configured, '/') && is_executable($configured)) {
                return $configured;
            }

            if (! str_contains($configured, '/')) {
                $candidates = [$configured, ...$candidates];
            }
        }

        $directories = array_unique(array_filter(array_merge(
            explode(':', ProcessRunner::DEFAULT_PATH),
            explode(':', (string) getenv('PATH')),
        )));

        foreach ($candidates as $candidate) {
            if (str_contains($candidate, '/')) {
                if (is_executable($candidate)) {
                    return $candidate;
                }

                continue;
            }

            foreach ($directories as $directory) {
                $path = rtrim($directory, '/').'/'.$candidate;

                if (is_executable($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    private function tail(string $output): string
    {
        $output = trim($output);

        return $output === '' ? 'no output' : Str::limit($output, self::STEP_OUTPUT_LIMIT);
    }

    private function trimOutput(string $output): string
    {
        return strlen($output) > self::OUTPUT_LIMIT ? substr($output, -self::OUTPUT_LIMIT) : $output;
    }
}
