<?php

namespace App\Services\Connect;

use App\Models\ConnectInvite;
use Illuminate\Support\Str;

class ConnectInviteManager
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function ttlMinutes(): int
    {
        return max(1, (int) config('panel.connect_invite_ttl_minutes', 15));
    }

    /**
     * Create a one-time invite key. Existing unused invites are invalidated so
     * only the newest key can ever pair with this server.
     *
     * @return array{invite: ConnectInvite, key: string}
     */
    public function generate(string $createdBy): array
    {
        $this->revokeAll();

        $key = $this->randomKey();

        $invite = ConnectInvite::query()->create([
            'token_hash' => $this->hashKey($key),
            'created_by' => $createdBy,
            'expires_at' => now()->addMinutes($this->ttlMinutes()),
        ]);

        return ['invite' => $invite, 'key' => $key];
    }

    /**
     * Accepts keys with lowercase letters, spaces, or missing hyphens.
     */
    public function normalizeKey(string $key): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $key));
    }

    public function hashKey(string $key): string
    {
        return hash('sha256', $this->normalizeKey($key));
    }

    public function findUsable(string $key): ?ConnectInvite
    {
        $normalized = $this->normalizeKey($key);

        if (strlen($normalized) !== 16) {
            return null;
        }

        return ConnectInvite::query()
            ->where('token_hash', $this->hashKey($normalized))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    public function consume(ConnectInvite $invite, string $nodeId): void
    {
        $invite->forceFill([
            'used_at' => now(),
            'used_by_node_id' => Str::limit($nodeId, 64, ''),
        ])->save();
    }

    public function active(): ?ConnectInvite
    {
        return ConnectInvite::query()
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
    }

    public function revokeAll(): int
    {
        return ConnectInvite::query()
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()]);
    }

    private function randomKey(): string
    {
        $characters = '';
        $length = strlen(self::ALPHABET);

        for ($i = 0; $i < 16; $i++) {
            $characters .= self::ALPHABET[random_int(0, $length - 1)];
        }

        return implode('-', str_split($characters, 4));
    }
}
