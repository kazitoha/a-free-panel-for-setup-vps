<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    protected $fillable = [
        'name', 'url', 'type', 'document_root', 'php_version', 'server',
        'is_active', 'notifications_enabled', 'sort_order', 'last_status_code', 'last_response_ms',
        'last_checked_at', 'ssl_expires_at', 'last_error', 'notes',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'notifications_enabled' => 'boolean',
        'last_checked_at' => 'datetime',
        'ssl_expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updated(function (Site $site): void {
            if ($site->wasChanged('is_active') && ! $site->is_active) {
                $site->resolveOpenIncidents('Closed automatically: site monitoring was disabled.');
            }

            if ($site->wasChanged('notifications_enabled') && ! $site->notifications_enabled) {
                $site->resolveOpenIncidents('Closed automatically: notifications were disabled for this site.');
            }
        });
    }

    public function resolveOpenIncidents(string $note): void
    {
        $this->incidents()
            ->whereNull('resolved_at')
            ->get()
            ->each(function (Incident $incident) use ($note): void {
                $incident->update([
                    'resolved_at' => now(),
                    'body' => trim(($incident->body ?? '')."\n\n{$note}"),
                ]);
            });
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    public function checks(): HasMany
    {
        return $this->hasMany(SiteCheck::class);
    }

    /**
     * Percentage of successful checks inside the window, or null when the
     * window holds no samples yet.
     */
    public function uptimePercent(int $hours = 24): ?float
    {
        $row = $this->checks()
            ->where('checked_at', '>=', now()->subHours($hours))
            ->selectRaw('count(*) as total, sum(case when is_up then 1 else 0 end) as up')
            ->first();

        $total = (int) ($row?->getAttribute('total') ?? 0);

        if ($total === 0) {
            return null;
        }

        return round(((int) $row->getAttribute('up')) / $total * 100, 1);
    }

    public function averageResponseMs(int $hours = 24): ?int
    {
        $average = $this->checks()
            ->where('checked_at', '>=', now()->subHours($hours))
            ->avg('response_ms');

        return $average === null ? null : (int) round((float) $average);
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
