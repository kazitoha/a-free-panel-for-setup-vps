<?php

namespace App\Services\Domains;

use App\Models\Domain;
use App\Models\DomainBackup;
use App\Services\Backups\DatabaseDumper;
use App\Services\Databases\DatabaseManager;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Per-site backups: files + optional database + Caddy block in one archive.
 * Create and restore requests run from the CLI scheduler.
 */
class DomainBackupManager
{
    public function __construct(
        private DatabaseDumper $dumper,
        private DatabaseManager $databases,
        private DomainManager $domains,
        private ActivityLogger $activity,
    ) {}

    public function directory(): string
    {
        $directory = rtrim((string) config('panel.domain_backup_path', storage_path('app/site-backups')), '/');

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the site backup directory.');
        }

        return $directory;
    }

    public function request(Domain $domain, string $requestedBy): DomainBackup
    {
        $source = $domain->resolvedAppRoot() ?: $domain->document_root;

        if ($source === null || ! is_dir($source)) {
            throw new RuntimeException('The site files do not exist yet; create the document root first.');
        }

        $includesDatabase = filled($domain->database_name);
        $backup = DomainBackup::query()->create([
            'domain_id' => $domain->getKey(),
            'requested_by' => $requestedBy,
            'status' => 'requested',
            'includes_files' => true,
            'includes_database' => $includesDatabase,
        ]);

        $this->activity->log(
            'domain.backup.request',
            "Queued a site backup for {$domain->domain}",
            ['domain' => $domain->domain, 'database' => $includesDatabase ? $domain->database_name : null],
            subject: $domain,
            actor: $requestedBy,
        );

        return $backup;
    }

    public function requestRestore(DomainBackup $backup, string $requestedBy): void
    {
        if ($backup->status !== 'success' || ! is_file((string) $backup->file_path)) {
            throw new RuntimeException('That backup is not ready to restore.');
        }

        $backup->update([
            'restore_requested_at' => now(),
            'restore_requested_by' => $requestedBy,
            'restore_status' => 'requested',
            'restore_message' => null,
            'restore_completed_at' => null,
        ]);

        $this->activity->log(
            'domain.backup.restore.request',
            "Queued a site restore from backup #{$backup->getKey()}",
            ['backup_id' => $backup->getKey(), 'domain_id' => $backup->domain_id],
            subject: $backup->domain,
            actor: $requestedBy,
        );
    }

    public function runPending(): int
    {
        $lock = Cache::lock('domain-backup-runner', 1800);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $count = 0;

            DomainBackup::query()
                ->where(function ($query): void {
                    $query->where('status', 'requested')
                        ->orWhere('restore_status', 'requested');
                })
                ->oldest('id')
                ->get()
                ->each(function (DomainBackup $backup) use (&$count): void {
                    $count += $this->process($backup) ? 1 : 0;
                });

            return $count;
        } finally {
            $lock->release();
        }
    }

    public function process(DomainBackup $backup): bool
    {
        if ($backup->restore_status === 'requested') {
            return $this->restore($backup);
        }

        if ($backup->status === 'requested') {
            return $this->create($backup);
        }

        return false;
    }

    public function create(DomainBackup $backup): bool
    {
        $backup->loadMissing('domain');
        $domain = $backup->domain;

        if ($domain === null) {
            $backup->update(['status' => 'failed', 'message' => 'The domain was deleted.', 'completed_at' => now()]);

            return false;
        }

        $backup->update(['status' => 'running']);

        $staging = null;

        try {
            $staging = $this->makeTempDirectory();
            $source = $domain->resolvedAppRoot() ?: $domain->document_root;

            if ($source !== null && is_dir($source)) {
                $this->archiveDirectory($source, $staging.'/files.tar.gz');
            } else {
                throw new RuntimeException('The site files do not exist.');
            }

            $databaseName = null;

            if ($backup->includes_database && filled($domain->database_name)) {
                if ($this->databases->available()) {
                    $dump = $this->dumper->create((string) $domain->database_name);
                    $this->copyFile($dump['path'], $staging.'/database.sql.gz');
                    @unlink($dump['path']);
                    $databaseName = (string) $domain->database_name;
                } else {
                    $backup->update(['includes_database' => false]);
                }
            }

            try {
                file_put_contents($staging.'/caddy.txt', $this->domains->block($domain)."\n");
            } catch (Throwable) {
                // Proxy/custom blocks may be invalid in edge cases; the archive still contains the files and database.
            }

            $safeDomain = preg_replace('/[^a-z0-9.-]/', '_', strtolower($domain->domain)) ?: 'site';
            $fileName = 'site-'.$safeDomain.'-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.tar.gz';
            $destination = $this->directory().'/'.$fileName;

            $process = new Process(['tar', '-czf', $destination, '-C', $staging, '.']);
            $process->setTimeout(1800);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($destination)) {
                @unlink($destination);

                throw new RuntimeException('tar failed: '.trim($process->getErrorOutput() ?: 'unknown error'));
            }

            @chmod($destination, 0600);

            $message = sprintf(
                'Site backup of %s created%s.',
                $domain->domain,
                $databaseName !== null ? " including database {$databaseName}" : '',
            );

            $backup->update([
                'status' => 'success',
                'file_name' => $fileName,
                'file_path' => $destination,
                'size_bytes' => (int) filesize($destination),
                'includes_database' => $databaseName !== null,
                'message' => $message,
                'completed_at' => now(),
            ]);

            $this->activity->log('domain.backup.run', $message, [
                'domain' => $domain->domain,
                'file' => $fileName,
                'size_bytes' => $backup->size_bytes,
            ], subject: $domain);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            $backup->update([
                'status' => 'failed',
                'message' => $exception->getMessage(),
                'completed_at' => now(),
            ]);

            return false;
        } finally {
            if ($staging !== null) {
                $this->removeDirectory($staging);
            }
        }
    }

    public function restore(DomainBackup $backup): bool
    {
        $backup->loadMissing('domain');
        $domain = $backup->domain;
        $backup->update(['restore_status' => 'running', 'restore_message' => null]);

        $staging = null;

        try {
            if ($domain === null) {
                throw new RuntimeException('The domain was deleted.');
            }

            $path = $this->pathFor($backup);

            if ($path === null) {
                throw new RuntimeException('The backup archive is missing.');
            }

            $staging = $this->makeTempDirectory();
            $extract = new Process(['tar', '-xzf', $path, '-C', $staging, '--no-same-owner']);
            $extract->setTimeout(1800);
            $extract->run();

            if (! $extract->isSuccessful()) {
                throw new RuntimeException('Could not extract the backup archive: '.trim($extract->getErrorOutput()));
            }

            $filesArchive = $staging.'/files.tar.gz';
            $source = $domain->resolvedAppRoot() ?: $domain->document_root;

            if (! is_file($filesArchive) || $source === null || ! is_dir($source)) {
                throw new RuntimeException('The backup files or the domain directory are missing.');
            }

            $this->assertSafeArchive($filesArchive);

            $restoreFiles = new Process(['tar', '-xzf', $filesArchive, '-C', dirname($source), '--no-same-owner', '--overwrite']);
            $restoreFiles->setTimeout(1800);
            $restoreFiles->run();

            if (! $restoreFiles->isSuccessful()) {
                throw new RuntimeException('Could not restore the site files: '.trim($restoreFiles->getErrorOutput()));
            }

            $databaseMessage = 'no database in this backup';

            if (is_file($staging.'/database.sql.gz') && filled($domain->database_name)) {
                $this->restoreDatabase((string) $domain->database_name, $staging.'/database.sql.gz');
                $databaseMessage = "database {$domain->database_name} restored";
            }

            $message = "Site files restored from backup #{$backup->getKey()} ({$databaseMessage}).";

            $backup->update([
                'restore_status' => 'success',
                'restore_message' => $message,
                'restore_completed_at' => now(),
            ]);

            $this->activity->log('domain.backup.restore', $message, [
                'backup_id' => $backup->getKey(),
                'domain' => $domain->domain,
            ], subject: $domain);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            $backup->update([
                'restore_status' => 'failed',
                'restore_message' => $exception->getMessage(),
                'restore_completed_at' => now(),
            ]);

            return false;
        } finally {
            if ($staging !== null) {
                $this->removeDirectory($staging);
            }
        }
    }

    public function delete(DomainBackup $backup): void
    {
        if (in_array($backup->status, ['requested', 'running'], true)) {
            throw new RuntimeException('This backup is still queued or running.');
        }

        if ($backup->file_path && is_file($backup->file_path) && $this->isInsideDirectory($backup->file_path)) {
            @unlink($backup->file_path);
        }

        $domain = $backup->domain;
        $backup->delete();

        $this->activity->log('domain.backup.delete', 'Deleted a site backup', ['backup_id' => $backup->getKey()], subject: $domain);
    }

    public function pathFor(DomainBackup $backup): ?string
    {
        $path = (string) $backup->file_path;

        if ($path === '' || ! is_file($path) || ! $this->isInsideDirectory($path)) {
            return null;
        }

        return $path;
    }

    private function archiveDirectory(string $source, string $archive): void
    {
        $process = new Process([
            'tar',
            '-czf',
            $archive,
            '-C',
            dirname(rtrim($source, '/')),
            basename(rtrim($source, '/')),
        ]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($archive)) {
            @unlink($archive);

            throw new RuntimeException('Could not archive the site files: '.trim($process->getErrorOutput()));
        }
    }

    private function assertSafeArchive(string $archive): void
    {
        $process = new Process(['tar', '-tzf', $archive]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not read the files archive.');
        }

        foreach (preg_split('/\r\n|\r|\n/', trim($process->getOutput())) ?: [] as $entry) {
            if ($entry === '') {
                continue;
            }

            if (str_starts_with($entry, '/') || str_contains($entry, '..')) {
                throw new RuntimeException('The backup archive contains an unsafe path.');
            }
        }
    }

    private function restoreDatabase(string $database, string $dumpPath): void
    {
        if (preg_match('/^[A-Za-z0-9_$-]+$/', $database) !== 1) {
            throw new RuntimeException('The database name contains unsupported characters.');
        }

        $config = (array) config('database.connections.mysql_admin');

        if (($config['driver'] ?? null) !== 'mysql' || empty($config['username'])) {
            throw new RuntimeException('MySQL admin access is not configured, so the database cannot be restored.');
        }

        $password = config('services.mysql_backup.password') ?: ($config['password'] ?? '');
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $username = (string) $config['username'];

        $command = sprintf(
            'gzip -dc %s | mysql --host=%s --user=%s %s',
            escapeshellarg($dumpPath),
            escapeshellarg($host),
            escapeshellarg($username),
            escapeshellarg($database),
        );

        $process = new Process(['bash', '-c', $command], base_path(), ['MYSQL_PWD' => (string) $password]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('mysql restore failed: '.trim($process->getErrorOutput() ?: 'unknown error'));
        }
    }

    private function makeTempDirectory(): string
    {
        $path = rtrim($this->directory(), '/').'/tmp-'.bin2hex(random_bytes(6));

        if (! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Could not create a temporary backup directory.');
        }

        return $path;
    }

    private function copyFile(string $source, string $destination): void
    {
        if (! @copy($source, $destination)) {
            throw new RuntimeException('Could not copy a file into the site backup.');
        }

        @chmod($destination, 0600);
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($path);
    }

    private function isInsideDirectory(string $path): bool
    {
        $directory = realpath($this->directory());
        $real = realpath($path);

        return $directory !== false && $real !== false && str_starts_with($real, $directory.DIRECTORY_SEPARATOR);
    }
}
