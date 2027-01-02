<?php

namespace App\Models;

use Database\Factories\DomainFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Domain extends Model
{
    /** @use HasFactory<DomainFactory> */
    use HasFactory;

    public const TYPE_LARAVEL = 'laravel';

    public const TYPE_PHP = 'php';

    public const TYPE_STATIC = 'static';

    public const TYPE_PROXY = 'proxy';

    public const RELEASE_STRATEGY_IN_PLACE = 'in_place';

    public const RELEASE_STRATEGY_SYMLINK = 'symlink';

    public const DNS_PROVIDER_LOCAL = 'local';

    public const DNS_PROVIDER_CLOUDFLARE = 'cloudflare';

    public const SSL_MODE_AUTO = 'auto';

    public const SSL_MODE_CUSTOM = 'custom';

    /**
     * @return array<string, string>
     */
    public static function types(): array
    {
        return [
            self::TYPE_LARAVEL => 'Laravel (public/ + PHP)',
            self::TYPE_PHP => 'PHP site',
            self::TYPE_STATIC => 'Static HTML',
            self::TYPE_PROXY => 'Reverse proxy',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function releaseStrategies(): array
    {
        return [
            self::RELEASE_STRATEGY_IN_PLACE => 'In place (run the command in the application root)',
            self::RELEASE_STRATEGY_SYMLINK => 'Atomic symlink releases (git clone into releases/ and switch current)',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function dnsProviders(): array
    {
        return [
            self::DNS_PROVIDER_LOCAL => 'Direct domain (PowerDNS on this server)',
            self::DNS_PROVIDER_CLOUDFLARE => 'Cloudflare DNS (API)',
        ];
    }

    protected $fillable = [
        'domain',
        'type',
        'document_root',
        'app_root',
        'php_version',
        'proxy_target',
        'is_active',
        'notes',
        'dns_zone',
        'dns_provider',
        'cloudflare_zone_id',
        'cloudflare_api_token',
        'cloudflare_proxied',
        'database_name',
        'database_user',
        'client_id',
        'ssl_mode',
        'disk_quota_mb',
        'traffic_quota_mb',
        'disk_used_bytes',
        'traffic_used_bytes',
        'metrics_updated_at',
        'deploy_webhook_token',
        'auto_deploy_enabled',
        'deploy_branch',
        'scheduler_enabled',
        'queue_worker_enabled',
        'runtime_state',
        'deploy_command',
        'pre_deploy_command',
        'post_deploy_command',
        'rollback_command',
        'health_check_url',
        'deploy_rollback_target_id',
        'release_strategy',
        'deploy_requested_at',
        'deploy_requested_by',
        'deploy_started_at',
        'deploy_finished_at',
        'deploy_status',
        'deploy_exit_code',
        'deploy_output',
        'deploy_duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'cloudflare_api_token' => 'encrypted',
            'cloudflare_proxied' => 'boolean',
            'scheduler_enabled' => 'boolean',
            'queue_worker_enabled' => 'boolean',
            'runtime_state' => 'array',
            'deploy_requested_at' => 'datetime',
            'deploy_started_at' => 'datetime',
            'deploy_finished_at' => 'datetime',
            'deploy_exit_code' => 'integer',
            'deploy_duration_ms' => 'integer',
            'deploy_rollback_target_id' => 'integer',
            'disk_quota_mb' => 'integer',
            'traffic_quota_mb' => 'integer',
            'disk_used_bytes' => 'integer',
            'traffic_used_bytes' => 'integer',
            'metrics_updated_at' => 'datetime',
            'auto_deploy_enabled' => 'boolean',
        ];
    }

    public function backups(): HasMany
    {
        return $this->hasMany(DomainBackup::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function usesCustomSsl(): bool
    {
        return $this->ssl_mode === self::SSL_MODE_CUSTOM;
    }

    public function ensureWebhookToken(): string
    {
        if (filled($this->deploy_webhook_token)) {
            return (string) $this->deploy_webhook_token;
        }

        $token = Str::random(48);
        $this->forceFill(['deploy_webhook_token' => $token])->saveQuietly();

        return $token;
    }

    public function usesPhp(): bool
    {
        return in_array($this->type, [self::TYPE_LARAVEL, self::TYPE_PHP], true);
    }

    public function isLaravel(): bool
    {
        return $this->type === self::TYPE_LARAVEL;
    }

    public function deploys(): HasMany
    {
        return $this->hasMany(DomainDeploy::class);
    }

    public function isProxy(): bool
    {
        return $this->type === self::TYPE_PROXY;
    }

    public function usesCloudflareDns(): bool
    {
        return $this->dns_provider === self::DNS_PROVIDER_CLOUDFLARE;
    }

    /**
     * Directory the deploy command and artisan runtime run in. Laravel sites
     * default to the parent of public/; other types fall back to the document
     * root (or the explicit app_root for reverse-proxy apps).
     */
    public function resolvedAppRoot(): ?string
    {
        if (is_string($this->app_root) && trim($this->app_root) !== '') {
            return self::isValidDocumentRoot($this->app_root)
                ? '/'.trim($this->app_root, '/')
                : null;
        }

        if (! is_string($this->document_root) || trim($this->document_root) === '') {
            return null;
        }

        if (! $this->isProxy() && ! self::isValidDocumentRoot($this->document_root)) {
            return null;
        }

        $root = '/'.trim($this->document_root, '/');

        if ($this->isLaravel() && basename($root) === 'public') {
            $parent = dirname($root);

            return self::isValidDocumentRoot($parent) ? $parent : null;
        }

        return $root;
    }

    public function runtimeHasFailures(): bool
    {
        if (! $this->isLaravel()) {
            return false;
        }

        return ($this->scheduler_enabled && $this->runtimeStatus('scheduler')['status'] === 'failed')
            || ($this->queue_worker_enabled && $this->runtimeStatus('worker')['status'] === 'failed');
    }

    /**
     * @return array{status: ?string, at: ?string}
     */
    public function runtimeStatus(string $task): array
    {
        $state = $this->runtime_state[$task] ?? null;

        if (! is_array($state)) {
            return ['status' => null, 'at' => null];
        }

        return [
            'status' => is_string($state['status'] ?? null) ? $state['status'] : null,
            'at' => is_string($state['at'] ?? null) ? $state['at'] : null,
        ];
    }

    public function fpmSocket(): string
    {
        $version = $this->php_version ?: (PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION);

        return 'unix//run/php/php'.$version.'-fpm.sock';
    }

    public function hasValidDocumentRoot(): bool
    {
        return self::isValidDocumentRoot($this->document_root);
    }

    public static function isValidDocumentRoot(?string $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        $root = '/'.trim($value, '/');

        if (preg_match('/^\/[A-Za-z0-9._\/-]+$/', $root) !== 1 || str_contains($root, '..')) {
            return false;
        }

        foreach ((array) config('panel.domain_roots', ['/var/www']) as $allowed) {
            $allowed = rtrim((string) $allowed, '/');

            if ($allowed !== '' && ($root === $allowed || str_starts_with($root, $allowed.'/'))) {
                return true;
            }
        }

        return false;
    }
}
