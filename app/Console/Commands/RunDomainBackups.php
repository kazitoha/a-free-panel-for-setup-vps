<?php

namespace App\Console\Commands;

use App\Services\Domains\DomainBackupManager;
use Illuminate\Console\Command;

class RunDomainBackups extends Command
{
    protected $signature = 'domains:backups';

    protected $description = 'Run queued per-site backups and restores';

    public function handle(DomainBackupManager $backups): int
    {
        $count = $backups->runPending();

        if ($count > 0) {
            $this->line("site backups processed: {$count}");
        }

        return self::SUCCESS;
    }
}
