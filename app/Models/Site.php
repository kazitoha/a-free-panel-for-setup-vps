<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    public const CHECK_HTTP = 'http';

    public const CHECK_TCP = 'tcp';

    protected $fillable = [
        'name', 'url', 'type', 'document_root', 'php_version', 'server',
        'check_type', 'port', 'method', 'expected_status', 'keyword', 'keyword_absent',
        'request_headers', 'request_body', 'response_threshold_ms',
        'is_active', 'notifications_enabled', 'sort_order', 'last_status_code', 'last_check_ok',
        'last_response_ms', 'last_checked_at', 'ssl_expires_at', 'last_error', 'notes',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'notifications_enabled' => 'boolean',
        'keyword_absent' => 'boolean',
        'request_headers' => 'encrypted:array',
        'expected_status' => 'integer',
        'port' => 'integer',
        'response_threshold_ms' => 'integer',
        'last_check_ok' => 'boolean',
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
        if ($this->last_check_ok !== null) {
            return $this->last_check_ok;
        }

        return $this->last_status_code !== null
            && $this->last_status_code >= 200
            && $this->last_status_code < 400;
    }

    public function isTcpCheck(): bool
    {
        return $this->check_type === self::CHECK_TCP;
    }

    /**
     * Resolve the port a TCP check should connect to.
     */
    public function resolvedPort(): ?int
    {
        if ($this->port !== null && $this->port > 0 && $this->port <= 65535) {
            return (int) $this->port;
        }

        $scheme = strtolower((string) parse_url((string) $this->url, PHP_URL_SCHEME));
        $port = parse_url((string) $this->url, PHP_URL_PORT);

        if (is_int($port)) {
            return $port;
        }

        return match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
    }

    public function resolvedHost(): ?string
    {
        $url = trim((string) $this->url);

        if ($url !== '' && ! str_contains($url, '://')) {
            $url = 'http://'.$url;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }

    public function sslDaysLeft(): ?int
    {
        return $this->ssl_expires_at
            ? (int) now()->diffInDays($this->ssl_expires_at, false)
            : null;
    }
}
