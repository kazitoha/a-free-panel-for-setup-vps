<?php

namespace App\Services\Databases;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PostgresManager
{
    /**
     * @var list<string>
     */
    private const PROTECTED_DATABASES = ['postgres', 'template0', 'template1'];

    /**
     * @var list<string>
     */
    private const PROTECTED_USERS = ['postgres', 'panel_dba_pg'];

    public function available(): bool
    {
        $config = config('database.connections.pgsql_admin');

        return is_array($config)
            && ($config['driver'] ?? null) === 'pgsql'
            && filled($config['username'] ?? null)
            && extension_loaded('pdo_pgsql');
    }

    public function connected(): bool
    {
        if (! $this->available()) {
            return false;
        }

        try {
            $this->connection()->select('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<array{name: string, owner: string, bytes: int, protected: bool}>
     */
    public function databases(): array
    {
        if (! $this->connected()) {
            return [];
        }

        $rows = $this->connection()->select(
            'SELECT d.datname AS name, pg_catalog.pg_get_userbyid(d.datdba) AS owner,
                    pg_database_size(d.datname) AS bytes
             FROM pg_database d
             WHERE d.datistemplate = false
             ORDER BY d.datname'
        );

        return array_map(fn (object $row): array => [
            'name' => (string) $row->name,
            'owner' => (string) $row->owner,
            'bytes' => (int) $row->bytes,
            'protected' => $this->isProtectedDatabase((string) $row->name),
        ], $rows);
    }

    /**
     * @return list<array{name: string, can_login: bool, protected: bool}>
     */
    public function users(): array
    {
        if (! $this->connected()) {
            return [];
        }

        $rows = $this->connection()->select(
            'SELECT rolname AS name, rolcanlogin AS can_login
             FROM pg_roles
             WHERE rolcanlogin = true
             ORDER BY rolname'
        );

        return array_map(fn (object $row): array => [
            'name' => (string) $row->name,
            'can_login' => (bool) $row->can_login,
            'protected' => $this->isProtectedUser((string) $row->name),
        ], $rows);
    }

    public function isProtectedDatabase(string $name): bool
    {
        return in_array($name, self::PROTECTED_DATABASES, true);
    }

    public function isProtectedUser(string $name): bool
    {
        return in_array($name, self::PROTECTED_USERS, true);
    }

    public function createDatabase(string $name, ?string $owner = null): void
    {
        $name = $this->validateIdentifier($name, 63, 'database');

        if ($this->isProtectedDatabase($name) || $this->databaseExists($name)) {
            throw new RuntimeException("The database `{$name}` is reserved or already exists.");
        }

        $sql = 'CREATE DATABASE "'.str_replace('"', '""', $name).'"';

        if (filled($owner)) {
            $owner = $this->validateIdentifier($owner, 63, 'role');
            $sql .= ' OWNER "'.str_replace('"', '""', $owner).'"';
        }

        try {
            $this->connection()->statement($sql);
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not create the PostgreSQL database: '.$exception->getMessage(), previous: $exception);
        }
    }

    public function dropDatabase(string $name): void
    {
        $name = $this->validateIdentifier($name, 63, 'database');

        if ($this->isProtectedDatabase($name)) {
            throw new RuntimeException("The database `{$name}` is protected.");
        }

        if (! $this->databaseExists($name)) {
            throw new RuntimeException("The database `{$name}` does not exist.");
        }

        $quoted = str_replace("'", "''", $name);

        try {
            $this->connection()->statement(
                "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$quoted}' AND pid <> pg_backend_pid()"
            );
            $this->connection()->statement('DROP DATABASE "'.str_replace('"', '""', $name).'"');
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not drop the PostgreSQL database: '.$exception->getMessage(), previous: $exception);
        }
    }

    public function createUser(string $username, string $password): void
    {
        $username = $this->validateIdentifier($username, 63, 'role');
        $this->validatePassword($password);

        if ($this->isProtectedUser($username) || $this->userExists($username)) {
            throw new RuntimeException("The role `{$username}` is reserved or already exists.");
        }

        $quotedPassword = $this->connection()->getPdo()->quote($password);

        try {
            $this->connection()->statement(
                'CREATE ROLE "'.str_replace('"', '""', $username).'" LOGIN PASSWORD '.$quotedPassword
            );
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not create the PostgreSQL role: '.$exception->getMessage(), previous: $exception);
        }
    }

    public function dropUser(string $username): void
    {
        $username = $this->validateIdentifier($username, 63, 'role');

        if ($this->isProtectedUser($username)) {
            throw new RuntimeException("The role `{$username}` is protected.");
        }

        if (! $this->userExists($username)) {
            throw new RuntimeException("The role `{$username}` does not exist.");
        }

        try {
            $this->connection()->statement('DROP ROLE "'.str_replace('"', '""', $username).'"');
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not drop the PostgreSQL role: '.$exception->getMessage(), previous: $exception);
        }
    }

    public function setPassword(string $username, string $password): void
    {
        $username = $this->validateIdentifier($username, 63, 'role');
        $this->validatePassword($password);

        if ($this->isProtectedUser($username)) {
            throw new RuntimeException("The role `{$username}` is protected.");
        }

        if (! $this->userExists($username)) {
            throw new RuntimeException("The role `{$username}` does not exist.");
        }

        $quotedPassword = $this->connection()->getPdo()->quote($password);

        try {
            $this->connection()->statement(
                'ALTER ROLE "'.str_replace('"', '""', $username).'" PASSWORD '.$quotedPassword
            );
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not change the PostgreSQL password: '.$exception->getMessage(), previous: $exception);
        }
    }

    public function grantPrivileges(string $username, string $database): void
    {
        $username = $this->validateIdentifier($username, 63, 'role');
        $database = $this->validateIdentifier($database, 63, 'database');

        if (! $this->userExists($username) || ! $this->databaseExists($database)) {
            throw new RuntimeException('The role or database does not exist.');
        }

        $role = '"'.str_replace('"', '""', $username).'"';
        $db = '"'.str_replace('"', '""', $database).'"';

        try {
            $this->connection()->statement("GRANT ALL PRIVILEGES ON DATABASE {$db} TO {$role}");
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not grant PostgreSQL privileges: '.$exception->getMessage(), previous: $exception);
        }
    }

    public function validateIdentifier(string $name, int $maxLength, string $label): string
    {
        $name = trim($name);

        if ($name === '' || strlen($name) > $maxLength || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
            throw new RuntimeException("Invalid PostgreSQL {$label} name.");
        }

        return $name;
    }

    public function validatePassword(string $password): void
    {
        if (strlen($password) < 8) {
            throw new RuntimeException('PostgreSQL passwords must be at least 8 characters.');
        }
    }

    private function databaseExists(string $name): bool
    {
        return $this->connection()->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$name]) !== null;
    }

    private function userExists(string $name): bool
    {
        return $this->connection()->selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$name]) !== null;
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection('pgsql_admin');
    }
}
