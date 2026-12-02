<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    protected $fillable = [
        'name', 'url', 'type', 'document_root', 'php_version', 'server',
        'is_active', 'sort_order', 'last_status_code', 'last_response_ms',
        'last_checked_at', 'ssl_expires_at', 'last_error', 'notes',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_checked_at' => 'datetime',
        'ssl_expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updated(function (Site $site): void {
            if (! $site->wasChanged('is_active') || $site->is_active) {
                return;
            }

            $site->incidents()
                ->whereNull('resolved_at')
                ->get()
                ->each(function (Incident $incident): void {
                    $incident->update([
                        'resolved_at' => now(),
                        'body' => trim(($incident->body ?? '')."\n\nClosed automatically: site monitoring was disabled."),
                    ]);
                });
        });
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    public function isUp(): bool
    {
        return $this->last_status_code !== null
            && $this->last_status_code >= 200
            && $this->last_status_code < 400;
    }

    public function sslDaysLeft(): ?int
    {
        return $this->ssl_expires_at
            ? (int) now()->diffInDays($this->ssl_expires_at, false)
            : null;
    }
}
