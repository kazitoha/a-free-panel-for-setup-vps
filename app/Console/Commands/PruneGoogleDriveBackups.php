<?php

namespace App\Console\Commands;

use App\Models\GoogleDriveBackup;
use App\Services\Backups\GoogleDrive;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('backups:prune {--days= : Retention window in days}')]
#[Description('Delete Google Drive database backups older than the retention window')]
class PruneGoogleDriveBackups extends Command
{
    public function handle(GoogleDrive $googleDrive): int
    {
        $days = (int) ($this->option('days') ?: config('services.google_drive.retention_days', 30));

        if (! $googleDrive->isConfigured() || ! $googleDrive->isConnected()) {
            $this->line('Google Drive is not connected. Skipping backup cleanup.');

            return self::SUCCESS;
        }

        try {
            $deletedFiles = $googleDrive->pruneBackups($days);
        } catch (Throwable $exception) {
            report($exception);

            $this->error('Could not clean up Google Drive backups: '.$exception->getMessage());

            return self::FAILURE;
        }

        $deletedRecords = GoogleDriveBackup::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->line("Deleted {$deletedFiles} Google Drive file(s) and {$deletedRecords} history record(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
