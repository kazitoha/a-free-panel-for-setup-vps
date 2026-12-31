<?php

namespace App\Services\Dns;

/**
 * Shared surface of the DNS providers a domain can be managed through.
 *
 * PowerDNS (authoritative, loopback API) and Cloudflare (per-domain token)
 * have intentionally different record APIs, so this contract only covers the
 * operations the panel needs to decide whether a provider is usable and to
 * locate a domain's zone: availability and zone lookup.
 */
interface DnsProviderClient
{
    /**
     * Whether this provider is configured and ready to be used.
     */
    public function configured(): bool;

    /**
     * Locate the zone that owns a hostname.
     *
     * @return array{id: string, name: string}|array{name: string}|null
     */
    public function findZone(string $name): ?array;
}
