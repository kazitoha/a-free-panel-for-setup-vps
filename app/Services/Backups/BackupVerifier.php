<?php

namespace App\Services\Backups;

use App\Models\GoogleDriveBackup;
use App\Services\Databases\DatabaseInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class BackupVerifier
{
    public function __construct(
        private GoogleDrive $drive,
        private DatabaseInspector $inspector,
    ) {}

    /**
     * Download the backup file and prove that it can be read/restored, then
     * record the result on the backup row.
     *
     * @return array{ok: bool, tables: int|null, message: string}
     */
    public function verify(GoogleDriveBackup $backup): array
    {
        $fileId = (string) $backup->drive_file_id;

        if ($fileId === '') {
            $result = ['ok' => false, 'tables' => null, 'message' => 'The backup has no Google Drive file id.'];

            $this->record($backup, $result);

            return $result;
        }

        $directory = $this->workingDirectory();
        $target = $directory.'/verify-'.$backup->getKey().'-'.bin2hex(random_bytes(4)).'_'.basename((string) ($backup->file_name ?: 'backup'));

        $maxBytes = max(1, (int) config('panel.backup_verify_max_mb', 2048)) * 1024 * 1024;
        $size = (int) ($backup->size_bytes ?? 0);

        if ($size > $maxBytes) {
            $result = [
                'ok' => false,
                'tables' => null,
                'message' => sprintf(
                    'The backup is %s, larger than the %d MB verification limit. Raise PANEL_BACKUP_VERIFY_MAX_MB to verify it on this server.',
                    Number::fileSize($size),
                    (int) config('panel.backup_verify_max_mb', 2048),
                ),
            ];

            $this->record($backup, $result);

            return $result;
        }

        $freeSpace = @disk_free_space($directory);

        if ($size > 0 && is_float($freeSpace) && $freeSpace < $size * 2) {
            $result = [
                'ok' => false,
                'tables' => null,
                'message' => 'Not enough free disk space to download and unpack this backup for verification.',
            ];

            $this->record($backup, $result);

            return $result;
        }

        try {
            $this->drive->downloadFile($fileId, $target);
            $result = $this->inspectDump($target, $backup);
        } catch (Throwable $exception) {
            $result = [
                'ok' => false,
                'tables' => null,
                'message' => 'Verification failed: '.$exception->getMessage(),
            ];
        } finally {
            @unlink($target);
            @unlink($target.'.sql');
        }

        $this->record($backup, $result);

        return $result;
    }

    /**
     * @param  array{ok: bool, tables: int|null, message: string}  $result
     */
    private function record(GoogleDriveBackup $backup, array $result): void
    {
        $backup->update([
            'verify_status' => $result['ok'] ? 'verified' : 'failed',
            'verify_message' => $result['message'],
            'verify_tables' => $result['tables'],
            'verified_at' => now(),
        ]);
    }

    /**
     * @return array{ok: bool, tables: int|null, message: string}
     */
    private function inspectDump(string $path, GoogleDriveBackup $backup): array
    {
        $name = strtolower((string) $backup->file_name);

        if (str_ends_with($name, '.sqlite') || str_ends_with($name, '.db')) {
            return $this->inspectSqlite($path);
        }

        if (str_ends_with($name, '.gz')) {
            return $this->inspectMysqlGzip($path, $backup);
        }

        return ['ok' => false, 'tables' => null, 'message' => 'Unknown backup format: '.basename($path)];
    }

    /**
     * @return array{ok: bool, tables: int|null, message: string}
     */
    private function inspectSqlite(string $path): array
    {
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();

        if ($integrity !== 'ok') {
            return ['ok' => false, 'tables' => null, 'message' => 'SQLite integrity check failed: '.$integrity];
        }

        $tables = (int) $pdo->query("select count(*) from sqlite_master where type='table' and name not like 'sqlite_%'")->fetchColumn();

        if ($tables === 0) {
            return ['ok' => false, 'tables' => 0, 'message' => 'The SQLite backup contains no tables.'];
        }

        return [
            'ok' => true,
            'tables' => $tables,
            'message' => "Opened the SQLite backup (integrity ok) with {$tables} tables.",
        ];
    }

    /**
     * @return array{ok: bool, tables: int|null, message: string}
     */
    private function inspectMysqlGzip(string $path, GoogleDriveBackup $backup): array
    {
        $sqlPath = $path.'.sql';
        $handle = gzopen($path, 'rb');

        if ($handle === false) {
            return ['ok' => false, 'tables' => null, 'message' => 'The backup is not a readable gzip archive.'];
        }

        $output = fopen($sqlPath, 'wb');

        if ($output === false) {
            gzclose($handle);

            throw new RuntimeException('Could not unpack the backup for verification.');
        }

        try {
            while (! gzeof($handle)) {
                $chunk = gzread($handle, 1 << 20);

                if ($chunk === false) {
                    return ['ok' => false, 'tables' => null, 'message' => 'The gzip archive is truncated or corrupt.'];
                }

                fwrite($output, $chunk);
            }
        } finally {
            gzclose($handle);
            fclose($output);
        }

        $createTables = $this->countCreateTableStatements($sqlPath);

        if ($createTables === 0) {
            return ['ok' => false, 'tables' => 0, 'message' => 'The dump is readable but contains no CREATE TABLE statements.'];
        }

        $expected = $this->expectedTables((string) $backup->database_name);
        $restore = $this->tryScratchRestore($sqlPath, (string) $backup->database_name);

        if ($restore['attempted']) {
            @unlink($sqlPath);

            if (! $restore['ok']) {
                return ['ok' => false, 'tables' => null, 'message' => 'Scratch restore failed: '.$restore['message']];
            }

            $tables = (int) $restore['tables'];
            $mismatch = $expected !== null && $expected !== $tables;

            return [
                'ok' => ! $mismatch,
                'tables' => $tables,
                'message' => $mismatch
                    ? "Restored into a scratch database, but found {$tables} tables while the source has {$expected}."
                    : "Restored into a scratch database with {$tables} tables.",
            ];
        }

        @unlink($sqlPath);

        $mismatch = $expected !== null && $expected !== $createTables;

        return [
            'ok' => ! $mismatch,
            'tables' => $createTables,
            'message' => ($mismatch
                ? "The dump defines {$createTables} tables while the source has {$expected}."
                : "The gzip dump is readable and defines {$createTables} tables.")
                .' Scratch restore was not possible: '.$restore['message'],
        ];
    }

    private function expectedTables(string $database): ?int
    {
        if ($database === '') {
            return null;
        }

        try {
            return count($this->inspector->tables($database));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Count CREATE TABLE statements line by line, without loading the whole
     * dump into memory.
     */
    private function countCreateTableStatements(string $sqlPath): int
    {
        $handle = fopen($sqlPath, 'rb');

        if ($handle === false) {
            return 0;
        }

        $count = 0;

        try {
            while (($line = fgets($handle)) !== false) {
                if (preg_match('/^CREATE\s+TABLE\s/i', $line) === 1) {
                    $count++;
                }
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }

    /**
     * Try to restore the dump into a throw-away MySQL database. When the panel
     * user cannot create databases, report it as not attempted so the caller
     * falls back to structural verification.
     *
     * @return array{attempted: bool, ok: bool, tables: int|null, message: string}
     */
    private function tryScratchRestore(string $sqlPath, string $database): array
    {
        $config = DB::connection()->getConfig();

        if (! in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            return ['attempted' => false, 'ok' => false, 'tables' => null, 'message' => 'the panel database is not MySQL.'];
        }

        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (string) ($config['port'] ?? '3306');
        $username = (string) config('services.mysql_backup.username');
        $password = (string) config('services.mysql_backup.password');
        $scratch = 'panel_verify_'.strtolower(bin2hex(random_bytes(4)));

        $dsn = sprintf('mysql:host=%s;port=%s', $host, $port);

        if (str_contains($host, '/')) {
            $dsn = 'mysql:unix_socket='.$host;
        }

        try {
            $pdo = new \PDO($dsn, $username, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE DATABASE `'.$scratch.'`');
        } catch (Throwable $exception) {
            return [
                'attempted' => false,
                'ok' => false,
                'tables' => null,
                'message' => 'the panel user cannot create a scratch database ('.$exception->getMessage().').',
            ];
        }

        try {
            $connection = str_contains($host, '/')
                ? ['--socket='.$host]
                : ['--host='.$host, '--port='.$port];

            $process = new Process(
                ['mysql', ...$connection, '--user='.$username, '--database='.$scratch],
                base_path(),
                ['MYSQL_PWD' => $password],
            );
            $process->setTimeout(1800);
            $process->setInput(fopen($sqlPath, 'rb'));
            $process->run();

            if (! $process->isSuccessful()) {
                return ['attempted' => true, 'ok' => false, 'tables' => null, 'message' => trim($process->getErrorOutput()) ?: 'the mysql client failed.'];
            }

            $tables = (int) $pdo->query(
                'select count(*) from information_schema.tables where table_schema = '.$pdo->quote($scratch)
            )->fetchColumn();

            return ['attempted' => true, 'ok' => true, 'tables' => $tables, 'message' => ''];
        } catch (Throwable $exception) {
            return [
                'attempted' => false,
                'ok' => false,
                'tables' => null,
                'message' => 'the mysql client could not run ('.$exception->getMessage().').',
            ];
        } finally {
            try {
                $pdo->exec('DROP DATABASE IF EXISTS `'.$scratch.'`');
            } catch (Throwable) {
                // Best effort cleanup; the scratch database is clearly named.
            }
        }
    }

    private function workingDirectory(): string
    {
        $directory = storage_path('app/private/backup-verify');

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the backup verification directory.');
        }

        return $directory;
    }
}
