<?php

namespace App\Console\Commands;

use App\Models\GoogleDriveBackup;
use App\Services\Alerting\AlertService;
use App\Services\Backups\BackupVerifier;
use App\Services\Support\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class VerifyBackups extends Command
{
    protected $signature = 'backups:verify
                            {--id= : Verify one backup row by id}
                            {--database= : Verify the latest backup of one database}
                            {--no-alert : Do not raise or resolve incidents}';

    protected $description = 'Download stored Google Drive backups and prove they can be restored';

    public function handle(BackupVerifier $verifier, AlertService $alerts, ActivityLogger $activity): int
    {
        $backups = $this->backups();

        if ($backups->isEmpty()) {
            $this->line('No successful Google Drive backups to verify.');

            return self::SUCCESS;
        }

        $failures = 0;

        foreach ($backups as $backup) {
            $result = $verifier->verify($backup);
            $database = (string) ($backup->database_name ?? 'database');

            if ($result['ok']) {
                $this->line("{$database}: OK — {$result['message']}");
            } else {
                $failures++;
                $this->error("{$database}: FAILED — {$result['message']}");
            }

            if ($this->option('no-alert')) {
                continue;
            }

            if ($result['ok']) {
                $alerts->resolve(
                    key: 'backup:verify:'.$database,
                    title: 'Backup verified: '.$database,
                    body: $result['message'],
                );
            } else {
                $alerts->raise(
                    key: 'backup:verify:'.$database,
                    type: 'backup',
                    severity: 'critical',
                    title: 'Backup verification failed: '.$database,
                    body: $result['message'].' The stored backup may not be restorable.',
                );
            }
        }

        $activity->log(
            'backup.verify',
            'Verified '.$backups->count().' backup(s): '.($backups->count() - $failures).' passed, '.$failures.' failed',
            ['backup_ids' => $backups->pluck('id')->all(), 'failures' => $failures],
            actor: 'System',
        );

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return Collection<int, GoogleDriveBackup>
     */
    private function backups()
    {
        if ($id = $this->option('id')) {
            return GoogleDriveBackup::query()
                ->whereKey($id)
                ->where('status', 'success')
                ->whereNotNull('drive_file_id')
                ->get();
        }

        $query = GoogleDriveBackup::query()
            ->where('status', 'success')
            ->whereNotNull('drive_file_id');

        if ($database = $this->option('database')) {
            return $query->where('database_name', $database)->latest('id')->limit(1)->get();
        }

        $latestIds = GoogleDriveBackup::query()
            ->selectRaw('max(id)')
            ->where('status', 'success')
            ->whereNotNull('drive_file_id')
            ->groupBy('database_name');

        return $query->whereIn('id', $latestIds)->orderBy('database_name')->get();
    }
}
