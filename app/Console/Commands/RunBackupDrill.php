<?php

namespace App\Console\Commands;

use App\Models\LocalBackup;
use App\Services\Backups\OffsiteBackupManager;
use Illuminate\Console\Command;

class RunBackupDrill extends Command
{
    protected $signature = 'backups:drill {--id= : Local backup row id to test from offsite storage}';

    protected $description = 'Download the latest encrypted offsite backup, decrypt it and verify the archive is restorable';

    public function handle(OffsiteBackupManager $offsite): int
    {
        if (! $offsite->configured()) {
            $this->line('Offsite backup storage is not configured; skipping restore drill.');

            return self::SUCCESS;
        }

        $backup = $this->option('id') !== null
            ? LocalBackup::query()->find((int) $this->option('id'))
            : null;

        $result = $offsite->runDrill($backup);

        if ($result['ok']) {
            $this->info($result['message']);

            return self::SUCCESS;
        }

        $this->error($result['message']);

        return self::FAILURE;
    }
}
