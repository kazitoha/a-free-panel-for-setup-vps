<?php

namespace App\Services\Databases;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * MySQL database and user management for the Databases page.
 *
 * Uses the dedicated `mysql_admin` connection (DB_ADMIN_USERNAME /
 * DB_ADMIN_PASSWORD, created by the installer as panel_dba). All identifiers
 * are validated against strict patterns and system databases/users are
 * protected from deletion or password changes.
 */
class DatabaseManager
{
    private const HOSTS = ['localhost', '127.0.0.1'];

    /**
     * @var list<string>
     */
    public const PRIVILEGES = [
        'ALL PRIVILEGES',
        'SELECT',
        'INSERT',
        'UPDATE',
        'DELETE',
        'CREATE',
        'DROP',
        'ALTER',
        'INDEX',
        'REFERENCES',
        'CREATE TEMPORARY TABLES',
        'LOCK TABLES',
        'EXECUTE',
        'CREATE VIEW',
        'SHOW VIEW',
        'TRIGGER',
        'EVENT',
    ];

    /**
     * @var array<string, string>
     */
    public const COLLATIONS = [
        'utf8mb4' => 'utf8mb4_unicode_ci',
        'utf8' => 'utf8_unicode_ci',
        'latin1' => 'latin1_swedish_ci',
    ];

    public function available(): bool
    {
        $config = config('database.connections.mysql_admin');

        return is_array($config)
            && ($config['driver'] ?? null) === 'mysql'
            && filled($config['username'] ?? null);
    }

    /**
     * @return list<array{name: string, charset: string, collation: string, tables: int, bytes: int, protected: bool}>
     */
    public function databases(): array
    {
        if (! $this->available()) {
            return [];
        }

        $rows = $this->connection()->select(
            'SELECT s.SCHEMA_NAME AS name, s.DEFAULT_CHARACTER_SET_NAME AS charset,
                    s.DEFAULT_COLLATION_NAME AS collation,
                    COALESCE(t.tables, 0) AS tables, COALESCE(t.bytes, 0) AS bytes
             FROM information_schema.SCHEMATA s
             LEFT JOIN (
                 SELECT TABLE_SCHEMA, COUNT(*) AS tables,
                        COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS bytes
                 FROM information_schema.TABLES
                 GROUP BY TABLE_SCHEMA
             ) t ON t.TABLE_SCHEMA = s.SCHEMA_NAME
             ORDER BY s.SCHEMA_NAME'
        );

        return collect($rows)
            ->map(fn (object $row): array => [
                'name' => (string) $row->name,
                'charset' => (string) $row->charset,
                'collation' => (string) $row->collation,
                'tables' => (int) $row->tables,
                'bytes' => (int) $row->bytes,
                'protected' => $this->isProtectedDatabase((string) $row->name),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{name: string, hosts: list<string>, protected: bool, grants: list<string>}>
     */
    public function users(): array
    {
        if (! $this->available()) {
            return [];
        }

        $rows = $this->connection()->select(
            "SELECT user, host FROM mysql.user
             WHERE user NOT LIKE 'mysql.%' AND user <> 'debian-sys-maint'
             ORDER BY user, host"
        );

        $grouped = [];

        foreach ($rows as $row) {
            $name = (string) $row->user;
            $grouped[$name][] = (string) $row->host;
        }

        $users = [];

        foreach ($grouped as $name => $hosts) {
            $users[] = [
                'name' => $name,
                'hosts' => $hosts,
                'protected' => $this->isProtectedUser($name),
                'grants' => [],
            ];
        }

        return $users;
    }

    public function createDatabase(string $name, string $charset = 'utf8mb4'): void
    {
        $name = $this->validateIdentifier($name, 64, 'database');
        $collation = self::COLLATIONS[$charset] ?? throw new RuntimeException('Unsupported character set: '.$charset);
        $charset = array_search($collation, self::COLLATIONS, true) ?: $charset;

        if ($this->isProtectedDatabase($name)) {
            throw new RuntimeException("The database name `{$name}` is reserved.");
        }

        if ($this->databaseExists($name)) {
            throw new RuntimeException("The database `{$name}` already exists.");
        }

        try {
            $this->connection()->statement(
                "CREATE DATABASE `{$name}` CHARACTER SET {$charset} COLLATE {$collation}"
            );
        } catch (Throwable $exception) {
            $this->fail($exception, 'Could not create the database');
        }
    }

    public function dropDatabase(string $name): void
    {
        $name = $this->validateIdentifier($name, 64, 'database');

        if ($this->isProtectedDatabase($name)) {
            throw new RuntimeException("The database `{$name}` is protected and cannot be dropped from the panel.");
        }

        if (! $this->databaseExists($name)) {
            throw new RuntimeException("The database `{$name}` does not exist.");
        }

        try {
            $this->connection()->statement("DROP DATABASE `{$name}`");
        } catch (Throwable $exception) {
            $this->fail($exception, 'Could not drop the database');
        }
    }

    public function createUser(string $username, string $password): void
    {
        $username = $this->validateUsername($username);
        $this->validatePassword($password);

        if ($this->isProtectedUser($username)) {
            throw new RuntimeException("The user `{$username}` is reserved.");
        }

        if ($this->userHosts($username) !== []) {
            throw new RuntimeException("The user `{$username}` already exists.");
        }

        try {
            foreach (self::HOSTS as $host) {
                $quotedPassword = $this->connection()->getPdo()->quote($password);
                $this->connection()->statement("CREATE USER '{$username}'@'{$host}' IDENTIFIED BY {$quotedPassword}");
            }
        } catch (Throwable $exception) {
            $this->fail($exception, 'Could not create the MySQL user', [$password]);
        }
    }

    public function dropUser(string $username): void
    {
        $username = $this->validateUsername($username);

        if ($this->isProtectedUser($username)) {
            throw new RuntimeException("The user `{$username}` is protected and cannot be dropped from the panel.");
        }

        $hosts = $this->userHosts($username);

        if ($hosts === []) {
            throw new RuntimeException("The user `{$username}` does not exist.");
        }

        try {
            foreach ($hosts as $host) {
                $this->connection()->statement("DROP USER '{$username}'@'".$this->escapeHost($host)."'");
            }
        } catch (Throwable $exception) {
            $this->fail($exception, 'Could not drop the MySQL user');
        }
    }

    public function setPassword(string $username, string $password): void
    {
        $username = $this->validateUsername($username);
        $this->validatePassword($password);

        if ($this->isProtectedUser($username)) {
            throw new RuntimeException("The user `{$username}` is protected and its password cannot be changed from the panel.");
        }

        $hosts = $this->userHosts($username);

        if ($hosts === []) {
            throw new RuntimeException("The user `{$username}` does not exist.");
        }

        try {
            $quotedPassword = $this->connection()->getPdo()->quote($password);

            foreach ($hosts as $host) {
                $this->connection()->statement(
                    "ALTER USER '{$username}'@'".$this->escapeHost($host)."' IDENTIFIED BY {$quotedPassword}"
                );
            }
        } catch (Throwable $exception) {
            $this->fail($exception, 'Could not change the MySQL password', [$password]);
        }
    }

    public function grantPrivileges(string $username, string $database, array $privileges = ['ALL PRIVILEGES']): void
    {
        $username = $this->validateUsername($username);
        $database = $this->validateIdentifier($database, 64, 'database');

        if ($this->isProtectedUser($username)) {
            throw new RuntimeException("Privileges of the protected user `{$username}` cannot be changed from the panel.");
        }

        if ($this->isProtectedDatabase($database)) {
            throw new RuntimeException("Granting privileges on the protected database `{$database}` is not allowed.");
        }

        if (! $this->databaseExists($database)) {
            throw new RuntimeException("The database `{$database}` does not exist.");
        }

        $hosts = $this->userHosts($username);

        if ($hosts === []) {
            throw new RuntimeException("The user `{$username}` does not exist.");
        }

        $privileges = array_values(array_unique(array_map(
            fn (mixed $privilege): string => strtoupper(trim((string) $privilege)),
            $privileges,
        )));

        if ($privileges === [] || array_diff($privileges, self::PRIVILEGES) !== []) {
            throw new RuntimeException('Unsupported privilege requested.');
        }

        $grant = implode(', ', $privileges);

        try {
            foreach ($hosts as $host) {
                $this->connection()->statement(
                    "GRANT {$grant} ON `{$database}`.* TO '{$username}'@'".$this->escapeHost($host)."'"
                );
            }
            $this->connection()->statement('FLUSH PRIVILEGES');
        } catch (Throwable $exception) {
            $this->fail($exception, 'Could not grant privileges');
        }
    }

    public function revokeAll(string $username): void
    {
        $username = $this->validateUsername($username);

        if ($this->isProtectedUser($username)) {
            throw new RuntimeException("Privileges of the protected user `{$username}` cannot be changed from the panel.");
        }

        $hosts = $this->userHosts($username);

        if ($hosts === []) {
            throw new RuntimeException("The user `{$username}` does not exist.");
        }

        try {
            foreach ($hosts as $host) {
                try {
                    $this->connection()->statement(
                        "REVOKE ALL PRIVILEGES, GRANT OPTION FROM '{$username}'@'".$this->escapeHost($host)."'"
                    );
                } catch (Throwable $exception) {
                    $message = strtolower($exception->getMessage());

                    if (! str_contains($message, 'no such grant')) {
                        throw $exception;
                    }
                }
            }
            $this->connection()->statement('FLUSH PRIVILEGES');
        } catch (Throwable $exception) {
            $this->fail($exception, 'Could not revoke privileges');
        }
    }

    /**
     * @return list<string>
     */
    public function grants(string $username): array
    {
        $username = $this->validateUsername($username);

        if (! $this->available()) {
            return [];
        }

        $lines = [];

        foreach ($this->userHosts($username) as $host) {
            try {
                $rows = $this->connection()->select(
                    "SHOW GRANTS FOR '{$username}'@'".$this->escapeHost($host)."'"
                );

                foreach ($rows as $row) {
                    $values = array_values((array) $row);
                    $lines[] = (string) ($values[0] ?? '');
                }
            } catch (Throwable) {
                continue;
            }
        }

        return array_values(array_unique(array_filter($lines)));
    }

    public function databaseExists(string $name): bool
    {
        return $this->connection()
            ->table('information_schema.SCHEMATA')
            ->where('SCHEMA_NAME', $name)
            ->exists();
    }

    /**
     * @return list<string>
     */
    public function userHosts(string $username): array
    {
        return $this->connection()
            ->table('mysql.user')
            ->where('user', $username)
            ->pluck('host')
            ->map(fn (mixed $host): string => (string) $host)
            ->all();
    }

    public function isProtectedDatabase(string $name): bool
    {
        $protected = [
            'mysql',
            'information_schema',
            'performance_schema',
            'sys',
            'pdns',
        ];

        $panelDatabase = (string) config('database.connections.mysql.database');

        if ($panelDatabase !== '') {
            $protected[] = $panelDatabase;
        }

        return in_array(strtolower($name), array_map('strtolower', $protected), true);
    }

    public function isProtectedUser(string $name): bool
    {
        $protected = [
            'root',
            'debian-sys-maint',
            'panel_dba',
            'panel_ro',
            'panel_web',
            'pdns_user',
        ];

        $panelUser = (string) config('database.connections.mysql.username');

        if ($panelUser !== '') {
            $protected[] = $panelUser;
        }

        return in_array(strtolower($name), array_map('strtolower', $protected), true);
    }

    public function validateIdentifier(string $value, int $maxLength, string $label): string
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > $maxLength || preg_match('/^[A-Za-z0-9_]+$/', $value) !== 1) {
            throw new RuntimeException(
                "Invalid {$label} name. Use 1-{$maxLength} letters, numbers or underscores (no spaces or dashes)."
            );
        }

        return $value;
    }

    public function validateUsername(string $username): string
    {
        $username = trim($username);

        if ($username === '' || strlen($username) > 32 || preg_match('/^[A-Za-z0-9_]+$/', $username) !== 1) {
            throw new RuntimeException('Invalid MySQL username. Use 1-32 letters, numbers or underscores.');
        }

        return $username;
    }

    private function validatePassword(string $password): void
    {
        if (strlen($password) < 8) {
            throw new RuntimeException('The MySQL password must be at least 8 characters long.');
        }

        if (strlen($password) > 256) {
            throw new RuntimeException('The MySQL password is too long.');
        }
    }

    private function escapeHost(string $host): string
    {
        return str_replace("'", '', $host);
    }

    private function connection(): ConnectionInterface
    {
        if (! $this->available()) {
            throw new RuntimeException('MySQL admin access is not configured. Set DB_ADMIN_USERNAME and DB_ADMIN_PASSWORD in .env.');
        }

        return DB::connection('mysql_admin');
    }

    /**
     * @param  list<string>  $secrets
     */
    private function fail(Throwable $exception, string $context, array $secrets = []): never
    {
        $error = $exception instanceof QueryException
            ? (string) ($exception->errorInfo[2] ?? $exception->getMessage())
            : $exception->getMessage();

        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $error = str_replace($secret, '***', $error);
            }
        }

        throw new RuntimeException($context.': '.$error, 0, $exception);
    }
}
