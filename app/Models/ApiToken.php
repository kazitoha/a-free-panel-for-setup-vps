<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiToken extends Model
{
    public const SCOPES = [
        'status.read' => 'Server status and health',
        'domains.read' => 'List and read domains',
        'domains.write' => 'Create and update domains',
        'dns.read' => 'List DNS records',
        'dns.write' => 'Add and delete DNS records',
        'databases.read' => 'List MySQL databases',
        'databases.write' => 'Create and drop MySQL databases',
        'deploy.write' => 'Trigger domain deploys',
        'backup.write' => 'Queue site backups',
    ];

    protected $fillable = [
        'name',
        'token_hash',
        'token_prefix',
        'scopes',
        'created_by',
        'last_used_at',
        'last_used_ip',
        'expires_at',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Create a token and return [model, plain text token].
     *
     * @param  list<string>  $scopes
     * @return array{0: self, 1: string}
     */
    public static function issue(string $name, array $scopes, ?User $creator = null, ?int $expiresInDays = null): array
    {
        $scopes = array_values(array_intersect($scopes, array_keys(self::SCOPES)));

        if ($scopes === []) {
            throw new \InvalidArgumentException('Choose at least one API scope.');
        }

        $plain = 'vps_'.Str::random(48);

        $token = self::query()->create([
            'name' => trim($name) !== '' ? trim($name) : 'API token',
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 10),
            'scopes' => $scopes,
            'created_by' => $creator?->getKey(),
            'expires_at' => $expiresInDays !== null ? now()->addDays(max(1, $expiresInDays)) : null,
        ]);

        return [$token, $plain];
    }

    public static function findByToken(string $plain): ?self
    {
        $token = self::query()->where('token_hash', hash('sha256', $plain))->first();

        if ($token === null) {
            return null;
        }

        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            return null;
        }

        return $token;
    }

    public function hasScope(string $scope): bool
    {
        return in_array('*', (array) $this->scopes, true)
            || in_array($scope, (array) $this->scopes, true);
    }
}
