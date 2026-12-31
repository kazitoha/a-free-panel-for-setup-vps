<?php

namespace App\Services\Databases;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only inspection of the MySQL server the panel runs on.
 *
 * Uses the `mysql_readonly` connection when DB_READONLY_* credentials are
 * configured (SELECT, SHOW VIEW, PROCESS privileges), otherwise the default
 * connection. Never writes: only information_schema reads and SHOW statements.
 */
class DatabaseInspector
{
    /**
     * Browsers, health data and pagination limits are MySQL-only.
     */
    public function supported(): bool
    {
        return $this->connectionName() !== null;
    }

    /**
     * @return list<array{name: string, charset: string, tables: int, bytes: int}>
     */
    public function databases(): array
    {
        if (! $this->supported()) {
            return [];
        }

        $schemas = $this->connection()
            ->select('SELECT SCHEMA_NAME AS name, DEFAULT_CHARACTER_SET_NAME AS charset FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME');

        $sizes = collect($this->connection()->select(
            'SELECT TABLE_SCHEMA AS name, COUNT(*) AS tables, COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS bytes
             FROM information_schema.TABLES
             GROUP BY TABLE_SCHEMA'
        ))->keyBy('name');

        return collect($schemas)
            ->reject(fn (object $schema): bool => in_array($schema->name, $this->systemDatabases(), true))
            ->map(fn (object $schema): array => [
                'name' => $schema->name,
                'charset' => $schema->charset,
                'tables' => (int) ($sizes[$schema->name]->tables ?? 0),
                'bytes' => (int) ($sizes[$schema->name]->bytes ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{name: string, rows: int, engine: ?string, bytes: int, updated_at: ?string}>
     */
    public function tables(string $database): array
    {
        if (! $this->supported() || ! $this->databaseExists($database)) {
            return [];
        }

        return collect($this->connection()->select(
            'SELECT TABLE_NAME AS name, COALESCE(TABLE_ROWS, 0) AS `rows`, ENGINE AS engine,
                    COALESCE(DATA_LENGTH + INDEX_LENGTH, 0) AS bytes, UPDATE_TIME AS updated_at
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME',
            [$database]
        ))->map(fn (object $table): array => [
            'name' => $table->name,
            'rows' => (int) $table->rows,
            'engine' => $table->engine,
            'bytes' => (int) $table->bytes,
            'updated_at' => $table->updated_at,
        ])->all();
    }

    /**
     * @return list<array{name: string, type: string, nullable: string, key: string, default: ?string}>
     */
    public function columns(string $database, string $table): array
    {
        if (! $this->supported() || ! $this->tableExists($database, $table)) {
            return [];
        }

        return collect($this->connection()->select(
            'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS `nullable`,
                    COLUMN_KEY AS `key`, COLUMN_DEFAULT AS `default`
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION',
            [$database, $table]
        ))->map(fn (object $column): array => [
            'name' => $column->name,
            'type' => $column->type,
            'nullable' => $column->nullable,
            'key' => $column->key,
            'default' => $column->default,
        ])->all();
    }

    /**
     * Run EXPLAIN on a read-only SELECT statement (e.g. from the slow log).
     *
     * @return list<array<string, mixed>>
     */
    public function explain(string $sql): array
    {
        if (! $this->supported()) {
            throw new \RuntimeException('Read-only database access is not configured.');
        }

        $sql = trim($sql);
        $sql = rtrim($sql, "; \t\n\r\0\x0B");

        if (preg_match('/^(select|with)\b/i', $sql) !== 1) {
            throw new \RuntimeException('Only SELECT statements can be explained.');
        }

        if (str_contains($sql, ';') || strlen($sql) > 10000) {
            throw new \RuntimeException('The statement is too long or contains multiple statements.');
        }

        $rows = $this->connection()->select('EXPLAIN '.$sql);

        return array_map(fn (object $row): array => (array) $row, $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(string $database, string $table, int $limit = 50): array
    {
        if (! $this->supported() || ! $this->tableExists($database, $table)) {
            return [];
        }

        $sql = sprintf(
            'SELECT * FROM %s.%s LIMIT %d',
            $this->quoteIdentifier($database),
            $this->quoteIdentifier($table),
            max(1, min($limit, 200)),
        );

        return array_map(
            fn (object $row): array => (array) $row,
            $this->connection()->select($sql),
        );
    }

    /**
     * @return array<string, string>
     */
    public function status(): array
    {
        if (! $this->supported()) {
            return [];
        }

        $version = (string) ($this->connection()->selectOne('SELECT VERSION() AS version')->version ?? '');

        $wanted = [
            'Uptime', 'Threads_connected', 'Threads_running', 'Questions',
            'Slow_queries', 'Aborted_connects', 'Aborted_clients',
            'Innodb_buffer_pool_read_requests', 'Innodb_buffer_pool_reads',
        ];

        $status = collect($this->connection()->select('SHOW GLOBAL STATUS'))
            ->pluck('Value', 'Variable_name');

        return [
            'Version' => $version,
            'Uptime' => $this->duration((int) ($status['Uptime'] ?? 0)),
            ...collect($wanted)
                ->skip(1)
                ->mapWithKeys(fn (string $name): array => [$name => (string) ($status[$name] ?? '-')])
                ->all(),
        ];
    }

    /**
     * @return list<array{id: int, user: string, host: string, db: ?string, command: string, time: int, state: ?string, info: ?string}>
     */
    public function processList(): array
    {
        if (! $this->supported()) {
            return [];
        }

        return collect($this->connection()->select('SHOW FULL PROCESSLIST'))
            ->map(fn (object $process): array => [
                'id' => (int) $process->Id,
                'user' => (string) $process->User,
                'host' => (string) $process->Host,
                'db' => $process->db,
                'command' => (string) $process->Command,
                'time' => (int) $process->Time,
                'state' => $process->State,
                'info' => $process->Info,
            ])
            ->sortByDesc('time')
            ->values()
            ->all();
    }

    /**
     * The slow query log table is only readable when log_output includes TABLE
     * and the readonly user has SELECT on mysql.slow_log; otherwise empty.
     *
     * @return list<array{start_time: string, query_time: float, user_host: string, sql_text: string}>
     */
    public function slowQueries(int $limit = 10): array
    {
        if (! $this->supported()) {
            return [];
        }

        try {
            return collect($this->connection()->select(
                'SELECT start_time, query_time, user_host, sql_text FROM mysql.slow_log ORDER BY start_time DESC LIMIT '.max(1, min($limit, 50))
            ))->map(fn (object $row): array => [
                'start_time' => (string) $row->start_time,
                'query_time' => (float) $row->query_time,
                'user_host' => (string) $row->user_host,
                'sql_text' => trim((string) $row->sql_text),
            ])->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array{name: string, bytes: int}>
     */
    public function topTables(int $limit = 10): array
    {
        if (! $this->supported()) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($this->systemDatabases()), '?'));

        return collect($this->connection()->select(
            "SELECT CONCAT(TABLE_SCHEMA, '.', TABLE_NAME) AS name, COALESCE(DATA_LENGTH + INDEX_LENGTH, 0) AS bytes
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA NOT IN ({$placeholders})
             ORDER BY bytes DESC
             LIMIT ".max(1, min($limit, 50)),
            $this->systemDatabases()
        ))->map(fn (object $table): array => [
            'name' => (string) $table->name,
            'bytes' => (int) $table->bytes,
        ])->all();
    }

    /**
     * Human readable size, e.g. 12.4 MB.
     */
    public function size(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return number_format($value, $unit === 0 ? 0 : 1).' '.$units[$unit];
    }

    /**
     * Quote an identifier after it has been validated against information_schema.
     */
    public function quoteIdentifier(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    private function connectionName(): ?string
    {
        if (filled(config('database.connections.mysql_readonly.username'))) {
            return 'mysql_readonly';
        }

        return in_array(config('database.default'), ['mysql', 'mariadb'], true)
            ? config('database.default')
            : null;
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->connectionName());
    }

    private function databaseExists(string $database): bool
    {
        return in_array($database, array_column($this->databases(), 'name'), true);
    }

    private function tableExists(string $database, string $table): bool
    {
        return in_array($table, array_column($this->tables($database), 'name'), true);
    }

    /**
     * @return list<string>
     */
    private function systemDatabases(): array
    {
        return ['information_schema', 'mysql', 'performance_schema', 'sys'];
    }

    private function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $days > 0 ? "{$days}d {$hours}h" : "{$hours}h {$minutes}m";
    }
}
