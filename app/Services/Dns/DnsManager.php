<?php

namespace App\Services\Dns;

use App\Models\Domain;
use RuntimeException;

/**
 * Provider-agnostic DNS operations for a domain: PowerDNS for local zones,
 * Cloudflare for domains using the Cloudflare API.
 */
class DnsManager
{
    public function __construct(
        private PowerDnsClient $powerDns,
        private CloudflareClient $cloudflare,
    ) {}

    public function isCloudflare(Domain $domain): bool
    {
        return $domain->usesCloudflareDns();
    }

    public function configured(Domain $domain): bool
    {
        return $domain->usesCloudflareDns()
            ? $this->cloudflare->configured($domain->cloudflare_api_token)
            : $this->powerDns->configured();
    }

    public function zone(Domain $domain): string
    {
        return rtrim(strtolower((string) ($domain->dns_zone ?: $domain->domain)), '.');
    }

    /**
     * @return list<array{name: string, type: string, ttl: int, content: string, disabled: bool}>
     */
    public function records(Domain $domain): array
    {
        if (! $this->configured($domain)) {
            return [];
        }

        if ($domain->usesCloudflareDns()) {
            return $this->cloudflare->records($domain, $domain->cloudflare_api_token);
        }

        return $this->powerDns->records($this->zone($domain));
    }

    /**
     * Ensure a record exists, creating it when missing.
     *
     * @return 'created'|'exists'
     */
    public function ensureRecord(
        Domain $domain,
        string $name,
        string $type,
        string $content,
        int $ttl = 3600,
        ?int $priority = null,
    ): string {
        if (! $this->configured($domain)) {
            throw new RuntimeException($domain->usesCloudflareDns()
                ? 'Cloudflare API token is not configured for this domain.'
                : 'PowerDNS is not connected yet.');
        }

        $type = strtoupper(trim($type));

        if ($domain->usesCloudflareDns()) {
            $action = $this->cloudflare->ensureRecord(
                $domain,
                $name,
                $type,
                $content,
                $ttl === 3600 ? 1 : $ttl,
                $priority,
                $domain->cloudflare_api_token,
            );

            return $action === 'unchanged' ? 'exists' : 'created';
        }

        $zone = $this->zone($domain);
        $fqdn = $this->powerDns->normalizeRecordName($zone, $name);
        $normalized = $this->powerDns->normalizeContent($zone, $type, $content, $priority);

        foreach ($this->powerDns->records($zone) as $record) {
            if (rtrim(strtolower($record['name']), '.') === rtrim(strtolower($fqdn), '.')
                && strtoupper($record['type']) === $type
                && $record['content'] === $normalized) {
                return 'exists';
            }
        }

        $this->powerDns->addRecord($zone, $name, $type, $content, $ttl, $priority);

        return 'created';
    }
}
