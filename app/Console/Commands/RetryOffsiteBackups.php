<?php

namespace App\Console\Commands;

use App\Models\LocalBackup;
use App\Services\Backups\OffsiteBackupManager;
use Illuminate\Console\Command;

class RetryOffsiteBackups extends Command
{
    protected $signature = 'backups:offsite
                            {--id= : Upload one local backup row by id}
                            {--retry : Retry failed/pending offsite uploads}';

    protected $description = 'Encrypt and upload finished local backups to the configured S3/R2/B2 bucket, or retry failed uploads';

    public function handle(OffsiteBackupManager $offsite): int
    {
        if (! $offsite->configured()) {
            $this->line('Offsite backup storage is not configured.');

            return self::SUCCESS;
        }

        if ($this->option('id') !== null) {
            $backup = LocalBackup::query()->find((int) $this->option('id'));

            if ($backup === null) {
                $this->error('Backup row not found.');

                return self::FAILURE;
            }

            try {
                $offsite->upload($backup);
                $this->info('Uploaded '.$backup->file_name.' to '.$backup->offsite_key);

                return self::SUCCESS;
            } catch (\Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $count = $offsite->retryPending();

        if ($count > 0) {
            $this->info("Uploaded {$count} offsite backup(s).");
        }

        return self::SUCCESS;
    }
}
