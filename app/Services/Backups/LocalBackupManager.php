<?php

namespace App\Services\Backups;

use App\Models\LocalBackup;
use App\Services\Databases\DatabaseManager;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class LocalBackupManager
{
    public function __construct(
        private DatabaseDumper $dumper,
        private DatabaseManager $databases,
        private ActivityLogger $activity,
    ) {}

    public function directory(): string
    {
        $directory = (string) config('panel.backup_path', storage_path('app/backups'));

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the backup directory.');
        }

        return rtrim($directory, '/');
    }

    public function requestDatabase(string $database, string $requestedBy): LocalBackup
    {
        $database = trim($database);

        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $database) !== 1) {
            throw new RuntimeException('Invalid database name.');
        }

        $backup = LocalBackup::query()->create([
            'requested_by' => $requestedBy,
            'type' => 'database',
            'target' => $database,
            'status' => 'requested',
        ]);

        $this->activity->log(
            'backup.local.request',
            "Queued a local database backup of {$database}",
            ['type' => 'database', 'target' => $database],
            subject: $backup,
            actor: $requestedBy,
        );

        return $backup;
    }

    public function requestFiles(string $directory, string $requestedBy): LocalBackup
    {
        $directory = $this->validateDirectory($directory);

        $backup = LocalBackup::query()->create([
            'requested_by' => $requestedBy,
            'type' => 'files',
            'target' => $directory,
            'status' => 'requested',
        ]);

        $this->activity->log(
            'backup.local.request',
            "Queued a local file backup of {$directory}",
            ['type' => 'files', 'target' => $directory],
            subject: $backup,
            actor: $requestedBy,
        );

        return $backup;
    }

    /**
     * Queue local database backups that do not have a pending, running or
     * recent successful copy. Runs from the hourly scheduler and skips targets
     * already covered within the last 20 hours.
     */
    public function requestScheduled(): int
    {
        $cutoff = now()->subHours(20);
        $queued = 0;

        foreach (app(DatabaseBackupTargets::class)->names() as $database) {
            $covered = LocalBackup::query()
                ->where('type', 'database')
                ->where('target', $database)
                ->where(function ($query) use ($cutoff): void {
                    $query
                        ->whereIn('status', ['requested', 'running'])
                        ->orWhere(function ($inner) use ($cutoff): void {
                            $inner->where('status', 'success')
                                ->where('completed_at', '>=', $cutoff);
                        });
                })
                ->exists();

            if ($covered) {
                continue;
            }

            $this->requestDatabase($database, 'Scheduled');
            $queued++;
        }

        return $queued;
    }

    public function runPending(): int
    {
        $lock = Cache::lock('local-backup-runner', 1800);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $pending = LocalBackup::query()
                ->where('status', 'requested')
                ->oldest('id')
                ->get();

            foreach ($pending as $backup) {
                $backup->update(['status' => 'running']);

                try {
                    $result = $backup->type === 'files'
                        ? $this->createFileBackup($backup)
                        : $this->createDatabaseBackup($backup);

                    $backup->update([
                        'status' => 'success',
                        'file_name' => $result['file_name'],
                        'file_path' => $result['file_path'],
                        'size_bytes' => $result['size_bytes'],
                        'message' => $result['message'],
                        'completed_at' => now(),
                    ]);

                    $this->activity->log(
                        'backup.local.run',
                        'Created local '.$backup->type.' backup of '.$backup->target,
                        [
                            'type' => $backup->type,
                            'target' => $backup->target,
                            'file' => $result['file_name'],
                            'size_bytes' => $result['size_bytes'],
                        ],
                        subject: $backup,
                    );

                    $offsite = app(OffsiteBackupManager::class);

                    if ($offsite->configured()) {
                        $backup->update(['offsite_status' => 'pending']);

                        try {
                            $offsite->upload($backup->refresh());
                        } catch (Throwable) {
                            // The offsite upload failure is stored on the backup row; the local copy is still valid.
                        }
                    }
                } catch (Throwable $exception) {
                    report($exception);

                    $backup->update([
                        'status' => 'failed',
                        'message' => $exception->getMessage(),
                        'completed_at' => now(),
                    ]);
                }
            }

            $this->prune();

            return $pending->count();
        } finally {
            $lock->release();
        }
    }

    public function delete(LocalBackup $backup): void
    {
        if (in_array($backup->status, ['requested', 'running'], true)) {
            throw new RuntimeException('This backup is still queued or running.');
        }

        if ($backup->file_path && is_file($backup->file_path) && $this->isInsideBackupDirectory($backup->file_path)) {
            @unlink($backup->file_path);
        }

        app(OffsiteBackupManager::class)->deleteRemote($backup);

        $backup->delete();

        $this->activity->log(
            'backup.local.delete',
            'Deleted local backup '.$backup->file_name,
            ['type' => $backup->type, 'target' => $backup->target],
        );
    }

    public function pathFor(LocalBackup $backup): ?string
    {
        $path = (string) $backup->file_path;

        if ($path === '' || ! is_file($path) || ! $this->isInsideBackupDirectory($path)) {
            return null;
        }

        return $path;
    }

    public function validateDirectory(string $directory): string
    {
        $real = realpath($directory);

        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException('The selected directory does not exist.');
        }

        $allowed = array_map(
            fn (string $root): string => realpath($root) ?: rtrim($root, '/'),
            (array) config('panel.domain_roots', ['/var/www']),
        );

        $allowed[] = realpath(base_path()) ?: base_path();

        foreach ($allowed as $root) {
            if ($root !== '' && ($real === $root || str_starts_with($real, rtrim($root, '/').'/'))) {
                return $real;
            }
        }

        throw new RuntimeException('Backups are only allowed for directories under '.implode(', ', $allowed).'.');
    }

    /**
     * @return array{file_name: string, file_path: string, size_bytes: int, message: string}
     */
    private function createDatabaseBackup(LocalBackup $backup): array
    {
        $dump = $this->dumper->create($backup->target);
        $directory = $this->directory();
        $safeTarget = preg_replace('/[^A-Za-z0-9_.-]/', '_', $backup->target) ?: 'database';
        $fileName = $safeTarget.'-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sql.gz';
        $destination = $directory.'/'.$fileName;

        if (! @rename($dump['path'], $destination)) {
            @copy($dump['path'], $destination);
            @unlink($dump['path']);
        }

        if (! is_file($destination)) {
            throw new RuntimeException('Could not move the database dump into the backup directory.');
        }

        @chmod($destination, 0600);

        return [
            'file_name' => $fileName,
            'file_path' => $destination,
            'size_bytes' => (int) filesize($destination),
            'message' => "Database backup of {$backup->target} created.",
        ];
    }

    /**
     * @return array{file_name: string, file_path: string, size_bytes: int, message: string}
     */
    private function createFileBackup(LocalBackup $backup): array
    {
        $directory = $this->directory();
        $target = $this->validateDirectory($backup->target);
        $safeTarget = preg_replace('/[^A-Za-z0-9_.-]/', '_', basename($target)) ?: 'files';
        $fileName = $safeTarget.'-files-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.tar.gz';
        $destination = $directory.'/'.$fileName;

        $process = new Process([
            'tar',
            '-czf',
            $destination,
            '-C',
            dirname($target),
            basename($target),
        ]);
        $process->setTimeout(3600);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($destination)) {
            @unlink($destination);

            throw new RuntimeException('tar failed: '.trim($process->getErrorOutput() ?: 'unknown error'));
        }

        @chmod($destination, 0600);

        return [
            'file_name' => $fileName,
            'file_path' => $destination,
            'size_bytes' => (int) filesize($destination),
            'message' => "File backup of {$target} created.",
        ];
    }

    public function prune(): int
    {
        $days = max(1, (int) config('panel.backup_retention_days', 14));
        $cutoff = now()->subDays($days);
        $deleted = 0;

        LocalBackup::query()
            ->whereIn('status', ['success', 'failed'])
            ->where('created_at', '<', $cutoff)
            ->get()
            ->each(function (LocalBackup $backup) use (&$deleted): void {
                if ($backup->file_path && is_file($backup->file_path) && $this->isInsideBackupDirectory($backup->file_path)) {
                    @unlink($backup->file_path);
                }

                $backup->delete();
                $deleted++;
            });

        return $deleted;
    }

    private function isInsideBackupDirectory(string $path): bool
    {
        $directory = realpath($this->directory());

        if ($directory === false) {
            return false;
        }

        $real = realpath($path);

        return $real !== false && str_starts_with($real, $directory.DIRECTORY_SEPARATOR);
    }
}
