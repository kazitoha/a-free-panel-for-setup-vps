<?php

namespace App\Models;

use Database\Factories\DomainFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Domain extends Model
{
    /** @use HasFactory<DomainFactory> */
    use HasFactory;

    public const TYPE_LARAVEL = 'laravel';

    public const TYPE_PHP = 'php';

    public const TYPE_STATIC = 'static';

    public const TYPE_PROXY = 'proxy';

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

    protected $fillable = [
        'domain',
        'type',
        'document_root',
        'php_version',
        'proxy_target',
        'is_active',
        'notes',
        'dns_zone',
        'database_name',
        'database_user',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function usesPhp(): bool
    {
        return in_array($this->type, [self::TYPE_LARAVEL, self::TYPE_PHP], true);
    }

    public function isProxy(): bool
    {
        return $this->type === self::TYPE_PROXY;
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
