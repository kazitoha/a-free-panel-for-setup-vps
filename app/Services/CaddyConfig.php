<?php

namespace App\Services;

use App\Models\CaddyConfigChange;
use RuntimeException;
use Throwable;

class CaddyConfig
{
    public const MAX_BYTES = 512 * 1024;

    public function directory(): string
    {
        return rtrim((string) config('panel.caddy_config_path', '/etc/caddy'), DIRECTORY_SEPARATOR);
    }

    public function draftsDirectory(): string
    {
        return rtrim((string) config('panel.caddy_drafts_path', storage_path('app/caddy-drafts')), DIRECTORY_SEPARATOR);
    }

    /**
     * @return list<array{path: string, name: string, size: int, modified_at: string, readable: bool}>
     */
    public function files(): array
    {
        $directory = $this->directory();

        if (! is_dir($directory)) {
            return [];
        }

        $candidates = [];

        foreach (['Caddyfile', '*.caddy'] as $pattern) {
            foreach (glob($directory.'/'.$pattern) ?: [] as $path) {
                $candidates[$path] = $path;
            }
        }

        foreach (['conf.d', 'sites.d', 'sites-enabled'] as $subdirectory) {
            foreach (glob($directory.'/'.$subdirectory.'/*.caddy') ?: [] as $path) {
                $candidates[$path] = $path;
            }
        }

        $files = [];

        foreach ($candidates as $path) {
            if (! is_file($path)) {
                continue;
            }

            try {
                $path = $this->validate($path);
            } catch (Throwable) {
                continue;
            }

            $modifiedAt = @filemtime($path);

            $files[] = [
                'path' => $path,
                'name' => $this->relativeName($path),
                'size' => (int) (@filesize($path) ?: 0),
                'modified_at' => $modifiedAt === false ? '—' : date('Y-m-d H:i', $modifiedAt),
                'readable' => is_readable($path),
            ];
        }

        usort($files, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $files;
    }

    public function read(string $path): string
    {
        $path = $this->validate($path);

        if (! is_readable($path)) {
            throw new RuntimeException('The panel user cannot read that Caddy file. Run the panel-caddy helper install step.');
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Could not read the Caddy file.');
        }

        return $contents;
    }

    public function validate(string $path): string
    {
        $realPath = realpath($path);

        if ($realPath === false || ! is_file($realPath)) {
            throw new RuntimeException('That Caddy file does not exist.');
        }

        $directory = realpath($this->directory());

        if ($directory === false || ! $this->isWithin($realPath, $directory)) {
            throw new RuntimeException('Only files inside the Caddy configuration directory can be edited.');
        }

        $relative = ltrim(substr($realPath, strlen($directory)), DIRECTORY_SEPARATOR);

        if (preg_match('/^(?:[A-Za-z0-9._-]+\.caddy|Caddyfile)$/', $relative) !== 1
            && preg_match('/^(?:conf\.d|sites\.d|sites-enabled)\/[A-Za-z0-9._-]+\.caddy$/', $relative) !== 1) {
            throw new RuntimeException('Only the Caddyfile and *.caddy files can be edited.');
        }

        return $realPath;
    }

    public function request(string $targetPath, string $contents, string $requestedBy): CaddyConfigChange
    {
        $targetPath = $this->validate($targetPath);

        if (strlen($contents) > self::MAX_BYTES) {
            throw new RuntimeException('The configuration is larger than the 512 KB limit.');
        }

        if (trim($contents) === '') {
            throw new RuntimeException('The configuration cannot be empty.');
        }

        $pending = CaddyConfigChange::query()
            ->where('status', 'requested')
            ->where('target_path', $targetPath)
            ->exists();

        if ($pending) {
            throw new RuntimeException('A change for this file is already waiting to be applied.');
        }

        $drafts = $this->draftsDirectory();

        if (! is_dir($drafts) && ! @mkdir($drafts, 0755, true) && ! is_dir($drafts)) {
            throw new RuntimeException('Could not create the drafts directory.');
        }

        $draftPath = $drafts.'/'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(5)).'.caddy';

        if (@file_put_contents($draftPath, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Could not store the draft configuration.');
        }

        $change = CaddyConfigChange::query()->create([
            'target_path' => $targetPath,
            'draft_path' => $draftPath,
            'requested_by' => $requestedBy,
            'status' => 'requested',
        ]);

        app(ActivityLogger::class)->log(
            'caddy.request',
            'Queued a web server configuration change for '.$change->target_path,
            ['target' => $change->target_path, 'change_id' => $change->getKey()],
            subject: $change,
            actor: $requestedBy,
        );

        return $change;
    }

    public function cancel(CaddyConfigChange $change): void
    {
        if ($change->status !== 'requested') {
            throw new RuntimeException('Only pending changes can be cancelled.');
        }

        if (is_file($change->draft_path)) {
            @unlink($change->draft_path);
        }

        $change->update([
            'status' => 'cancelled',
            'message' => 'Cancelled from the panel.',
            'completed_at' => now(),
        ]);

        app(ActivityLogger::class)->log(
            'caddy.cancel',
            'Cancelled the queued configuration change for '.$change->target_path,
            ['target' => $change->target_path, 'change_id' => $change->getKey()],
            subject: $change,
        );
    }

    /**
     * Applies every pending change through the root helper.
     *
     * @return array{applied: int, failed: int}
     */
    public function applyPending(CaddyAgent $agent): array
    {
        $applied = 0;
        $failed = 0;

        CaddyConfigChange::query()
            ->where('status', 'requested')
            ->orderBy('id')
            ->get()
            ->each(function (CaddyConfigChange $change) use ($agent, &$applied, &$failed): void {
                try {
                    if (! is_file($change->draft_path)) {
                        throw new RuntimeException('The draft file is missing on disk.');
                    }

                    $agent->apply($change->draft_path, $change->target_path);

                    $change->update([
                        'status' => 'applied',
                        'message' => 'Validated, backed up and reloaded by panel-caddy.',
                        'completed_at' => now(),
                    ]);

                    app(ActivityLogger::class)->log(
                        'caddy.apply',
                        'Applied web server configuration to '.$change->target_path,
                        ['target' => $change->target_path, 'change_id' => $change->getKey(), 'requested_by' => $change->requested_by],
                        subject: $change,
                    );

                    @unlink($change->draft_path);
                    $applied++;
                } catch (Throwable $exception) {
                    report($exception);

                    $change->update([
                        'status' => 'failed',
                        'message' => $exception->getMessage(),
                        'completed_at' => now(),
                    ]);

                    app(ActivityLogger::class)->log(
                        'caddy.apply',
                        'Failed to apply the web server configuration to '.$change->target_path,
                        ['target' => $change->target_path, 'change_id' => $change->getKey(), 'error' => $exception->getMessage()],
                        subject: $change,
                    );

                    $failed++;
                }
            });

        return ['applied' => $applied, 'failed' => $failed];
    }

    private function relativeName(string $path): string
    {
        $directory = realpath($this->directory());

        if ($directory === false) {
            return basename($path);
        }

        return ltrim((string) substr($path, strlen($directory)), DIRECTORY_SEPARATOR);
    }

    private function isWithin(string $path, string $root): bool
    {
        return $path === $root
            || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
