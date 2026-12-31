<?php

namespace App\Services\Backups;

use App\Services\Databases\DatabaseInspector;
use Illuminate\Support\Facades\DB;

class DatabaseBackupTargets
{
    public function __construct(private DatabaseInspector $inspector) {}

    /**
     * Databases that receive their own backup file and Drive folder.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = collect($this->inspector->databases())
            ->pluck('name')
            ->filter(fn (mixed $name): bool => is_string($name) && preg_match('/^[A-Za-z0-9_$-]+$/', $name) === 1)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($names !== []) {
            return $names;
        }

        $default = (string) DB::connection()->getDatabaseName();
        $default = basename($default);

        if ($default === '' || $default === ':memory:') {
            return ['database'];
        }

        return preg_match('/^[A-Za-z0-9_$-]+$/', $default) === 1 ? [$default] : ['database'];
    }
}
