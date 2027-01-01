<?php

namespace App\Services\Backups;

use App\Models\LocalBackup;
use App\Services\Alerting\AlertService;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Encrypted offsite copies (S3 / R2 / B2), restore drills and the
 * last-successful-backup watchdog.
 */
class OffsiteBackupManager
{
    public function __construct(
        private BackupEncryptor $encryptor,
        private AlertService $alerts,
        private ActivityLogger $activity,
    ) {}

    public function store(): S3ObjectStore
    {
        return S3ObjectStore::fromConfig();
    }

    public function configured(): bool
    {
        return (bool) config('panel.offsite_backup.enabled', false) && $this->store()->configured();
    }

    /**
     * Encrypt a finished local backup and upload it to the offsite bucket.
     * Updates the backup row's offsite_* fields; rethrows after recording.
     */
    public function upload(LocalBackup $backup): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('Offsite backup storage is not configured. Set PANEL_OFFSITE_S3_* in the server .env.');
        }

        if ($backup->status !== 'success') {
            throw new RuntimeException('Only successful local backups can be uploaded offsite.');
        }

        $source = (string) $backup->file_path;

        if ($source === '' || ! is_file($source)) {
            $message = 'The local backup file no longer exists on this server.';
            $backup->update(['offsite_status' => 'failed', 'offsite_error' => $message]);

            throw new RuntimeException($message);
        }

        $backupKey = $backup->offsite_key ?: $backup->created_at->format('Y/m').'/'.$backup->file_name.'.enc';
        $encryptedPath = tempnam(sys_get_temp_dir(), 'panel-offsite-');

        if ($encryptedPath === false) {
            throw new RuntimeException('Could not create a temporary file for encryption.');
        }

        $backup->update(['offsite_status' => 'uploading', 'offsite_error' => null]);

        try {
            $this->encryptor->encryptFile($source, $encryptedPath);
            $storedKey = $this->store()->upload($backupKey, $encryptedPath);

            $backup->update([
                'offsite_status' => 'success',
                'offsite_key' => $backupKey,
                'offsite_uploaded_at' => now(),
                'offsite_error' => null,
                'encrypted' => true,
            ]);

            $this->activity->log(
                'backup.offsite.upload',
                'Uploaded encrypted offsite backup '.$backup->file_name,
                ['key' => $storedKey, 'size_bytes' => $backup->size_bytes],
                subject: $backup,
            );
        } catch (Throwable $exception) {
            $backup->update([
                'offsite_status' => 'failed',
                'offsite_error' => $exception->getMessage(),
            ]);

            report($exception);

            throw $exception;
        } finally {
            if (is_file($encryptedPath)) {
                @unlink($encryptedPath);
            }
        }
    }

    /**
     * Retry backups whose offsite upload failed or never ran.
     */
    public function retryPending(int $limit = 25): int
    {
        if (! $this->configured()) {
            return 0;
        }

        $lock = Cache::lock('offsite-backup-uploader', 1800);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $pending = LocalBackup::query()
                ->where('status', 'success')
                ->whereNull('offsite_key')
                ->whereIn('offsite_status', ['failed', 'requested', 'uploading'])
                ->oldest('id')
                ->limit($limit)
                ->get();

            $uploaded = 0;

            foreach ($pending as $backup) {
                try {
                    $this->upload($backup);
                    $uploaded++;
                } catch (Throwable) {
                    // upload() already recorded the failure for this backup.
                }
            }

            return $uploaded;
        } finally {
            $lock->release();
        }
    }

    public function deleteRemote(LocalBackup $backup): void
    {
        if (blank($backup->offsite_key) || ! $this->configured()) {
            return;
        }

        try {
            $this->store()->delete((string) $backup->offsite_key);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Download the newest offsite backup, decrypt it and prove the archive is
     * readable. This is the scheduled restore drill.
     *
     * @return array{ok: bool, message: string, file_name: string|null}
     */
    public function runDrill(?LocalBackup $backup = null): array
    {
        $backup ??= LocalBackup::query()
            ->whereNotNull('offsite_key')
            ->where('offsite_status', 'success')
            ->latest('offsite_uploaded_at')
            ->first();

        if ($backup === null) {
            $message = 'No offsite backup is available for a restore drill.';

            $this->alerts->raise(
                key: 'backup:offsite:drill',
                type: 'backup',
                severity: 'warning',
                title: 'Offsite restore drill has no backup to test',
                body: $message,
            );

            return ['ok' => false, 'message' => $message, 'file_name' => null];
        }

        if (! $this->configured()) {
            $message = 'Offsite backup storage is not configured.';

            return ['ok' => false, 'message' => $message, 'file_name' => $backup->file_name];
        }

        $encryptedPath = tempnam(sys_get_temp_dir(), 'panel-drill-enc-');
        $decryptedPath = tempnam(sys_get_temp_dir(), 'panel-drill-dec-');

        if ($encryptedPath === false || $decryptedPath === false) {
            throw new RuntimeException('Could not create temporary files for the restore drill.');
        }

        try {
            $this->store()->download((string) $backup->offsite_key, $encryptedPath);
            $this->encryptor->decryptFile($encryptedPath, $decryptedPath);
            $verification = $this->verifyArchive($decryptedPath, (string) $backup->file_name);

            $result = [
                'ok' => $verification['ok'],
                'message' => $verification['message'],
                'file_name' => $backup->file_name,
            ];

            $backup->update([
                'verify_status' => $result['ok'] ? 'passed' : 'failed',
                'verify_message' => $result['message'],
                'verified_at' => now(),
            ]);

            if ($result['ok']) {
                $this->alerts->resolve(
                    key: 'backup:offsite:drill',
                    title: 'Offsite restore drill passed',
                    body: $result['message'],
                );
            } else {
                $this->alerts->raise(
                    key: 'backup:offsite:drill',
                    type: 'backup',
                    severity: 'critical',
                    title: 'Offsite restore drill failed',
                    body: $result['message'],
                );
            }

            $this->activity->log(
                'backup.offsite.drill',
                'Offsite restore drill '.($result['ok'] ? 'passed' : 'failed').' for '.($backup->file_name ?? 'backup'),
                ['backup_id' => $backup->getKey(), 'ok' => $result['ok']],
                subject: $backup,
            );

            return $result;
        } catch (Throwable $exception) {
            $message = 'Restore drill failed: '.$exception->getMessage();

            $backup->update([
                'verify_status' => 'failed',
                'verify_message' => $message,
                'verified_at' => now(),
            ]);

            $this->alerts->raise(
                key: 'backup:offsite:drill',
                type: 'backup',
                severity: 'critical',
                title: 'Offsite restore drill failed',
                body: $message,
            );

            $this->activity->log(
                'backup.offsite.drill',
                'Offsite restore drill failed',
                ['backup_id' => $backup->getKey(), 'error' => $exception->getMessage()],
                subject: $backup,
            );

            return ['ok' => false, 'message' => $message, 'file_name' => $backup->file_name];
        } finally {
            if (is_file($encryptedPath)) {
                @unlink($encryptedPath);
            }

            if (is_file($decryptedPath)) {
                @unlink($decryptedPath);
            }
        }
    }

    /**
     * Raise an incident when no successful backup has been created recently,
     * or when no offsite upload succeeded while offsite is enabled.
     *
     * @return array{ok: bool, last_backup_at: string|null, message: string}
     */
    public function checkAge(): array
    {
        $hours = max(1, (int) config('panel.backup_watchdog_hours', 48));
        $cutoff = now()->subHours($hours);

        $latest = LocalBackup::query()
            ->where('status', 'success')
            ->latest('completed_at')
            ->first();

        if ($latest === null || ($latest->completed_at ?? $latest->created_at)->lt($cutoff)) {
            $message = $latest === null
                ? 'No successful backup has ever been created.'
                : 'The last successful backup was '.($latest->completed_at ?? $latest->created_at)->diffForHumans()
                    .' (older than '.$hours.' hours).';

            $this->alerts->raise(
                key: 'backup:watchdog',
                type: 'backup',
                severity: 'critical',
                title: 'Backup is stale',
                body: $message,
            );

            return ['ok' => false, 'last_backup_at' => $latest?->completed_at?->toIso8601String(), 'message' => $message];
        }

        if ($this->configured()) {
            $uploadCutoff = now()->subHours($hours);

            $latestUpload = LocalBackup::query()
                ->where('offsite_status', 'success')
                ->whereNotNull('offsite_uploaded_at')
                ->latest('offsite_uploaded_at')
                ->first();

            if ($latestUpload === null || $latestUpload->offsite_uploaded_at->lt($uploadCutoff)) {
                $message = $latestUpload === null
                    ? 'No backup has been uploaded offsite yet.'
                    : 'The last offsite upload was '.$latestUpload->offsite_uploaded_at->diffForHumans().'.';

                $this->alerts->raise(
                    key: 'backup:offsite:watchdog',
                    type: 'backup',
                    severity: 'critical',
                    title: 'Offsite backup is stale',
                    body: $message,
                );

                return ['ok' => false, 'last_backup_at' => $latestUpload?->offsite_uploaded_at?->toIso8601String(), 'message' => $message];
            }

            $this->alerts->resolve(
                key: 'backup:offsite:watchdog',
                title: 'Offsite backup is fresh',
                body: 'Last offsite upload '.$latestUpload->offsite_uploaded_at->diffForHumans().'.',
            );
        }

        $message = 'Last successful backup '.($latest->completed_at ?? $latest->created_at)->diffForHumans().'.';

        $this->alerts->resolve(key: 'backup:watchdog', title: 'Backup is fresh', body: $message);

        return ['ok' => true, 'last_backup_at' => $latest->completed_at?->toIso8601String(), 'message' => $message];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function verifyArchive(string $path, string $fileName): array
    {
        if ((int) filesize($path) === 0) {
            return ['ok' => false, 'message' => 'The decrypted backup is empty.'];
        }

        if (str_ends_with($fileName, '.tar.gz')) {
            $process = new Process(['tar', '-tzf', $path]);
            $process->setTimeout(120);
            $process->run();

            if (! $process->isSuccessful()) {
                return ['ok' => false, 'message' => 'The decrypted archive is not a readable tar.gz: '.trim($process->getErrorOutput())];
            }

            $entries = array_filter(explode("\n", trim($process->getOutput())));

            return [
                'ok' => count($entries) > 0,
                'message' => count($entries) > 0
                    ? 'Decrypted and listed '.count($entries).' archive entr'.(count($entries) === 1 ? 'y' : 'ies').'.'
                    : 'The decrypted tar archive contains no entries.',
            ];
        }

        if (str_ends_with($fileName, '.gz')) {
            $handle = gzopen($path, 'rb');

            if ($handle === false) {
                return ['ok' => false, 'message' => 'The decrypted file is not a readable gzip archive.'];
            }

            $bytes = 0;
            $sample = '';

            try {
                while (! gzeof($handle)) {
                    $chunk = gzread($handle, 1 << 16);

                    if ($chunk === false) {
                        return ['ok' => false, 'message' => 'The decrypted gzip archive is corrupt or truncated.'];
                    }

                    $bytes += strlen($chunk);

                    if (strlen($sample) < 4096) {
                        $sample .= $chunk;
                    }
                }
            } finally {
                gzclose($handle);
            }

            return [
                'ok' => $bytes > 0,
                'message' => $bytes > 0
                    ? 'Decrypted and decompressed '.number_format($bytes).' bytes successfully.'
                    : 'The decrypted gzip archive decompresses to zero bytes.',
            ];
        }

        return ['ok' => true, 'message' => 'Decrypted '.number_format((int) filesize($path)).' bytes successfully.'];
    }
}
