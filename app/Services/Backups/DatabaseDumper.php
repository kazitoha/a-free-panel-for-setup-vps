<?php

namespace App\Services\Backups;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class DatabaseDumper
{
    /**
     * @return array{path:string, filename:string, mime_type:string, size_bytes:int, database:string}
     */
    public function create(?string $database = null): array
    {
        $connection = DB::connection();
        $config = $connection->getConfig();

        return match ($config['driver'] ?? null) {
            'mysql', 'mariadb' => $this->dumpMysql($config, $database),
            'sqlite' => $this->dumpSqlite($connection->getPdo(), $connection->getDatabaseName()),
            default => throw new RuntimeException('Database backups currently support MySQL, MariaDB, or file-backed SQLite.'),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{path:string, filename:string, mime_type:string, size_bytes:int, database:string}
     */
    private function dumpMysql(array $config, ?string $database): array
    {
        $database = $database ?? (string) ($config['database'] ?? '');

        if ($database === '') {
            throw new RuntimeException('The MySQL database name is not configured.');
        }

        if (preg_match('/^[A-Za-z0-9_$-]+$/', $database) !== 1) {
            throw new RuntimeException('The database name contains unsupported characters.');
        }

        $filename = $database.'-backup-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sql.gz';
        $path = $this->temporaryPath($filename);
        $stream = gzopen($path, 'wb9');

        if ($stream === false) {
            throw new RuntimeException('Could not create the temporary database backup.');
        }

        $command = [
            'mysqldump',
            '--single-transaction',
            '--quick',
            '--skip-lock-tables',
            '--no-tablespaces',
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

        $process = new Process(
            $command,
            base_path(),
            ['MYSQL_PWD' => $password],
        );
        $process->setTimeout(1800);
        $errors = '';

        try {
            $process->run(function (string $type, string $buffer) use ($stream, &$errors): void {
                if ($type === Process::ERR) {
                    $errors = substr($errors.$buffer, -4000);

                    return;
                }

                if (gzwrite($stream, $buffer) === false) {
                    throw new RuntimeException('Could not write the temporary database backup.');
                }
            });
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        } finally {
            gzclose($stream);
        }

        if (! $process->isSuccessful()) {
            @unlink($path);

            throw new RuntimeException('mysqldump failed: '.($errors !== '' ? trim($errors) : 'unknown error'));
        }

        return [
            'path' => $path,
            'filename' => $filename,
            'mime_type' => 'application/gzip',
            'size_bytes' => (int) filesize($path),
            'database' => $database,
        ];
    }

    /**
     * @return array{path:string, filename:string, mime_type:string, size_bytes:int, database:string}
     */
    private function dumpSqlite(\PDO $pdo, string $database): array
    {
        if ($database === ':memory:' || ! is_file($database)) {
            throw new RuntimeException('A file-backed SQLite database is required for backups.');
        }

        $filename = 'database-backup-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite';
        $path = $this->temporaryPath($filename);
        @unlink($path);

        try {
            $pdo->exec('VACUUM INTO '.$pdo->quote($path));
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        return [
            'path' => $path,
            'filename' => $filename,
            'mime_type' => 'application/vnd.sqlite3',
            'size_bytes' => (int) filesize($path),
            'database' => basename($database),
        ];
    }

    private function temporaryPath(string $filename): string
    {
        $directory = storage_path('app/private/google-drive-backups');

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create a private temporary backup directory.');
        }

        $path = $directory.'/'.$filename;

        if (file_exists($path)) {
            throw new RuntimeException('A temporary backup file already exists.');
        }

        return $path;
    }
}
