<?php

namespace App\Services\Dns;

use App\Models\Domain;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal Cloudflare DNS API client used when a domain's DNS is hosted at
 * Cloudflare instead of the server's local PowerDNS instance.
 */
class CloudflareClient implements DnsProviderClient
{
    public function configured(?string $token = null): bool
    {
        return $this->resolveToken($token) !== '';
    }

    public function resolveToken(?string $token = null): string
    {
        $token = trim((string) ($token ?: config('panel.cloudflare_api_token', '')));

        return $token;
    }

    /**
     * Locate the Cloudflare zone that owns a hostname, walking up parent
     * labels for subdomains such as app.example.com -> example.com.
     *
     * @return array{id: string, name: string}
     */
    public function findZone(string $domain, ?string $token = null): array
    {
        $domain = strtolower(trim($domain, '.'));
        $labels = explode('.', $domain);
        $attempts = max(0, count($labels) - 1);

        for ($i = 0; $i < $attempts; $i++) {
            $candidate = implode('.', array_slice($labels, $i));
            $result = $this->data(
                $this->request($token)->get('/zones', ['name' => $candidate, 'per_page' => 1]),
                "Could not look up the Cloudflare zone for {$domain}",
            );

            if (! is_array($result)) {
                continue;
            }

            foreach ($result as $zone) {
                if (! is_array($zone)) {
                    continue;
                }

                $id = trim((string) ($zone['id'] ?? ''));
                $name = strtolower(trim((string) ($zone['name'] ?? ''), '.'));

                if ($id !== '' && $name === $candidate) {
                    return ['id' => $id, 'name' => $name];
                }
            }
        }

        throw new RuntimeException("Cloudflare zone not found for {$domain}. Add the domain to Cloudflare first.");
    }

    /**
     * @return array{id: string, name: string}
     */
    public function resolveZone(Domain $domain, ?string $token = null): array
    {
        $zoneId = trim((string) $domain->cloudflare_zone_id);

        if ($zoneId !== '') {
            $zone = $this->data(
                $this->request($token)->get('/zones/'.rawurlencode($zoneId)),
                'Could not load the configured Cloudflare zone',
            );

            if (is_array($zone) && isset($zone['id'], $zone['name'])) {
                return [
                    'id' => (string) $zone['id'],
                    'name' => strtolower(trim((string) $zone['name'], '.')),
                ];
            }

            throw new RuntimeException('The configured Cloudflare zone id is not valid.');
        }

        return $this->findZone($domain->domain, $token);
    }

    /**
     * Create or update the default A records for a domain.
     *
     * @return array{zone_id: string, zone_name: string, created: list<string>, updated: list<string>, unchanged: list<string>}
     */
    public function syncDomainRecords(
        Domain $domain,
        string $ip,
        bool $proxied = false,
        ?string $token = null,
    ): array {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('A valid IPv4 address is required for Cloudflare A records.');
        }

        $zone = $this->resolveZone($domain, $token);
        $apex = strtolower(trim($domain->domain, '.'));
        $names = [$apex];

        if ($zone['name'] === $apex) {
            $names[] = 'www.'.$apex;
        }

        $result = [
            'zone_id' => $zone['id'],
            'zone_name' => $zone['name'],
            'created' => [],
            'updated' => [],
            'unchanged' => [],
        ];

        foreach ($names as $name) {
            $action = $this->upsertARecord($zone['id'], $name, $ip, $proxied, $token);
            $result[$action][] = $name;
        }

        return $result;
    }

    /**
     * List A/AAAA/CNAME/TXT/MX records for a domain from its Cloudflare zone.
     *
     * @return list<array{name: string, type: string, ttl: int, content: string, proxied: bool, disabled: bool}>
     */
    public function records(Domain $domain, ?string $token = null): array
    {
        $zone = $this->resolveZone($domain, $token);
        $result = $this->data(
            $this->request($token)->get('/zones/'.rawurlencode($zone['id']).'/dns_records', ['per_page' => 100]),
            'Could not load Cloudflare DNS records',
        );

        $rows = [];
        $domainName = strtolower(trim($domain->domain, '.'));

        foreach ((array) $result as $record) {
            if (! is_array($record)) {
                continue;
            }

            $name = strtolower(trim((string) ($record['name'] ?? ''), '.'));

            if ($name !== $domainName && ! str_ends_with($name, '.'.$domainName)) {
                continue;
            }

            $rows[] = [
                'name' => $name,
                'type' => strtoupper((string) ($record['type'] ?? '')),
                'ttl' => (int) ($record['ttl'] ?? 1),
                'content' => (string) ($record['content'] ?? ''),
                'proxied' => (bool) ($record['proxied'] ?? false),
                'disabled' => false,
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$a['name'], $a['type'], $a['content']] <=> [$b['name'], $b['type'], $b['content']]);

        return $rows;
    }

    /**
     * Create or update one DNS record in the domain's Cloudflare zone.
     *
     * @return 'created'|'updated'|'unchanged'
     */
    public function ensureRecord(
        Domain $domain,
        string $name,
        string $type,
        string $content,
        int $ttl = 1,
        ?int $priority = null,
        ?string $token = null,
    ): string {
        $token = $token ?? $domain->cloudflare_api_token;
        $type = strtoupper(trim($type));

        if (in_array($type, ['ALIAS', 'DNAME', 'DS', 'HINFO', 'LOC', 'NAPTR', 'RP', 'SPF', 'SSHFP', 'TLSA'], true)) {
            throw new RuntimeException("Cloudflare DNS does not support the {$type} record type from the panel.");
        }

        $zone = $this->resolveZone($domain, $token);
        $fqdn = $this->recordFqdn((string) $domain->domain, $name, $zone['name']);
        $content = trim($content);

        if ($type === 'TXT') {
            if (strlen($content) >= 2 && str_starts_with($content, '"') && str_ends_with($content, '"')) {
                $content = substr($content, 1, -1);
            }
        }

        if ($type === 'MX') {
            if (preg_match('/^(\d{1,5})\s+(\S+)$/', $content, $matches) === 1) {
                $priority = (int) $matches[1];
                $content = $matches[2];
            }
            $priority = $priority ?? 10;
        }

        $existing = $this->data(
            $this->request($token)->get('/zones/'.rawurlencode($zone['id']).'/dns_records', [
                'type' => $type,
                'name' => $fqdn,
                'per_page' => 100,
            ]),
            "Could not read existing Cloudflare {$type} records for {$fqdn}",
        );

        $record = null;

        foreach ((array) $existing as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (strtolower(trim((string) ($row['name'] ?? ''), '.')) === strtolower($fqdn)
                && strtoupper((string) ($row['type'] ?? '')) === $type) {
                $record = $row;
                break;
            }
        }

        $payload = [
            'type' => $type,
            'name' => $fqdn,
            'content' => $content,
            'ttl' => $ttl,
            'proxied' => false,
        ];

        if ($type === 'MX') {
            $payload['priority'] = $priority;
        }

        $normalize = fn (string $value): string => strtolower(rtrim(trim($value), '.'));

        if (is_array($record)) {
            $sameContent = $normalize((string) ($record['content'] ?? '')) === $normalize($content);
            $samePriority = $type !== 'MX' || (int) ($record['priority'] ?? 0) === (int) $priority;

            if ($sameContent && $samePriority) {
                return 'unchanged';
            }

            $id = trim((string) ($record['id'] ?? ''));

            if ($id === '') {
                throw new RuntimeException("The existing Cloudflare {$type} record for {$fqdn} has no id.");
            }

            $this->data(
                $this->request($token)->patch('/zones/'.rawurlencode($zone['id']).'/dns_records/'.rawurlencode($id), $payload),
                "Could not update the Cloudflare {$type} record for {$fqdn}",
            );

            return 'updated';
        }

        $this->data(
            $this->request($token)->post('/zones/'.rawurlencode($zone['id']).'/dns_records', $payload),
            "Could not create the Cloudflare {$type} record for {$fqdn}",
        );

        return 'created';
    }

    private function recordFqdn(string $domain, string $name, string $zoneName): string
    {
        $domain = strtolower(trim($domain, '.'));
        $name = strtolower(trim($name));

        if ($name === '' || $name === '@') {
            return $domain;
        }

        if (str_ends_with($name, '.')) {
            return trim($name, '.');
        }

        if ($name === $domain || str_ends_with($name, '.'.$domain)) {
            return $name;
        }

        return $name.'.'.$domain;
    }

    /**
     * @return 'created'|'updated'|'unchanged'
     */
    private function upsertARecord(
        string $zoneId,
        string $name,
        string $ip,
        bool $proxied,
        ?string $token,
    ): string {
        $existing = $this->data(
            $this->request($token)->get('/zones/'.rawurlencode($zoneId).'/dns_records', [
                'type' => 'A',
                'name' => $name,
                'per_page' => 100,
            ]),
            "Could not read existing Cloudflare records for {$name}",
        );

        $record = null;

        foreach ((array) $existing as $row) {
            if (is_array($row)
                && strtolower(trim((string) ($row['name'] ?? ''), '.')) === $name
                && strtoupper((string) ($row['type'] ?? '')) === 'A') {
                $record = $row;
                break;
            }
        }

        $payload = [
            'type' => 'A',
            'name' => $name,
            'content' => $ip,
            'ttl' => 1,
            'proxied' => $proxied,
        ];

        if (is_array($record)) {
            if ((string) ($record['content'] ?? '') === $ip && (bool) ($record['proxied'] ?? false) === $proxied) {
                return 'unchanged';
            }

            $id = trim((string) ($record['id'] ?? ''));

            if ($id === '') {
                throw new RuntimeException("The existing Cloudflare A record for {$name} has no id.");
            }

            $this->data(
                $this->request($token)->patch('/zones/'.rawurlencode($zoneId).'/dns_records/'.rawurlencode($id), $payload),
                "Could not update the Cloudflare A record for {$name}",
            );

            return 'updated';
        }

        $this->data(
            $this->request($token)->post('/zones/'.rawurlencode($zoneId).'/dns_records', $payload),
            "Could not create the Cloudflare A record for {$name}",
        );

        return 'created';
    }

    private function request(?string $token): PendingRequest
    {
        $token = $this->resolveToken($token);

        if ($token === '') {
            throw new RuntimeException('Cloudflare API token is not configured. Add it on the domain or set CLOUDFLARE_API_TOKEN in .env.');
        }

        return Http::baseUrl(rtrim((string) config('panel.cloudflare_api_url', 'https://api.cloudflare.com/client/v4'), '/'))
            ->withToken($token)
            ->acceptJson()
            ->asJson()
            ->timeout(20);
    }

    private function data(Response $response, string $context): mixed
    {
        $json = $response->json();

        if (! $response->successful() || ! is_array($json) || ($json['success'] ?? false) !== true) {
            $messages = [];

            if (is_array($json) && is_array($json['errors'] ?? null)) {
                foreach ($json['errors'] as $error) {
                    if (! is_array($error)) {
                        continue;
                    }

                    $message = trim((string) ($error['message'] ?? ''));
                    $code = trim((string) ($error['code'] ?? ''));

                    if ($message !== '') {
                        $messages[] = $code !== '' ? "{$message} ({$code})" : $message;
                    }
                }
            }

            $detail = implode('; ', $messages);

            throw new RuntimeException($detail !== ''
                ? "{$context}: {$detail}"
                : "{$context} (HTTP {$response->status()}).");
        }

        return $json['result'] ?? null;
    }
}
