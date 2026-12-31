<?php

namespace App\Services\Domains;

use App\Models\Domain;
use App\Services\Dns\PowerDnsClient;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;

/**
 * Pulls existing PowerDNS zones into the panel's domains table so zones that
 * were created outside the panel (or before it existed) still show up as
 * domains. Imported rows stay inactive so the Caddy config is never changed
 * until an admin configures them.
 */
class DomainSyncer
{
    private const SYNC_CACHE_KEY = 'domains.pdns_sync';

    private const SYNC_CACHE_MINUTES = 5;

    public function __construct(
        private PowerDnsClient $dns,
        private ActivityLogger $activity,
    ) {}

    /**
     * @return array{available: bool, imported: int, linked: int, cached: bool}
     */
    public function syncFromPowerDns(bool $force = false): array
    {
        if (! $this->dns->configured()) {
            return ['available' => false, 'imported' => 0, 'linked' => 0, 'cached' => false];
        }

        if (! $force && Cache::has(self::SYNC_CACHE_KEY)) {
            return ['available' => true, 'imported' => 0, 'linked' => 0, 'cached' => true];
        }

        $zones = $this->dns->zones();

        $domains = Domain::query()->get(['id', 'domain', 'dns_zone']);

        /** @var array<string, Domain> $byDomain */
        $byDomain = [];

        /** @var array<string, Domain> $byZone */
        $byZone = [];

        foreach ($domains as $existing) {
            $byDomain[strtolower((string) $existing->domain)] = $existing;

            if (is_string($existing->dns_zone) && $existing->dns_zone !== '') {
                $byZone[strtolower($existing->dns_zone)] = $existing;
            }
        }

        $imported = [];
        $linked = 0;

        foreach ($zones as $zone) {
            $name = rtrim(strtolower((string) ($zone['name'] ?? '')), '.');

            if (! $this->isHostname($name) || $this->isReverseZone($name)) {
                continue;
            }

            if (isset($byDomain[$name])) {
                $domain = $byDomain[$name];

                if ($domain->dns_zone === null) {
                    $domain->forceFill(['dns_zone' => $name])->saveQuietly();
                    $byZone[$name] = $domain;
                    $linked++;
                }

                continue;
            }

            if (isset($byZone[$name])) {
                continue;
            }

            $domain = new Domain([
                'domain' => $name,
                'type' => Domain::TYPE_STATIC,
                'document_root' => null,
                'php_version' => null,
                'is_active' => false,
                'dns_zone' => $name,
                'notes' => 'Synced from PowerDNS (inactive until site details are configured).',
            ]);

            $domain->saveQuietly();

            $byDomain[$name] = $domain;
            $byZone[$name] = $domain;
            $imported[] = $name;
        }

        if ($imported !== [] || $linked > 0) {
            $this->activity->log('domain.sync', sprintf(
                'Synced PowerDNS zones: %d imported, %d linked',
                count($imported),
                $linked,
            ), [
                'imported' => $imported,
                'linked' => $linked,
            ]);
        }

        Cache::put(self::SYNC_CACHE_KEY, now()->getTimestamp(), now()->addMinutes(self::SYNC_CACHE_MINUTES));

        return ['available' => true, 'imported' => count($imported), 'linked' => $linked, 'cached' => false];
    }

    private function isHostname(string $name): bool
    {
        return preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $name) === 1;
    }

    private function isReverseZone(string $name): bool
    {
        return str_ends_with($name, '.in-addr.arpa') || str_ends_with($name, '.ip6.arpa');
    }
}
