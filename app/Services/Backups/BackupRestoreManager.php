<?php

namespace App\Services\Backups;

use App\Models\BackupRestore;
use App\Models\LocalBackup;
use App\Services\Alerting\AlertService;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Restores a local backup (MySQL/SQLite dump or files archive) from the CLI
 * scheduler. The web UI only queues a restore row; every restore first writes
 * a safety backup so the current data can be recovered if the restore fails.
 */
class BackupRestoreManager
{
    private const OUTPUT_LIMIT = 10000;

    public function __construct(
        private LocalBackupManager $backups,
        private DatabaseDumper $dumper,
        private ActivityLogger $activity,
        private AlertService $alerts,
    ) {}

    public function request(LocalBackup $backup, string $requestedBy): BackupRestore
    {
        if ($backup->status !== 'success') {
            throw new RuntimeException('Only a finished, successful backup can be restored.');
        }

        if (! in_array($backup->type, ['database', 'files'], true)) {
            throw new RuntimeException('Unsupported backup type.');
        }

        if ($this->backups->pathFor($backup) === null) {
            throw new RuntimeException('The backup file is missing from the backup directory.');
        }

        $pending = BackupRestore::query()
            ->where('local_backup_id', $backup->getKey())
            ->whereIn('status', [BackupRestore::STATUS_REQUESTED, BackupRestore::STATUS_RUNNING])
            ->exists();

        if ($pending) {
            throw new RuntimeException('A restore for this backup is already queued or running.');
        }

        $restore = BackupRestore::query()->create([
            'local_backup_id' => $backup->getKey(),
            'type' => $backup->type,
            'target' => $backup->target,
            'file_name' => $backup->file_name,
            'status' => BackupRestore::STATUS_REQUESTED,
            'requested_by' => $requestedBy,
        ]);

        $this->activity->log(
            'backup.restore.request',
            "Queued a restore of {$backup->file_name}",
            ['backup_id' => $backup->getKey(), 'type' => $backup->type, 'target' => $backup->target],
            subject: $restore,
            actor: $requestedBy,
        );

        return $restore;
    }

    public function runPending(): int
    {
        $lock = Cache::lock('backup-restore-runner', 1800);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $pending = BackupRestore::query()
                ->where('status', BackupRestore::STATUS_REQUESTED)
                ->oldest('id')
                ->get();

            foreach ($pending as $restore) {
                $this->runOne($restore);
            }

            return $pending->count();
        } finally {
            $lock->release();
        }
    }

    private function runOne(BackupRestore $restore): void
    {
        $restore->update([
            'status' => BackupRestore::STATUS_RUNNING,
            'started_at' => now(),
            'message' => null,
            'output' => null,
        ]);

        $backup = $restore->backup;
        $path = $backup ? $this->backups->pathFor($backup) : null;

        if ($path === null) {
            $this->fail($restore, 'The backup file is missing from the backup directory.');

            return;
        }

        $output = '';
        $safety = null;

        try {
            $safety = $this->safetyBackup($restore->type, $restore->target);

            [$message, $details] = $restore->type === 'files'
                ? $this->restoreFiles($restore->target, $path)
                : $this->restoreDatabase($restore->target, $path);

            $output = trim("Safety backup: {$safety}\n".$details);

            $restore->update([
                'status' => BackupRestore::STATUS_SUCCESS,
                'message' => $message,
                'output' => Str::limit($output, self::OUTPUT_LIMIT),
                'completed_at' => now(),
            ]);

            $this->activity->log(
                'backup.restore',
                "Restored {$restore->type} backup of {$restore->target}",
                ['backup_id' => $restore->local_backup_id, 'type' => $restore->type, 'target' => $restore->target, 'safety_backup' => $safety],
                subject: $restore,
                actor: $restore->requested_by,
            );

            $this->alerts->resolve(
                key: 'backup:restore:'.$restore->target,
                title: 'Backup restore succeeded: '.$restore->target,
                body: $message.' Safety backup: '.$safety,
            );
        } catch (Throwable $exception) {
            $output = trim(($safety !== null ? "Safety backup: {$safety}\n" : '').$exception->getMessage());

            $restore->update([
                'status' => BackupRestore::STATUS_FAILED,
                'message' => Str::limit($exception->getMessage(), 500),
                'output' => Str::limit($output, self::OUTPUT_LIMIT),
                'completed_at' => now(),
            ]);

            $this->activity->log(
                'backup.restore',
                "Restore failed for {$restore->target}: ".Str::limit($exception->getMessage(), 200),
                ['backup_id' => $restore->local_backup_id, 'type' => $restore->type, 'target' => $restore->target, 'status' => 'failed'],
                subject: $restore,
                actor: $restore->requested_by,
            );

            $this->alerts->raise(
                key: 'backup:restore:'.$restore->target,
                type: 'backup',
                severity: 'critical',
                title: 'Backup restore failed: '.$restore->target,
                body: $exception->getMessage().($safety !== null ? ' Safety backup: '.$safety : ''),
            );
        }
    }

    private function fail(BackupRestore $restore, string $message): void
    {
        $restore->update([
            'status' => BackupRestore::STATUS_FAILED,
            'message' => $message,
            'completed_at' => now(),
        ]);

        $this->activity->log(
            'backup.restore',
            "Restore failed for {$restore->target}: {$message}",
            ['backup_id' => $restore->local_backup_id, 'status' => 'failed'],
            subject: $restore,
            actor: $restore->requested_by,
        );
    }

    /**
     * Snapshot the current database/directory before overwriting it.
     */
    /**
     * Restore a dump into the panel's own default database. Used by the
     * self-update rollback when a migration fails partway through.
     */
    public function restorePanelDatabase(string $dumpPath): void
    {
        if (! is_file($dumpPath)) {
            throw new RuntimeException('The database backup file does not exist.');
        }

        $connection = (string) config('database.default');
        $target = (string) config("database.connections.{$connection}.database");

        $this->restoreDatabase($target, $dumpPath);
    }

    private function safetyBackup(string $type, string $target): string
    {
        $directory = $this->backups->directory();
        $stamp = now()->format('Ymd-His').'-'.bin2hex(random_bytes(3));

        if ($type === 'database') {
            $dump = $this->dumper->create($target);
            $safeTarget = preg_replace('/[^A-Za-z0-9_.-]/', '_', $target) ?: 'database';
            $extension = str_ends_with($dump['filename'], '.sqlite') ? 'sqlite' : 'sql.gz';
            $destination = "{$directory}/pre-restore-{$safeTarget}-{$stamp}.{$extension}";

            if (! @rename($dump['path'], $destination)) {
                @copy($dump['path'], $destination);
                @unlink($dump['path']);
            }

            if (! is_file($destination)) {
                throw new RuntimeException('Could not write the pre-restore safety backup.');
            }

            @chmod($destination, 0600);

            return $destination;
        }

        $targetPath = $this->backups->validateDirectory($target);
        $safeTarget = preg_replace('/[^A-Za-z0-9_.-]/', '_', basename($targetPath)) ?: 'files';
        $destination = "{$directory}/pre-restore-{$safeTarget}-{$stamp}.tar.gz";

        $process = new Process(['tar', '-czf', $destination, '-C', dirname($targetPath), basename($targetPath)]);
        $process->setTimeout(3600);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($destination)) {
            @unlink($destination);

            throw new RuntimeException('Could not create the pre-restore archive: '.trim($process->getErrorOutput()));
        }

        @chmod($destination, 0600);

        return $destination;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function restoreFiles(string $target, string $archivePath): array
    {
        if (! str_ends_with($archivePath, '.tar.gz') && ! str_ends_with($archivePath, '.tgz')) {
            throw new RuntimeException('Only .tar.gz file backups can be restored.');
        }

        $targetPath = $this->backups->validateDirectory($target);
        $parent = dirname($targetPath);

        $process = new Process(['tar', '-xzf', $archivePath, '-C', $parent]);
        $process->setTimeout(3600);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('tar failed: '.trim($process->getErrorOutput() ?: 'unknown error'));
        }

        return [
            "Restored files into {$targetPath}.",
            trim($process->getOutput()."\n".$process->getErrorOutput()),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function restoreDatabase(string $target, string $dumpPath): array
    {
        if (str_ends_with($dumpPath, '.sqlite')) {
            return $this->restoreSqlite($dumpPath);
        }

        if (str_ends_with($dumpPath, '.sql.gz')) {
            return $this->restoreMysql($target, $dumpPath);
        }

        throw new RuntimeException('Unsupported database backup format.');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function restoreSqlite(string $dumpPath): array
    {
        $connection = (string) config('database.default');
        $config = (array) config("database.connections.{$connection}");

        if (($config['driver'] ?? null) !== 'sqlite') {
            throw new RuntimeException('SQLite dumps can only be restored into an SQLite panel connection.');
        }

        $database = (string) ($config['database'] ?? '');

        if ($database === '' || $database === ':memory:') {
            throw new RuntimeException('The SQLite database path is not file-backed.');
        }

        $directory = dirname($database);

        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new RuntimeException('The SQLite database directory is not writable by the scheduler.');
        }

        $temporary = $database.'.restore-'.bin2hex(random_bytes(3));

        if (! @copy($dumpPath, $temporary)) {
            throw new RuntimeException('Could not copy the SQLite dump into place.');
        }

        if (! @rename($temporary, $database)) {
            @unlink($temporary);

            throw new RuntimeException('Could not replace the SQLite database with the restored copy.');
        }

        DB::purge();

        return [
            'Restored the SQLite database from the backup.',
            "Replaced {$database}",
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function restoreMysql(string $database, string $dumpPath): array
    {
        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $database) !== 1) {
            throw new RuntimeException('Invalid database name.');
        }

        $config = (array) config('database.connections.'.config('database.default'));

        if (($config['driver'] ?? null) !== 'mysql' && ($config['driver'] ?? null) !== 'mariadb') {
            throw new RuntimeException('MySQL dumps require a MySQL/MariaDB panel connection.');
        }

        $temporary = storage_path('app/private/restore-'.bin2hex(random_bytes(4)).'.sql');
        @mkdir(dirname($temporary), 0700, true);

        try {
            $this->gunzipTo($dumpPath, $temporary);

            $command = [
                'mysql',
                '--default-character-set=utf8mb4',
            ];

            if (filled($config['host'] ?? null)) {
                $command[] = '--host='.$config['host'];
            }

            if (filled($config['port'] ?? null)) {
                $command[] = '--port='.$config['port'];
            }

            if (filled($config['unix_socket'] ?? null)) {
                $command[] = '--socket='.$config['unix_socket'];
            }

            $username = config('services.mysql_backup.username');

            if (filled($username)) {
                $command[] = '--user='.$username;
            }

            $command[] = $database;

            $password = config('services.mysql_backup.password');

            if (! is_string($password) || $password === '') {
                $password = (string) ($config['password'] ?? '');
            }

            $process = new Process($command, base_path(), ['MYSQL_PWD' => $password]);
            $process->setTimeout(1800);
            $process->setInput(fopen($temporary, 'r'));
            $process->run();
        } finally {
            @unlink($temporary);
        }

        $output = trim($process->getOutput()."\n".$process->getErrorOutput());

        if (! $process->isSuccessful()) {
            throw new RuntimeException('mysql restore failed: '.($output !== '' ? Str::limit($output, 2000) : 'unknown error'));
        }

        return [
            "Restored database {$database} from the backup.",
            $output !== '' ? $output : "Loaded dump into {$database}.",
        ];
    }

    private function gunzipTo(string $source, string $destination): void
    {
        $input = gzopen($source, 'rb');

        if ($input === false) {
            throw new RuntimeException('Could not open the compressed dump.');
        }

        $output = fopen($destination, 'wb');

        if ($output === false) {
            gzclose($input);

            throw new RuntimeException('Could not write the temporary restore file.');
        }

        try {
            while (! gzeof($input)) {
                $chunk = gzread($input, 1024 * 1024);

                if ($chunk === false) {
                    throw new RuntimeException('Could not read the compressed dump.');
                }

                fwrite($output, $chunk);
            }
        } finally {
            gzclose($input);
            fclose($output);
        }
    }
}
