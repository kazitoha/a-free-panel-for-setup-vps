<?php

namespace App\Services\Connect;

use App\Models\PanelMeta;
use Illuminate\Support\Str;

class PanelIdentity
{
    public const INSTALLATION_KEY = 'connect.installation_id';

    public function id(): string
    {
        $existing = PanelMeta::get(self::INSTALLATION_KEY);

        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $id = (string) Str::uuid();
        PanelMeta::put(self::INSTALLATION_KEY, $id);

        return $id;
    }

    public function label(): string
    {
        $hostname = gethostname();

        return is_string($hostname) && trim($hostname) !== ''
            ? trim($hostname)
            : 'Panel server';
    }

    public function ownUrl(): string
    {
        $configured = trim((string) config('app.url', ''));

        if ($configured === '') {
            $configured = rtrim(url('/'), '/');
        }

        try {
            return $this->normalizeUrl($configured);
        } catch (ConnectException) {
            return rtrim($configured, '/');
        }
    }

    public function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            throw new ConnectException('Enter the other server\'s panel URL.');
        }

        if (preg_match('#^https?://#i', $url) !== 1) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);

        if ($parts === false
            || ! isset($parts['host'])
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            throw new ConnectException('Enter a valid server URL starting with http:// or https://.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ConnectException('Server URLs cannot contain credentials, query strings, or fragments.');
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        if (preg_match('#/admin/connect$#i', $path) === 1) {
            $path = substr($path, 0, -strlen('/admin/connect'));
        }

        if (str_contains($path, '..')) {
            throw new ConnectException('Enter a valid server URL.');
        }

        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $normalized = strtolower((string) $parts['scheme']).'://'.$host.$port.$path;

        if (strlen($normalized) > 255) {
            throw new ConnectException('The server URL is too long.');
        }

        return $normalized;
    }

    public function isSelfUrl(string $url): bool
    {
        try {
            return $this->normalizeUrl($url) === $this->normalizeUrl($this->ownUrl());
        } catch (ConnectException) {
            return false;
        }
    }
}
