<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Client extends Model
{
    protected $fillable = [
        'name',
        'email',
        'limit_domains',
        'limit_databases',
        'limit_mailboxes',
        'disk_quota_mb',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'limit_domains' => 'integer',
            'limit_databases' => 'integer',
            'limit_mailboxes' => 'integer',
            'disk_quota_mb' => 'integer',
        ];
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function domainCount(): int
    {
        return $this->domains()->count();
    }

    public function databaseCount(): int
    {
        return $this->domains()->whereNotNull('database_name')->count();
    }

    public function canAddDomain(): bool
    {
        return $this->limit_domains === null || $this->limit_domains < 0 || $this->domainCount() < $this->limit_domains;
    }

    public function canAddDatabase(): bool
    {
        return $this->limit_databases === null || $this->limit_databases < 0 || $this->databaseCount() < $this->limit_databases;
    }
}
