<?php

namespace App\Console\Commands;

use App\Services\Backups\BackupRestoreManager;
use Illuminate\Console\Command;

class RunBackupRestores extends Command
{
    protected $signature = 'backups:restore';

    protected $description = 'Run queued local backup restore requests';

    public function handle(BackupRestoreManager $restores): int
    {
        $count = $restores->runPending();

        if ($count > 0) {
            $this->line("Processed {$count} restore request(s).");
        }

        return self::SUCCESS;
    }
}
