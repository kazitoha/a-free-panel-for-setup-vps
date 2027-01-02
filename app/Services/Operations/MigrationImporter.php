<?php

namespace App\Services\Operations;

use App\Models\Domain;
use App\Services\Dns\DnsManager;
use App\Services\Dns\DnsZoneCodec;
use App\Services\Dns\PowerDnsClient;
use App\Services\Domains\DomainProvisioner;
use App\Services\Support\ActivityLogger;
use RuntimeException;
use Throwable;

/**
 * Import domains and DNS zones from CSV, BIND-style zone text and ISPConfig
 * SQL dumps. Imported domains are created inactive so nothing changes in
 * Caddy until an admin reviews and activates them.
 */
class MigrationImporter
{
    public function __construct(
        private PowerDnsClient $powerDns,
        private DnsManager $dns,
        private DomainProvisioner $provisioner,
        private ActivityLogger $activity,
    ) {}

    /**
     * @return array{imported: int, skipped: int, errors: list<string>}
     */
    public function importCsv(string $csv, string $actor): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($lines as $index => $line) {
            if ($index === 0 && preg_match('/^\s*domain\s*,/i', $line) === 1) {
                continue;
            }

            if (trim($line) === '') {
                continue;
            }

            $columns = array_map('trim', str_getcsv($line));
            $domainName = strtolower((string) ($columns[0] ?? ''));

            if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domainName) !== 1) {
                $errors[] = 'Line '.($index + 1).": invalid domain '{$domainName}'.";
                $skipped++;

                continue;
            }

            if (Domain::query()->where('domain', $domainName)->exists()) {
                $skipped++;

                continue;
            }

            $type = strtolower((string) ($columns[1] ?? Domain::TYPE_STATIC));
            $type = array_key_exists($type, Domain::types()) ? $type : Domain::TYPE_STATIC;
            $documentRoot = trim((string) ($columns[2] ?? ''));
            $phpVersion = trim((string) ($columns[3] ?? ''));
            $isActive = in_array(strtolower((string) ($columns[4] ?? '0')), ['1', 'true', 'yes', 'y'], true);

            if ($documentRoot !== '' && ! Domain::isValidDocumentRoot($documentRoot)) {
                $errors[] = 'Line '.($index + 1).": document root '{$documentRoot}' is outside ".implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'.';
                $skipped++;

                continue;
            }

            try {
                Domain::query()->create([
                    'domain' => $domainName,
                    'type' => $type,
                    'document_root' => $type === Domain::TYPE_PROXY ? null : ($documentRoot !== '' ? '/'.trim($documentRoot, '/') : null),
                    'php_version' => in_array($type, [Domain::TYPE_LARAVEL, Domain::TYPE_PHP], true) && $phpVersion !== '' ? $phpVersion : null,
                    'is_active' => $isActive,
                    'dns_provider' => Domain::DNS_PROVIDER_LOCAL,
                    'notes' => 'Imported from CSV migration.',
                ]);
                $imported++;
            } catch (Throwable $exception) {
                $errors[] = 'Line '.($index + 1).': '.$exception->getMessage();
                $skipped++;
            }
        }

        $this->activity->log('migration.csv', "Imported {$imported} domains from CSV", ['imported' => $imported, 'skipped' => $skipped], actor: $actor);

        return ['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * @return array{created: int, existing: int, errors: list<string>}
     */
    public function importZone(string $domainName, string $zoneText, string $actor): array
    {
        $domainName = strtolower(trim($domainName, '.'));

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domainName) !== 1) {
            throw new RuntimeException('Enter a valid domain name.');
        }

        $domain = Domain::query()->firstOrCreate(
            ['domain' => $domainName],
            [
                'type' => Domain::TYPE_STATIC,
                'is_active' => false,
                'dns_provider' => Domain::DNS_PROVIDER_LOCAL,
                'dns_zone' => $domainName,
                'notes' => 'Imported during DNS migration.',
            ],
        );

        if (! $this->dns->configured($domain)) {
            throw new RuntimeException('PowerDNS is not connected.');
        }

        $zone = $this->dns->zone($domain);

        if ($this->powerDns->findZone($zone) === null) {
            $this->powerDns->createZone($zone);
        }

        $records = app(DnsZoneCodec::class)->parse($zoneText, $zone);
        $created = 0;
        $existing = 0;
        $errors = [];

        foreach ($records as $record) {
            try {
                $status = $this->dns->ensureRecord($domain, $record['name'], $record['type'], $record['content'], $record['ttl'], $record['priority']);
                $status === 'created' ? $created++ : $existing++;
            } catch (Throwable $exception) {
                $errors[] = "{$record['name']} {$record['type']}: ".$exception->getMessage();
            }
        }

        $this->activity->log('migration.zone', "Imported DNS zone {$zone}: {$created} created", [
            'zone' => $zone,
            'created' => $created,
            'existing' => $existing,
            'errors' => count($errors),
        ], subject: $domain, actor: $actor);

        return ['created' => $created, 'existing' => $existing, 'errors' => $errors];
    }

    /**
     * Import domains and DNS zones from an ISPConfig SQL dump.
     *
     * @return array{domains_imported: int, domains_skipped: int, records_created: int, errors: list<string>}
     */
    public function importIspConfigSql(string $sql, string $actor): array
    {
        $parsed = $this->extractIspConfig($sql);
        $domainsImported = 0;
        $domainsSkipped = 0;
        $recordsCreated = 0;
        $errors = [];

        foreach ($parsed['domains'] as $row) {
            $domainName = strtolower(trim((string) ($row['domain'] ?? ''), " .\t"));

            if ($domainName === '' || preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domainName) !== 1) {
                $domainsSkipped++;

                continue;
            }

            if (str_starts_with($domainName, '*')) {
                $domainsSkipped++;

                continue;
            }

            if (Domain::query()->where('domain', $domainName)->exists()) {
                $domainsSkipped++;

                continue;
            }

            $docRoot = trim((string) ($row['document_root'] ?? ''));
            $php = strtolower((string) ($row['php'] ?? ''));
            $type = $php !== '' && $php !== 'no' ? Domain::TYPE_PHP : Domain::TYPE_STATIC;
            $phpVersion = trim((string) ($row['php_fpm_version'] ?? '')) ?: null;

            if (($row['redirect_path'] ?? '') !== '' || ($row['proxy_directives'] ?? '') !== '') {
                $type = Domain::TYPE_STATIC;
            }

            try {
                Domain::query()->create([
                    'domain' => $domainName,
                    'type' => $type,
                    'document_root' => $docRoot !== '' && Domain::isValidDocumentRoot($docRoot) ? $docRoot : null,
                    'php_version' => $type === Domain::TYPE_PHP ? $phpVersion : null,
                    'is_active' => false,
                    'dns_provider' => Domain::DNS_PROVIDER_LOCAL,
                    'notes' => 'Imported from ISPConfig SQL dump (inactive).',
                ]);
                $domainsImported++;
            } catch (Throwable $exception) {
                $errors[] = "Domain {$domainName}: ".$exception->getMessage();
                $domainsSkipped++;
            }
        }

        if ($this->powerDns->configured()) {
            $zonesById = [];

            foreach ($parsed['soa'] as $soa) {
                $origin = strtolower(trim((string) ($soa['origin'] ?? ''), ' .'));
                $id = (string) ($soa['id'] ?? '');

                if ($id !== '' && $origin !== '') {
                    $zonesById[$id] = $origin;
                }
            }

            foreach ($parsed['rr'] as $record) {
                $zoneId = (string) ($record['zone'] ?? '');
                $origin = $zonesById[$zoneId] ?? null;

                if ($origin === null) {
                    continue;
                }

                $type = strtoupper(trim((string) ($record['type'] ?? '')));

                if ($type === 'SOA' || $type === 'NS') {
                    continue;
                }

                if (! $this->powerDns->configured()) {
                    break;
                }

                try {
                    $domain = Domain::query()->firstOrCreate(
                        ['domain' => $origin],
                        [
                            'type' => Domain::TYPE_STATIC,
                            'is_active' => false,
                            'dns_provider' => Domain::DNS_PROVIDER_LOCAL,
                            'dns_zone' => $origin,
                            'notes' => 'Imported from ISPConfig SQL dump (inactive).',
                        ],
                    );

                    if ($domain->dns_zone === null) {
                        $domain->forceFill(['dns_zone' => $origin])->saveQuietly();
                    }

                    $zone = $this->dns->zone($domain);

                    if ($this->powerDns->findZone($zone) === null) {
                        $this->powerDns->createZone($zone);
                    }

                    $name = trim((string) ($record['name'] ?? ''));
                    $content = (string) ($record['data'] ?? '');
                    $priority = trim((string) ($record['aux'] ?? ''));
                    $priority = $priority !== '' && ctype_digit($priority) ? (int) $priority : null;
                    $ttl = (int) (($record['ttl'] ?? '') !== '' ? $record['ttl'] : 3600);

                    if ($type === 'TXT' && $name === '' && trim($content) === '') {
                        continue;
                    }

                    $this->dns->ensureRecord($domain, $name !== '' ? $name : '@', $type, $content, $ttl, $priority);
                    $recordsCreated++;
                } catch (Throwable $exception) {
                    $errors[] = "{$origin} {$type}: ".$exception->getMessage();
                }
            }
        } else {
            $errors[] = 'PowerDNS is not connected; DNS records were skipped.';
        }

        $this->activity->log('migration.ispconfig', "Imported ISPConfig dump: {$domainsImported} domains, {$recordsCreated} DNS records", [
            'domains_imported' => $domainsImported,
            'domains_skipped' => $domainsSkipped,
            'records_created' => $recordsCreated,
            'errors' => count($errors),
        ], actor: $actor);

        return [
            'domains_imported' => $domainsImported,
            'domains_skipped' => $domainsSkipped,
            'records_created' => $recordsCreated,
            'errors' => $errors,
        ];
    }

    /**
     * Extract web_domain, dns_soa and dns_rr rows from an ISPConfig SQL dump.
     *
     * @return array{domains: list<array<string, string|null>>, soa: list<array<string, string|null>>, rr: list<array<string, string|null>>}
     */
    public function extractIspConfig(string $sql): array
    {
        $result = ['domains' => [], 'soa' => [], 'rr' => []];

        if (preg_match_all('/INSERT\s+INTO\s+`?(web_domain|dns_soa|dns_rr)`?\s*\(([^)]+)\)\s*VALUES\s*/i', $sql, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $result;
        }

        foreach ($matches[0] as $index => $match) {
            $table = strtolower($matches[1][$index][0]);
            $columnList = $matches[2][$index][0];
            $columns = array_map(fn (string $column): string => trim($column, " `\t\n\r"), explode(',', $columnList));
            $offset = $match[1] + strlen($match[0]);
            $rows = $this->parseSqlTuples($sql, $offset);

            $key = match ($table) {
                'web_domain' => 'domains',
                'dns_soa' => 'soa',
                'dns_rr' => 'rr',
                default => null,
            };

            if ($key === null) {
                continue;
            }

            foreach ($rows as $values) {
                $assoc = [];

                foreach ($columns as $position => $column) {
                    $assoc[$column] = $values[$position] ?? null;
                }

                $result[$key][] = $assoc;
            }
        }

        return $result;
    }

    /**
     * @return list<list<string|null>>
     */
    private function parseSqlTuples(string $sql, int $offset): array
    {
        $length = strlen($sql);
        $rows = [];
        $position = $offset;

        while ($position < $length) {
            while ($position < $length && in_array($sql[$position], [' ', "\n", "\r", "\t", ','], true)) {
                $position++;
            }

            if ($position >= $length || $sql[$position] !== '(') {
                break;
            }

            $position++;
            $row = [];
            $value = '';
            $inString = false;
            $isNull = false;
            $hasValue = false;

            while ($position < $length) {
                $char = $sql[$position];

                if ($inString) {
                    if ($char === '\\' && $position + 1 < $length) {
                        $next = $sql[$position + 1];
                        $value .= match ($next) {
                            'n' => "\n",
                            'r' => "\r",
                            't' => "\t",
                            default => $next,
                        };
                        $position += 2;

                        continue;
                    }

                    if ($char === "'") {
                        if (($sql[$position + 1] ?? '') === "'") {
                            $value .= "'";
                            $position += 2;

                            continue;
                        }

                        $inString = false;
                        $position++;

                        continue;
                    }

                    $value .= $char;
                    $position++;

                    continue;
                }

                if (! $hasValue && in_array($char, [' ', "\t", "\n", "\r"], true)) {
                    $position++;

                    continue;
                }

                if ($char === "'") {
                    $inString = true;
                    $hasValue = true;
                    $value = '';
                    $position++;

                    continue;
                }

                if ($char === ',' || $char === ')') {
                    $trimmed = trim($value);
                    $row[] = $isNull ? null : ($hasValue ? $value : $trimmed);
                    $value = '';
                    $isNull = false;
                    $hasValue = false;
                    $position++;

                    if ($char === ')') {
                        break;
                    }

                    continue;
                }

                if (! $hasValue && strncasecmp(substr($sql, $position, 4), 'NULL', 4) === 0
                    && in_array($sql[$position + 4] ?? '', [',', ')', ' ', "\n", "\r"], true)) {
                    $isNull = true;
                    $position += 4;

                    continue;
                }

                $value .= $char;
                $position++;
            }

            if ($row !== []) {
                $rows[] = $row;
            }

            while ($position < $length && in_array($sql[$position], [' ', "\n", "\r", "\t", ','], true)) {
                $position++;
            }

            if ($position >= $length || $sql[$position] === ';') {
                break;
            }

            if ($sql[$position] !== '(') {
                break;
            }
        }

        return $rows;
    }
}
