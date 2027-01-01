<?php

namespace App\Console\Commands;

use App\Services\Backups\OffsiteBackupManager;
use Illuminate\Console\Command;

class CheckBackupAge extends Command
{
    protected $signature = 'backups:watchdog';

    protected $description = 'Alert when the last successful (or offsite) backup is older than the configured threshold';

    public function handle(OffsiteBackupManager $offsite): int
    {
        $result = $offsite->checkAge();

        $result['ok'] ? $this->info($result['message']) : $this->warn($result['message']);

        return self::SUCCESS;
    }
}
