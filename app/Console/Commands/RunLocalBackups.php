<?php

namespace App\Console\Commands;

use App\Services\Backups\LocalBackupManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('backups:run-local {--scheduled : Queue the daily local database backup when one has not succeeded recently}')]
#[Description('Process requested local database and file backups')]
class RunLocalBackups extends Command
{
    public function handle(LocalBackupManager $backups): int
    {
        if ($this->option('scheduled')) {
            $queued = $backups->requestScheduled();

            if ($queued > 0) {
                $this->line("Queued {$queued} scheduled local backup(s).");
            }
        }

        $processed = $backups->runPending();

        $this->line($processed === 0
            ? 'No requested local backups.'
            : "Processed {$processed} local backup(s).");

        return self::SUCCESS;
    }
}
