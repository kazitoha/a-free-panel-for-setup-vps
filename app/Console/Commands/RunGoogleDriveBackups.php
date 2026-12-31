<?php

namespace App\Console\Commands;

use App\Services\Backups\GoogleDrive;
use App\Services\Backups\GoogleDriveBackupRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('backups:run {--scheduled : Queue the daily backup if Google Drive backups are enabled}')]
#[Description('Upload requested database backups to Google Drive')]
class RunGoogleDriveBackups extends Command
{
    public function handle(GoogleDrive $googleDrive, GoogleDriveBackupRunner $backups): int
    {
        if ($this->option('scheduled')
            && $googleDrive->isConfigured()
            && $googleDrive->isConnected()
            && $googleDrive->scheduledBackupsEnabled()) {
            $backups->request('Scheduled');
        }

        $processed = $backups->runPending();

        $this->line($processed === 0
            ? 'No requested Google Drive backups.'
            : "Processed {$processed} Google Drive backup(s).");

        return self::SUCCESS;
    }
}
