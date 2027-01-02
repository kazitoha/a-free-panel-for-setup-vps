<?php

namespace App\Services\Dns;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for the PowerDNS Authoritative HTTP API.
 *
 * The API listens on the loopback interface only; the key lives in the
 * server .env. All mutations validate their input before talking to PowerDNS.
 */
class PowerDnsClient implements DnsProviderClient
{
    public const RECORD_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA', 'PTR', 'ALIAS', 'DNAME', 'DS', 'HINFO', 'LOC', 'NAPTR', 'RP', 'SPF', 'SSHFP', 'TLSA'];

    public function configured(): bool
    {
        return trim((string) config('panel.pdns_api_url')) !== ''
            && trim((string) config('panel.pdns_api_key')) !== '';
    }

    /**
     * @return list<array{id: string, name: string, kind: string, serial: ?string}>
     */
    public function zones(): array
    {
        $response = $this->request()->get($this->basePath('/zones'));

        $this->throwIfFailed($response);

        $zones = $response->json();

        if (! is_array($zones)) {
            return [];
        }

        $list = [];

        foreach ($zones as $zone) {
            if (! is_array($zone)) {
                continue;
            }

            $id = (string) ($zone['id'] ?? $zone['name'] ?? '');

            if ($id === '') {
                continue;
            }

            $list[] = [
                'id' => $id,
                'name' => rtrim((string) ($zone['name'] ?? $id), '.'),
                'kind' => (string) ($zone['kind'] ?? 'Native'),
                'serial' => isset($zone['serial']) ? (string) $zone['serial'] : null,
            ];
        }

        usort($list, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    public function zone(string $zone): array
    {
        $response = $this->request()->get($this->basePath('/zones/'.rawurlencode($this->fqdn($zone))));

        $this->throwIfFailed($response, "Zone not found: {$zone}");

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findZone(string $zone): ?array
    {
        try {
            return $this->zone($zone);
        } catch (RuntimeException $exception) {
            if (str_ends_with($exception->getMessage(), '(HTTP 404)')) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Flatten the zone's rrsets into one row per record.
     *
     * @return list<array{name: string, type: string, ttl: int, content: string, disabled: bool}>
     */
    public function records(string $zone): array
    {
        $data = $this->zone($zone);
        $rows = [];

        foreach ((array) ($data['rrsets'] ?? []) as $rrset) {
            if (! is_array($rrset)) {
                continue;
            }

            $name = rtrim((string) ($rrset['name'] ?? ''), '.');
            $type = strtoupper((string) ($rrset['type'] ?? ''));
            $ttl = (int) ($rrset['ttl'] ?? 3600);

            foreach ((array) ($rrset['records'] ?? []) as $record) {
                if (! is_array($record)) {
                    continue;
                }

                $rows[] = [
                    'name' => $name,
                    'type' => $type,
                    'ttl' => $ttl,
                    'content' => (string) ($record['content'] ?? ''),
                    'disabled' => (bool) ($record['disabled'] ?? false),
                ];
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a['name'], $a['type'], $a['content']] <=> [$b['name'], $b['type'], $b['content']]);

        return $rows;
    }

    /**
     * @param  list<string>  $nameservers
     */
    public function createZone(string $name, array $nameservers = []): void
    {
        $name = $this->normalizeZoneName($name);
        $nameservers = array_values(array_filter(array_map(fn (string $ns): string => $this->canonicalHost($ns, $name), $nameservers)));

        if ($nameservers === []) {
            $nameservers = array_values(array_filter(array_map(
                fn (string $ns): string => $this->canonicalHost(trim($ns), $name),
                (array) config('panel.pdns_default_nameservers', []),
            )));
        }

        if ($nameservers === []) {
            // A fresh IP-mode install has no public nameserver hostnames yet.
            // Use ns1/ns2.<domain> so zones still work immediately; the domain
            // owner only needs to add glue records at the registrar.
            $nameservers = array_values(array_map(
                fn (string $ns): string => $this->canonicalHost($ns, $name),
                ['ns1.'.$name, 'ns2.'.$name],
            ));
        }

        $response = $this->request()->post($this->basePath('/zones'), [
            'name' => $name,
            'kind' => 'Native',
            'nameservers' => $nameservers,
        ]);

        $this->throwIfFailed($response, 'Could not create DNS zone');
    }

    public function deleteZone(string $zone): void
    {
        $response = $this->request()->delete($this->basePath('/zones/'.rawurlencode($this->fqdn($zone))));

        $this->throwIfFailed($response, 'Could not delete DNS zone');
    }

    public function addRecord(
        string $zone,
        string $name,
        string $type,
        string $content,
        int $ttl = 3600,
        ?int $priority = null,
    ): void {
        $zone = $this->normalizeZoneName($zone);
        $type = strtoupper(trim($type));
        $fqdn = $this->normalizeRecordName($zone, $name);
        $ttl = $this->normalizeTtl($ttl);
        $content = $this->normalizeContent($zone, $type, $content, $priority);

        $data = $this->zone($zone);
        $rrsets = $this->indexRrsets($data);
        $key = $fqdn.'|'.$type;

        if ($type === 'CNAME' && $this->hasConflictingRecords($rrsets, $fqdn, $type)) {
            throw new RuntimeException('A CNAME cannot coexist with other records at '.rtrim($fqdn, '.').'.');
        }

        if ($type !== 'CNAME') {
            $aliasKey = $fqdn.'|CNAME';

            if (isset($rrsets[$aliasKey]) && $aliasKey !== $key) {
                throw new RuntimeException('A CNAME already exists at '.rtrim($fqdn, '.').'; remove it before adding other records.');
            }
        }

        $existing = $rrsets[$key] ?? ['name' => $fqdn, 'type' => $type, 'ttl' => $ttl, 'records' => []];
        $records = $this->withoutRecord($existing['records'] ?? [], $content);
        $records[] = ['content' => $content, 'disabled' => false];

        $this->patch($zone, [[
            'name' => $fqdn,
            'type' => $type,
            'ttl' => $ttl,
            'changetype' => 'REPLACE',
            'records' => $records,
        ]]);
    }

    public function updateRecord(
        string $zone,
        string $oldName,
        string $oldType,
        string $oldContent,
        string $newName,
        string $newType,
        string $newContent,
        int $newTtl = 3600,
        ?int $newPriority = null,
    ): void {
        $zone = $this->normalizeZoneName($zone);
        $newType = strtoupper(trim($newType));
        $newFqdn = $this->normalizeRecordName($zone, $newName);
        $newTtl = $this->normalizeTtl($newTtl);
        $normalizedNew = $this->normalizeContent($zone, $newType, $newContent, $newPriority);

        $oldFqdn = $this->normalizeRecordName($zone, $oldName);
        $oldType = strtoupper(trim($oldType));

        $data = $this->zone($zone);
        $rrsets = $this->indexRrsets($data);
        $oldKey = $oldFqdn.'|'.$oldType;
        $newKey = $newFqdn.'|'.$newType;

        if (! isset($rrsets[$oldKey])) {
            throw new RuntimeException('The record being edited no longer exists; reload the zone.');
        }

        $oldRecords = $rrsets[$oldKey]['records'] ?? [];
        $remaining = array_values(array_filter(
            $oldRecords,
            fn (array $record): bool => (string) ($record['content'] ?? '') !== $oldContent,
        ));

        if ($newType === 'CNAME') {
            foreach ($rrsets as $key => $rrset) {
                if ($key === $oldKey || $key === $newKey) {
                    continue;
                }

                if (($rrset['name'] ?? '') === $newFqdn) {
                    throw new RuntimeException('A CNAME cannot coexist with other records at '.rtrim($newFqdn, '.').'.');
                }
            }
        } elseif (isset($rrsets[$newFqdn.'|CNAME']) && $newFqdn.'|CNAME' !== $oldKey) {
            throw new RuntimeException('A CNAME already exists at '.rtrim($newFqdn, '.').'; remove it before adding other records.');
        }

        $newRecords = $oldKey === $newKey
            ? $remaining
            : ($rrsets[$newKey]['records'] ?? []);

        $newRecords = $this->withoutRecord($newRecords, $normalizedNew);
        $newRecords[] = ['content' => $normalizedNew, 'disabled' => false];

        $changes = [];

        if ($oldKey !== $newKey) {
            $changes[] = $remaining === []
                ? ['name' => $oldFqdn, 'type' => $oldType, 'changetype' => 'DELETE']
                : [
                    'name' => $oldFqdn,
                    'type' => $oldType,
                    'ttl' => (int) ($rrsets[$oldKey]['ttl'] ?? 3600),
                    'changetype' => 'REPLACE',
                    'records' => $remaining,
                ];
        }

        $changes[] = [
            'name' => $newFqdn,
            'type' => $newType,
            'ttl' => $newTtl,
            'changetype' => 'REPLACE',
            'records' => $newRecords,
        ];

        $this->patch($zone, $changes);
    }

    public function deleteRecord(string $zone, string $name, string $type, string $content): void
    {
        $zone = $this->normalizeZoneName($zone);
        $type = strtoupper(trim($type));
        $fqdn = $this->normalizeRecordName($zone, $name);

        $data = $this->zone($zone);
        $rrsets = $this->indexRrsets($data);
        $key = $fqdn.'|'.$type;

        if (! isset($rrsets[$key])) {
            throw new RuntimeException('The record no longer exists; reload the zone.');
        }

        $remaining = array_values(array_filter(
            $rrsets[$key]['records'] ?? [],
            fn (array $record): bool => (string) ($record['content'] ?? '') !== $content,
        ));

        $change = $remaining === []
            ? ['name' => $fqdn, 'type' => $type, 'changetype' => 'DELETE']
            : [
                'name' => $fqdn,
                'type' => $type,
                'ttl' => (int) ($rrsets[$key]['ttl'] ?? 3600),
                'changetype' => 'REPLACE',
                'records' => $remaining,
            ];

        $this->patch($zone, [$change]);
    }

    public function normalizeZoneName(string $name): string
    {
        $name = rtrim(strtolower(trim($name)), '.');

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $name) !== 1) {
            throw new RuntimeException("Invalid domain name: {$name}");
        }

        return $name.'.';
    }

    public function normalizeRecordName(string $zone, string $name): string
    {
        $zone = $this->normalizeZoneName($zone);
        $zoneBare = rtrim($zone, '.');
        $name = strtolower(trim($name));

        if ($name === '' || $name === '@') {
            return $zone;
        }

        if (str_ends_with($name, '.')) {
            $candidate = $name;
        } elseif ($name === $zoneBare || str_ends_with($name, '.'.$zoneBare)) {
            $candidate = $name.'.';
        } else {
            $candidate = $name.'.'.$zone;
        }

        if ($candidate !== $zone && ! str_ends_with($candidate, '.'.$zone)) {
            throw new RuntimeException('Record name must be inside the zone '.$zoneBare.'.');
        }

        if (preg_match('/^(\*\.)?([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z0-9-]+\.$/', $candidate) !== 1) {
            throw new RuntimeException("Invalid record name: {$name}");
        }

        return $candidate;
    }

    public function normalizeContent(string $zone, string $type, string $content, ?int $priority = null): string
    {
        $content = trim($content);

        if ($content === '') {
            throw new RuntimeException('Record content cannot be empty.');
        }

        return match ($type) {
            'A' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                ? $content
                : throw new RuntimeException("Invalid IPv4 address: {$content}"),
            'AAAA' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                ? $content
                : throw new RuntimeException("Invalid IPv6 address: {$content}"),
            'CNAME', 'NS', 'PTR', 'ALIAS', 'DNAME' => $this->canonicalHost($content, $zone),
            'MX' => $this->normalizeMx($zone, $content, $priority),
            'TXT', 'SPF' => $this->normalizeTxt($content),
            'SRV' => $this->normalizeSrv($zone, $content),
            'CAA' => $this->normalizeCaa($content),
            'DS' => $this->normalizeDs($content),
            'HINFO' => $this->normalizeHinfo($content),
            'LOC' => $this->normalizeLoc($content),
            'NAPTR' => $this->normalizeNaptr($content),
            'RP' => $this->normalizeRp($content),
            'SSHFP' => $this->normalizeSshfp($content),
            'TLSA' => $this->normalizeTlsa($content),
            default => throw new RuntimeException("Unsupported record type: {$type}"),
        };
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function indexRrsets(array $zone): array
    {
        $index = [];

        foreach ((array) ($zone['rrsets'] ?? []) as $rrset) {
            if (! is_array($rrset)) {
                continue;
            }

            $key = (string) ($rrset['name'] ?? '').'|'.strtoupper((string) ($rrset['type'] ?? ''));
            $index[$key] = $rrset;
        }

        return $index;
    }

    private function hasConflictingRecords(array $rrsets, string $fqdn, string $type): bool
    {
        foreach ($rrsets as $key => $rrset) {
            if (($rrset['name'] ?? '') !== $fqdn) {
                continue;
            }

            if (($rrset['type'] ?? '') === $type) {
                continue;
            }

            if (($rrset['type'] ?? '') === 'SOA' || ($rrset['type'] ?? '') === 'NS') {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private function withoutRecord(array $records, string $content): array
    {
        return array_values(array_filter(
            $records,
            fn (array $record): bool => (string) ($record['content'] ?? '') !== $content,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rrsets
     */
    private function patch(string $zone, array $rrsets): void
    {
        $response = $this->request()->patch(
            $this->basePath('/zones/'.rawurlencode($this->fqdn($zone))),
            ['rrsets' => $rrsets],
        );

        $this->throwIfFailed($response, 'PowerDNS rejected the record change');
    }

    private function normalizeTtl(int $ttl): int
    {
        if ($ttl < 60 || $ttl > 86400) {
            throw new RuntimeException('TTL must be between 60 and 86400 seconds.');
        }

        return $ttl;
    }

    private function canonicalHost(string $host, string $zone): string
    {
        $host = strtolower(trim($host));

        if ($host === '') {
            throw new RuntimeException('Hostname cannot be empty.');
        }

        if (str_ends_with($host, '.')) {
            return $host;
        }

        if (str_contains($host, '.')) {
            return $host.'.';
        }

        return $host.'.'.$this->normalizeZoneName($zone);
    }

    private function normalizeMx(string $zone, string $content, ?int $priority): string
    {
        if (preg_match('/^(\d{1,5})\s+(\S+)$/', $content, $matches) === 1) {
            $priority = (int) $matches[1];
            $content = $matches[2];
        }

        $priority = $priority ?? 10;

        if ($priority < 0 || $priority > 65535) {
            throw new RuntimeException('MX priority must be between 0 and 65535.');
        }

        return $priority.' '.$this->canonicalHost($content, $zone);
    }

    private function normalizeTxt(string $content): string
    {
        if (strlen($content) >= 2 && str_starts_with($content, '"') && str_ends_with($content, '"')) {
            return $content;
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $content).'"';
    }

    private function normalizeSrv(string $zone, string $content): string
    {
        $parts = preg_split('/\s+/', $content) ?: [];

        if (count($parts) !== 4) {
            throw new RuntimeException('SRV content must be "priority weight port target", e.g. 10 5 443 service.example.com.');
        }

        foreach (array_slice($parts, 0, 3) as $number) {
            if (! ctype_digit((string) $number)) {
                throw new RuntimeException('SRV priority, weight and port must be numbers.');
            }
        }

        $parts[3] = $this->canonicalHost((string) $parts[3], $zone);

        return implode(' ', $parts);
    }

    private function normalizeCaa(string $content): string
    {
        if (preg_match('/^(\d{1,3})\s+([a-z0-9]+)\s+"([^"]+)"$/i', $content) !== 1) {
            throw new RuntimeException('CAA content must look like 0 issue "letsencrypt.org".');
        }

        return $content;
    }

    private function normalizeDs(string $content): string
    {
        if (preg_match('/^\d{1,5}\s+\d{1,3}\s+\d{1,3}\s+[0-9a-fA-F]+$/', $content) !== 1) {
            throw new RuntimeException('DS content must be "keytag algorithm digesttype digest", e.g. 12345 8 2 ABCDEF...');
        }

        return $content;
    }

    private function normalizeHinfo(string $content): string
    {
        if (preg_match('/^"[^"]+"\s+"[^"]+"$/', $content) !== 1) {
            throw new RuntimeException('HINFO content must be two quoted strings, e.g. "x86_64" "Linux".');
        }

        return $content;
    }

    private function normalizeLoc(string $content): string
    {
        if (preg_match('/^\d{1,2}\s+\d{1,2}\s+\d{1,2}(\.\d+)?\s+[NS]\s+\d{1,3}\s+\d{1,2}\s+\d{1,2}(\.\d+)?\s+[EW]\s+-?\d{1,6}(\.\d+)?m(\s+.*)?$/', $content) !== 1) {
            throw new RuntimeException('LOC content must look like 52 22 23.000 N 4 53 32.000 E -2.00m.');
        }

        return $content;
    }

    private function normalizeNaptr(string $content): string
    {
        if (preg_match('/^\d{1,5}\s+\d{1,5}\s+"[^"]*"\s+"[^"]*"\s+"[^"]*"\s+\S+$/', $content) !== 1) {
            throw new RuntimeException('NAPTR content must be order preference "flags" "services" "regexp" replacement.');
        }

        return $content;
    }

    private function normalizeRp(string $content): string
    {
        $parts = preg_split('/\s+/', $content) ?: [];

        if (count($parts) !== 2) {
            throw new RuntimeException('RP content must be two hostnames (mailbox and TXT record).');
        }

        return $parts[0].' '.$parts[1];
    }

    private function normalizeSshfp(string $content): string
    {
        if (preg_match('/^[0-4]\s+[0-2]\s+[0-9a-fA-F]+$/', $content) !== 1) {
            throw new RuntimeException('SSHFP content must be algorithm fingerprint-type fingerprint.');
        }

        return $content;
    }

    private function normalizeTlsa(string $content): string
    {
        if (preg_match('/^[0-3]\s+[0-2]\s+[0-2]\s+[0-9a-fA-F]+$/', $content) !== 1) {
            throw new RuntimeException('TLSA content must be usage selector matching-type certificate-association-data.');
        }

        return $content;
    }

    private function fqdn(string $zone): string
    {
        return str_ends_with($zone, '.') ? $zone : $zone.'.';
    }

    private function basePath(string $path): string
    {
        $server = rawurlencode((string) config('panel.pdns_server_id', 'localhost'));

        return rtrim((string) config('panel.pdns_api_url'), '/').'/api/v1/servers/'.$server.$path;
    }

    private function request(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('PowerDNS is not connected yet. Run deploy/install.sh on the server or open Setup → PowerDNS to connect it automatically.');
        }

        return Http::timeout(10)
            ->acceptJson()
            ->withHeaders(['X-API-Key' => (string) config('panel.pdns_api_key')]);
    }

    private function throwIfFailed(Response $response, string $fallback = 'PowerDNS request failed'): void
    {
        if ($response->successful()) {
            return;
        }

        $message = $response->json('error') ?? $response->json('message');

        if (! is_string($message) || $message === '') {
            $message = trim($response->body()) !== '' ? mb_substr(trim($response->body()), 0, 300) : $fallback;
        }

        throw new RuntimeException($message.' (HTTP '.$response->status().')');
    }
}
