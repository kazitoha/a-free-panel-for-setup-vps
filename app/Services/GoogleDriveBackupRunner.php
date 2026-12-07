<?php

namespace App\Services;

use App\Models\GoogleDriveBackup;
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
                } catch (Throwable $exception) {
                    report($exception);

                    $backup->update([
                        'status' => 'failed',
                        'message' => $exception instanceof GoogleDrivePermissionException
                            ? $exception->getMessage()
                            : 'Backup failed. Check the application log for details.',
                        'completed_at' => now(),
                    ]);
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
