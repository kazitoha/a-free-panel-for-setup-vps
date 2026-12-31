<?php

namespace App\Services\Backups;

use App\Models\GoogleDriveBackup;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Throwable;

class GoogleDriveBackupRunner
{
    public function __construct(
        private DatabaseDumper $databaseDumper,
        private GoogleDrive $googleDrive,
        private DatabaseBackupTargets $targets,
    ) {}

    public function request(string $requestedBy): int
    {
        $databases = $this->targets->names();

        foreach ($databases as $database) {
            GoogleDriveBackup::query()->create([
                'requested_by' => $requestedBy,
                'database_name' => $database,
                'status' => 'requested',
            ]);
        }

        app(ActivityLogger::class)->log(
            'backup.request',
            'Queued '.count($databases).' database backup(s): '.implode(', ', $databases),
            ['databases' => $databases],
            actor: $requestedBy,
        );

        return count($databases);
    }

    public function runPending(): int
    {
        $lock = Cache::lock('google-drive-backup-runner', 21600);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $pending = GoogleDriveBackup::query()
                ->where('status', 'requested')
                ->oldest('id')
                ->get();

            foreach ($pending as $backup) {
                $backup->update(['status' => 'running']);

                $temporaryBackup = null;

                try {
                    $database = $backup->database_name;
                    $temporaryBackup = $this->databaseDumper->create(is_string($database) && $database !== '' ? $database : null);
                    $uploaded = $this->googleDrive->uploadBackup($temporaryBackup);

                    $backup->update([
                        'status' => 'success',
                        'file_name' => $uploaded['name'],
                        'drive_file_id' => $uploaded['id'],
                        'size_bytes' => $uploaded['size_bytes'],
                        'message' => 'Uploaded to Google Drive.',
                        'completed_at' => now(),
                    ]);

                    app(ActivityLogger::class)->log(
                        'backup.run',
                        'Uploaded the '.$backup->database_name.' backup to Google Drive',
                        ['database' => $backup->database_name, 'file' => $uploaded['name'], 'size_bytes' => $uploaded['size_bytes']],
                        subject: $backup,
                    );
                } catch (Throwable $exception) {
                    report($exception);

                    $backup->update([
                        'status' => 'failed',
                        'message' => $exception instanceof GoogleDrivePermissionException
                            ? $exception->getMessage()
                            : 'Backup failed. Check the application log for details.',
                        'completed_at' => now(),
                    ]);

                    app(ActivityLogger::class)->log(
                        'backup.run',
                        'Backup of '.$backup->database_name.' failed',
                        ['database' => $backup->database_name, 'error' => $exception->getMessage()],
                        subject: $backup,
                    );
                } finally {
                    if (is_array($temporaryBackup) && is_file($temporaryBackup['path'])) {
                        @unlink($temporaryBackup['path']);
                    }
                }
            }

            return $pending->count();
        } finally {
            $lock->release();
        }
    }
}
