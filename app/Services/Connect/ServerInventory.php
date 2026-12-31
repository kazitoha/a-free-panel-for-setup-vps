<?php

namespace App\Services\Connect;

use App\Models\Domain;
use App\Services\Databases\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Throwable;

class ServerInventory
{
    public function __construct(private DatabaseManager $databases) {}

    /**
     * Snapshot shared with the peer to compare both servers before data is
     * shared. Everything is read with plain PHP, HTTP APIs, or SQL — the PHP
     * FPM process cannot run shell commands on this server.
     *
     * @return array<string, mixed>
     */
    public function build(): array
    {
        return [
            'app_commit' => $this->appCommit(),
            'laravel' => app()->version(),
            'php' => PHP_VERSION,
            'mysql' => $this->mysqlVersion(),
            'os' => $this->osName(),
            'databases' => $this->databaseNames(),
            'folders' => $this->folderPaths(),
            'domains' => $this->domainNames(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return list<array{label: string, self: string, peer: string, status: string, detail: ?string}>
     */
    public function compare(array $self, array $peer): array
    {
        $rows = [];

        $scalars = [
            'app_commit' => 'Panel version (git commit)',
            'laravel' => 'Laravel',
            'php' => 'PHP',
            'mysql' => 'MySQL',
            'os' => 'Operating system',
        ];

        foreach ($scalars as $key => $label) {
            $left = $this->scalarValue($self[$key] ?? null);
            $right = $this->scalarValue($peer[$key] ?? null);

            $rows[] = [
                'label' => $label,
                'self' => $left,
                'peer' => $right,
                'status' => $left === $right ? 'match' : 'diff',
                'detail' => null,
            ];
        }

        $sets = [
            'databases' => 'Databases',
            'folders' => 'Shared folders',
            'domains' => 'Active domains',
        ];

        foreach ($sets as $key => $label) {
            $left = $this->stringList($self[$key] ?? []);
            $right = $this->stringList($peer[$key] ?? []);
            $same = $left === $right;

            $onlySelf = array_values(array_diff($left, $right));
            $onlyPeer = array_values(array_diff($right, $left));
            $details = [];

            if ($onlySelf !== []) {
                $details[] = 'Only on this server: '.implode(', ', $onlySelf);
            }

            if ($onlyPeer !== []) {
                $details[] = 'Only on the other server: '.implode(', ', $onlyPeer);
            }

            $rows[] = [
                'label' => $label,
                'self' => $this->listValue($left),
                'peer' => $this->listValue($right),
                'status' => $same ? 'match' : 'diff',
                'detail' => $details === [] ? null : implode(' · ', $details),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $inventory
     * @return list<string>
     */
    public function shareableDatabases(array $inventory): array
    {
        return $this->stringList($inventory['databases'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $inventory
     * @return list<string>
     */
    public function shareableFolders(array $inventory): array
    {
        return $this->stringList($inventory['folders'] ?? []);
    }

    private function scalarValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return is_scalar($value) ? (string) $value : '—';
    }

    /**
     * @param  list<string>  $values
     */
    private function listValue(array $values): string
    {
        return $values === [] ? '—' : implode(', ', $values);
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);

        return $out;
    }

    private function appCommit(): ?string
    {
        $git = base_path('.git');

        if (! is_dir($git)) {
            return null;
        }

        $head = trim((string) @file_get_contents($git.'/HEAD'));

        if ($head === '') {
            return null;
        }

        $hash = $head;

        if (str_starts_with($head, 'ref: ')) {
            $ref = trim(substr($head, 5));
            $refFile = $git.'/'.$ref;
            $hash = is_file($refFile) ? trim((string) @file_get_contents($refFile)) : '';

            if ($hash === '' && is_file($git.'/packed-refs')) {
                foreach ((array) @file($git.'/packed-refs', FILE_IGNORE_NEW_LINES) as $line) {
                    if (is_string($line) && str_ends_with($line, ' '.$ref)) {
                        $hash = strtok(trim($line), ' ') ?: '';
                        break;
                    }
                }
            }
        }

        return preg_match('/^[a-f0-9]{7,40}$/', $hash) === 1 ? substr($hash, 0, 12) : null;
    }

    private function mysqlVersion(): ?string
    {
        $username = config('database.connections.mysql_admin.username');

        if (! is_string($username) || $username === '' || ! $this->databases->available()) {
            return null;
        }

        try {
            $row = DB::connection('mysql_admin')->selectOne('SELECT VERSION() AS version');
            $version = is_object($row) ? ($row->version ?? null) : null;

            return is_string($version) && $version !== '' ? $version : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function osName(): string
    {
        $release = '/etc/os-release';

        if (is_readable($release)) {
            $lines = (array) @file($release, FILE_IGNORE_NEW_LINES);

            foreach ($lines as $line) {
                if (is_string($line) && str_starts_with($line, 'PRETTY_NAME=')) {
                    $name = trim(substr($line, strlen('PRETTY_NAME=')), " \t\n\r\0\x0B\"'");

                    if ($name !== '') {
                        return $name;
                    }
                }
            }
        }

        return php_uname('s').' '.php_uname('r');
    }

    /**
     * @return list<string>
     */
    private function databaseNames(): array
    {
        if (! $this->databases->available()) {
            return [];
        }

        try {
            $names = [];

            foreach ($this->databases->databases() as $database) {
                $name = (string) ($database['name'] ?? '');

                if ($name !== '' && ! ($database['protected'] ?? false)) {
                    $names[] = $name;
                }
            }

            $names = array_values(array_unique($names));
            sort($names, SORT_STRING);

            return array_slice($names, 0, 200);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private function folderPaths(): array
    {
        $roots = (array) config('panel.domain_roots', ['/var/www']);
        $folders = [];

        foreach ($roots as $root) {
            $root = rtrim((string) $root, '/');

            if ($root === '' || ! is_dir($root) || ! is_readable($root)) {
                continue;
            }

            foreach ((array) @scandir($root) as $entry) {
                if (! is_string($entry) || $entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                    continue;
                }

                $path = $root.'/'.$entry;

                if (is_dir($path) && ! is_link($path)) {
                    $folders[] = $path;
                }
            }
        }

        $folders = array_values(array_unique($folders));
        sort($folders, SORT_STRING);

        return array_slice($folders, 0, 200);
    }

    /**
     * @return list<string>
     */
    private function domainNames(): array
    {
        try {
            return Domain::query()
                ->where('is_active', true)
                ->orderBy('domain')
                ->pluck('domain')
                ->map(fn (mixed $value): string => (string) $value)
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }
}
