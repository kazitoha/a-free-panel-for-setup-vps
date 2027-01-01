<?php

namespace App\Services\Domains;

use App\Models\Domain;
use App\Models\DomainDeploy;
use App\Services\Alerting\AlertService;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs the per-domain deploy command queued from the panel. The command runs
 * as the web server user (www-data) through the CLI scheduler, inside the
 * domain's own application root, never inside the panel directory.
 *
 * Supports pre/post hooks, git release capture, atomic symlink releases,
 * health checks with automatic rollback, queue restarts and manual rollback
 * from the deploy history.
 */
class DomainDeployer
{
    private const TIMEOUT_SECONDS = 600;

    private const OUTPUT_LIMIT = 20000;

    public function request(Domain $domain, ?string $requestedBy, ActivityLogger $activity): void
    {
        $domain->update([
            'deploy_requested_at' => now(),
            'deploy_requested_by' => $requestedBy,
            'deploy_rollback_target_id' => null,
            'deploy_status' => 'queued',
        ]);

        $activity->log(
            'domain.deploy.request',
            "Queued deploy for {$domain->domain}",
            ['command' => $domain->deploy_command],
            subject: $domain,
            actor: $requestedBy,
        );
    }

    public function requestRollback(Domain $domain, DomainDeploy $deploy, ?string $requestedBy, ActivityLogger $activity): void
    {
        if ((int) $deploy->domain_id !== (int) $domain->getKey()) {
            throw new \InvalidArgumentException('That deploy history entry belongs to a different domain.');
        }

        $domain->update([
            'deploy_requested_at' => now(),
            'deploy_requested_by' => $requestedBy,
            'deploy_rollback_target_id' => $deploy->getKey(),
            'deploy_status' => 'queued',
        ]);

        $activity->log(
            'domain.deploy.rollback.request',
            "Queued rollback for {$domain->domain} to deploy #{$deploy->getKey()}",
            ['deploy_id' => $deploy->getKey(), 'ref' => $deploy->release_ref, 'previous_ref' => $deploy->previous_ref],
            subject: $domain,
            actor: $requestedBy,
        );
    }

    public function runRequested(): int
    {
        $domains = Domain::query()
            ->whereNotNull('deploy_requested_at')
            ->oldest('id')
            ->get();

        $count = 0;

        foreach ($domains as $domain) {
            if ($this->run($domain)) {
                $count++;
            }
        }

        return $count;
    }

    public function run(Domain $domain): bool
    {
        $lock = Cache::lock('domain-deploy:'.$domain->getKey(), self::TIMEOUT_SECONDS + 120);

        if (! $lock->get()) {
            return false;
        }

        try {
            $this->perform($domain);
        } finally {
            $lock->release();
        }

        return true;
    }

    private function perform(Domain $domain): void
    {
        $requestedBy = $domain->deploy_requested_by;
        $rollbackTargetId = $domain->deploy_rollback_target_id;
        $rollbackTarget = $rollbackTargetId !== null
            ? DomainDeploy::query()->where('domain_id', $domain->getKey())->find($rollbackTargetId)
            : null;

        $domain->update([
            'deploy_requested_at' => null,
            'deploy_requested_by' => null,
            'deploy_rollback_target_id' => null,
            'deploy_started_at' => now(),
            'deploy_finished_at' => null,
            'deploy_status' => 'running',
            'deploy_output' => null,
            'deploy_exit_code' => null,
            'deploy_duration_ms' => null,
        ]);

        if ($rollbackTargetId !== null) {
            $this->performRollback($domain, $rollbackTarget, $requestedBy);

            return;
        }

        $command = trim((string) $domain->deploy_command);
        $started = microtime(true);

        $history = DomainDeploy::query()->create([
            'domain_id' => $domain->getKey(),
            'requested_by' => $requestedBy,
            'command' => $command !== '' ? $command : null,
            'status' => 'running',
            'started_at' => now(),
        ]);

        $error = null;
        $exitCode = null;
        $output = '';
        $previousRef = null;
        $releaseRef = null;
        $releaseDir = null;
        $previousReleaseTarget = null;
        $healthStatus = null;
        $healthMessage = null;
        $rolledBackAt = null;

        if ($command === '') {
            $error = 'No deploy command is configured for this domain.';
        } elseif (($root = $domain->resolvedAppRoot()) === null) {
            $error = 'The application root is not set or is outside the allowed directories.';
        } elseif (! is_dir($root)) {
            $error = "The application root does not exist: {$root}";
        } else {
            $previousRef = $this->gitRef($root);
            $runDirectory = $root;

            if ($domain->release_strategy === Domain::RELEASE_STRATEGY_SYMLINK) {
                try {
                    [$releaseDir, $previousReleaseTarget] = $this->prepareRelease($root);
                    $runDirectory = $releaseDir;
                } catch (Throwable $exception) {
                    $error = 'Release preparation failed: '.$exception->getMessage();
                }
            }

            if ($error === null) {
                $output .= "[release] root: {$root}\n";
                $output .= '[release] previous ref: '.($previousRef ?? 'unknown')."\n";

                if ($releaseDir !== null) {
                    $output .= "[release] directory: {$releaseDir}\n";
                }
            }

            if ($error === null) {
                $pre = trim((string) $domain->pre_deploy_command);

                if ($pre !== '') {
                    [$preExit, $preOutput] = $this->runShell($pre, $runDirectory);
                    $output = $this->appendSection($output, 'pre-deploy hook', $preOutput !== '' ? $preOutput : 'Completed with no output.');

                    if ($preExit !== 0) {
                        $error = "Pre-deploy hook failed with exit code {$preExit}.";
                        $exitCode = $preExit;
                    }
                }
            }

            if ($error === null) {
                [$exitCode, $commandOutput, $runtimeError] = $this->runShell($command, $runDirectory);
                $output = $this->appendSection($output, 'deploy command', $commandOutput);

                if ($runtimeError !== null) {
                    $error = $runtimeError;
                } elseif ($exitCode !== 0) {
                    $error = "Deploy command failed with exit code {$exitCode}.";
                }
            }

            if ($error === null) {
                $releaseRef = $this->gitRef($runDirectory) ?? $previousRef;

                $post = trim((string) $domain->post_deploy_command);

                if ($post !== '') {
                    [$postExit, $postOutput] = $this->runShell($post, $runDirectory);
                    $output = $this->appendSection($output, 'post-deploy hook', $postOutput !== '' ? $postOutput : 'Completed with no output.');

                    if ($postExit !== 0) {
                        $error = "Post-deploy hook failed with exit code {$postExit}.";
                        $exitCode = $postExit;
                    }
                }
            }

            if ($error === null && $releaseDir !== null) {
                if (! $this->switchSymlink($root, $releaseDir)) {
                    $error = 'Could not atomically switch the current release symlink.';
                } else {
                    $output = $this->appendSection($output, 'release', "Switched {$root} → {$releaseDir}");
                }
            }

            if ($error === null) {
                $output = $this->appendSection($output, 'queue restart', $this->restartQueue($domain, $runDirectory));
            }
        }

        $status = $error === null ? 'success' : 'failed';

        if ($status === 'success' && filled($domain->health_check_url)) {
            [$healthStatus, $healthMessage] = $this->healthCheck((string) $domain->health_check_url);

            if ($healthStatus !== 'passed') {
                $output = $this->appendSection($output, 'health check', (string) $healthMessage);
                $root = $root ?? $domain->resolvedAppRoot();

                $rollbackOutput = '';

                if ($root !== null && is_dir($root)) {
                    [$rollbackOk, $rollbackOutput] = $this->rollbackRelease($domain, $root, $previousRef, $previousReleaseTarget);
                } else {
                    $rollbackOk = false;
                    $rollbackOutput = 'Application root is unavailable, rollback could not run.';
                }

                $output = $this->appendSection($output, $rollbackOk ? 'auto-rollback (reverted)' : 'auto-rollback (failed)', $rollbackOutput);

                if ($rollbackOk && $root !== null && is_dir($root)) {
                    $output = $this->appendSection($output, 'queue restart', $this->restartQueue($domain, $root));
                }

                $status = 'rolled_back';
                $error = 'Health check failed'.($rollbackOk ? '; previous release restored.' : ' and automatic rollback failed.');
                $rolledBackAt = now();
            } else {
                $output = $this->appendSection($output, 'health check', (string) $healthMessage);
            }
        }

        if ($error !== null) {
            $output = trim(($error === 'Health check failed; previous release restored.' ? '' : $error."\n").$output);
        }

        $output = trim($output);
        $output = $this->appendPermissionHint($output);
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $limitedOutput = Str::limit($output, self::OUTPUT_LIMIT);
        $finishedAt = now();

        $domain->update([
            'deploy_finished_at' => $finishedAt,
            'deploy_status' => $status,
            'deploy_exit_code' => $exitCode,
            'deploy_output' => $limitedOutput,
            'deploy_duration_ms' => $durationMs,
        ]);

        $history->update([
            'status' => $status,
            'exit_code' => $exitCode,
            'output' => $limitedOutput,
            'duration_ms' => $durationMs,
            'previous_ref' => $previousRef,
            'release_ref' => $releaseRef,
            'release_path' => $releaseDir,
            'health_status' => $healthStatus,
            'health_message' => $healthMessage,
            'rolled_back_at' => $rolledBackAt,
            'finished_at' => $finishedAt,
        ]);

        app(ActivityLogger::class)->log(
            'domain.deploy',
            "Deploy {$status} for {$domain->domain}",
            [
                'status' => $status,
                'exit_code' => $exitCode,
                'duration_ms' => $durationMs,
                'previous_ref' => $previousRef,
                'release_ref' => $releaseRef,
                'health_status' => $healthStatus,
            ],
            subject: $domain,
            actor: $requestedBy,
        );

        $this->notify($domain, $status, $exitCode, $limitedOutput, $durationMs, $healthMessage);
    }

    private function performRollback(Domain $domain, ?DomainDeploy $target, ?string $requestedBy): void
    {
        $started = microtime(true);
        $root = $domain->resolvedAppRoot();
        $ref = $this->resolveRollbackRef($domain, $target);

        $history = DomainDeploy::query()->create([
            'domain_id' => $domain->getKey(),
            'requested_by' => $requestedBy,
            'command' => 'Rollback'.($ref ? ' to '.$ref : ''),
            'is_rollback' => true,
            'rollback_of_id' => $target?->getKey(),
            'started_at' => now(),
            'status' => 'running',
        ]);

        $error = null;
        $exitCode = null;
        $output = '';

        if ($target === null) {
            $error = 'The deploy history entry to roll back was not found.';
        } elseif ($root === null || ! is_dir($root)) {
            $error = 'The application root is not available for rollback.';
        } else {
            $previousRef = $this->gitRef($root);

            [$ok, $rollbackOutput] = $this->rollbackRelease($domain, $root, $ref, null);

            $output = $this->appendSection($output, 'rollback', $rollbackOutput);

            if ($ok) {
                $exitCode = 0;
                $output = $this->appendSection($output, 'queue restart', $this->restartQueue($domain, $root));
                $target->update(['status' => 'rolled_back', 'rolled_back_at' => now()]);
                $history->update(['previous_ref' => $previousRef, 'release_ref' => $ref]);
            } else {
                $exitCode = 1;
                $error = 'Rollback failed.';
                $output = trim($error."\n".$output);
            }
        }

        if ($target === null || $error !== null) {
            $output = trim(($error ?? 'Rollback failed.')."\n".$output);
        }

        $status = $error === null ? 'success' : 'failed';
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $limitedOutput = Str::limit(trim($output), self::OUTPUT_LIMIT);
        $finishedAt = now();

        $domain->update([
            'deploy_finished_at' => $finishedAt,
            'deploy_status' => $status === 'success' ? 'rolled_back' : 'failed',
            'deploy_exit_code' => $exitCode,
            'deploy_output' => $limitedOutput,
            'deploy_duration_ms' => $durationMs,
        ]);

        $history->update([
            'status' => $status,
            'exit_code' => $exitCode,
            'output' => $limitedOutput,
            'duration_ms' => $durationMs,
            'rolled_back_at' => $status === 'success' ? now() : null,
            'finished_at' => $finishedAt,
        ]);

        app(ActivityLogger::class)->log(
            'domain.deploy.rollback',
            "Rollback {$status} for {$domain->domain}",
            ['status' => $status, 'ref' => $ref, 'target_id' => $target?->getKey(), 'duration_ms' => $durationMs],
            subject: $domain,
            actor: $requestedBy,
        );

        $this->notify($domain, $status === 'success' ? 'rolled_back' : 'failed', $exitCode, $limitedOutput, $durationMs, null);
    }

    private function resolveRollbackRef(Domain $domain, ?DomainDeploy $target): ?string
    {
        if ($target === null) {
            return null;
        }

        if (filled($target->previous_ref)) {
            return (string) $target->previous_ref;
        }

        $prior = DomainDeploy::query()
            ->where('domain_id', $domain->getKey())
            ->where('id', '<', $target->getKey())
            ->where('status', 'success')
            ->whereNotNull('release_ref')
            ->latest('id')
            ->first();

        return $prior?->release_ref ? (string) $prior->release_ref : null;
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function rollbackRelease(Domain $domain, string $root, ?string $ref, ?string $previousReleaseTarget): array
    {
        $command = trim((string) $domain->rollback_command);

        if ($command !== '') {
            [$exitCode, $output] = $this->runShell($command, $root);

            return [$exitCode === 0, $output];
        }

        if ($previousReleaseTarget !== null && $this->switchSymlink($root, $previousReleaseTarget)) {
            return [true, "Restored release symlink to {$previousReleaseTarget}."];
        }

        if ($ref === null || $ref === '') {
            return [false, 'No rollback command or previous git ref is available.'];
        }

        [$exitCode, $output] = $this->runCommand(['git', 'reset', '--hard', $ref], $root, 120);

        return [$exitCode === 0, $exitCode === 0 ? "git reset --hard {$ref}\n".$output : $output];
    }

    /**
     * Prepare a brand-new git checkout for the atomic symlink release strategy.
     *
     * @return array{0: string, 1: string|null} [release directory, previous symlink target]
     */
    private function prepareRelease(string $root): array
    {
        if (! is_link($root) && basename($root) !== 'current') {
            throw new \RuntimeException('Symlink releases expect the application root to be a symlink such as /var/www/site/current. Switch the domain to in-place deploys or use a current symlink.');
        }

        $currentTarget = realpath($root) ?: null;
        $releasesDirectory = rtrim(dirname($root), '/').'/releases';

        if (! is_dir($releasesDirectory) && ! @mkdir($releasesDirectory, 0755, true) && ! is_dir($releasesDirectory)) {
            throw new \RuntimeException('Could not create the releases directory.');
        }

        $releaseDirectory = $releasesDirectory.'/'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3));
        $source = $currentTarget ?? $root;
        $origin = null;

        if ($currentTarget !== null) {
            [$originExit, $originOutput] = $this->runCommand(['git', 'remote', 'get-url', 'origin'], $source, 15);
            $origin = $originExit === 0 && trim($originOutput) !== '' ? trim($originOutput) : null;
        }

        $cloneSource = $origin ?? $source;
        [$exitCode, $output] = $this->runCommand(['git', 'clone', '--quiet', $cloneSource, $releaseDirectory], dirname($releaseDirectory), 300);

        if ($exitCode !== 0) {
            throw new \RuntimeException(trim($output) !== '' ? trim($output) : 'git clone failed.');
        }

        return [$releaseDirectory, $currentTarget];
    }

    private function switchSymlink(string $link, string $target): bool
    {
        $temporary = $link.'.next-'.bin2hex(random_bytes(3));

        if (@symlink($target, $temporary) === false) {
            return false;
        }

        if (! @rename($temporary, $link)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    /**
     * @return array{0: string|null, 1: string|null} [status, message]
     */
    private function healthCheck(string $url): array
    {
        if (! preg_match('~^https?://~i', $url)) {
            return ['failed', 'The health check URL must start with http:// or https://.'];
        }

        $attempts = max(1, (int) config('panel.deploy_health_attempts', 3));
        $delay = max(0, (int) config('panel.deploy_health_delay_seconds', 2));
        $lastMessage = 'No response.';

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::timeout(10)->connectTimeout(5)->get($url);
                $status = $response->status();

                if ($status >= 200 && $status < 400) {
                    return ['passed', "HTTP {$status} on attempt {$attempt}/{$attempts}."];
                }

                $lastMessage = "HTTP {$status} on attempt {$attempt}/{$attempts}.";
            } catch (Throwable $exception) {
                $lastMessage = 'Connection failed on attempt '.$attempt.'/'.$attempts.': '.$exception->getMessage();
            }

            if ($attempt < $attempts && $delay > 0) {
                usleep($delay * 1_000_000);
            }
        }

        return ['failed', $lastMessage];
    }

    private function restartQueue(Domain $domain, string $directory): string
    {
        if (! $domain->isLaravel() || ! is_file($directory.'/artisan')) {
            return '';
        }

        [$exitCode, $output] = $this->runCommand(['php', 'artisan', 'queue:restart'], $directory, 60);

        return trim(($exitCode === 0 ? 'queue:restart ok' : "queue:restart failed (exit {$exitCode})").($output !== '' ? "\n".$output : ''));
    }

    private function gitRef(string $root): ?string
    {
        [$exitCode, $output] = $this->runCommand(['git', 'rev-parse', 'HEAD'], $root, 15);

        if ($exitCode !== 0) {
            return null;
        }

        $output = trim($output);

        return preg_match('/^[0-9a-f]{7,40}$/i', $output) === 1 ? $output : null;
    }

    /**
     * @return array{0: int|null, 1: string, 2: string|null}
     */
    private function runShell(string $command, string $cwd): array
    {
        $env = $this->gitEnvironment($cwd);

        try {
            $process = Process::fromShellCommandline($command, $cwd, $env, null, self::TIMEOUT_SECONDS);
            $process->run();

            return [
                $process->getExitCode(),
                trim($process->getOutput()."\n".$process->getErrorOutput()),
                null,
            ];
        } catch (Throwable $exception) {
            return [null, '', $exception->getMessage()];
        }
    }

    /**
     * @param  list<string>  $arguments
     * @return array{0: int|null, 1: string}
     */
    private function runCommand(array $arguments, string $cwd, int $timeout): array
    {
        try {
            $process = new Process($arguments, $cwd, $this->gitEnvironment($cwd), null, $timeout);
            $process->run();

            return [
                $process->getExitCode(),
                trim($process->getOutput()."\n".$process->getErrorOutput()),
            ];
        } catch (Throwable $exception) {
            return [null, $exception->getMessage()];
        }
    }

    /**
     * @return array<string, string>
     */
    private function gitEnvironment(string $root): array
    {
        // www-data usually does not own the git checkout; trust only this root.
        return [
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'safe.directory',
            'GIT_CONFIG_VALUE_0' => $root,
            'GIT_TERMINAL_PROMPT' => '0',
        ];
    }

    private function appendSection(string $output, string $label, string $content): string
    {
        $content = trim($content);

        if ($content === '') {
            return $output;
        }

        return trim($output."\n\n[{$label}]\n".$content);
    }

    private function appendPermissionHint(string $output): string
    {
        if ($output === '') {
            return $output;
        }

        $hasPermissionProblem = str_contains($output, 'Permission denied')
            || str_contains($output, 'dubious ownership')
            || str_contains($output, 'not a git repository');

        if (! $hasPermissionProblem || str_contains($output, 'www-data')) {
            return $output;
        }

        return trim($output."\n\nHint: the deploy command runs as www-data inside the application root. "
            .'Fix ownership or permissions on the server (for example chown -R www-data:www-data <app_root>) '
            .'or run the deploy through a script that www-data can execute.');
    }

    private function notify(Domain $domain, string $status, ?int $exitCode, string $output, int $durationMs, ?string $healthMessage): void
    {
        $key = 'domain:deploy:'.$domain->getKey();
        $alerts = app(AlertService::class);

        if (in_array($status, ['success', 'rolled_back'], true)) {
            $alerts->resolve(
                key: $key,
                title: $status === 'rolled_back' ? 'Deploy rolled back: '.$domain->domain : 'Deploy succeeded: '.$domain->domain,
                body: sprintf('Deploy finished in %.1fs.%s', $durationMs / 1000, $healthMessage ? ' Health: '.$healthMessage : ''),
            );

            if ($status === 'rolled_back') {
                $alerts->raise(
                    key: $key.':health',
                    type: 'deploy',
                    severity: 'critical',
                    title: 'Deploy health check failed: '.$domain->domain,
                    body: sprintf(
                        'The deploy was automatically rolled back after %.1fs. %s%s',
                        $durationMs / 1000,
                        $healthMessage ?? '',
                        $output !== '' ? ' Output: '.Str::limit($output, 1500) : '',
                    ),
                );
            } else {
                $alerts->resolve(
                    key: $key.':health',
                    title: 'Deploy healthy: '.$domain->domain,
                    body: $healthMessage ?? 'Health check passed.',
                );
            }

            return;
        }

        $alerts->raise(
            key: $key,
            type: 'deploy',
            severity: 'critical',
            title: 'Deploy failed: '.$domain->domain,
            body: sprintf(
                'Deploy failed with exit code %s after %.1fs at %s.%s',
                $exitCode === null ? 'unknown' : (string) $exitCode,
                $durationMs / 1000,
                now()->format('Y-m-d H:i:s'),
                $output !== '' ? ' Output: '.Str::limit($output, 1500) : '',
            ),
        );
    }
}
