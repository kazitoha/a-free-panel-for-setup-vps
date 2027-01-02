<?php

namespace App\Services\Dns;

use App\Models\Domain;
use App\Services\Mail\MailuClient;
use RuntimeException;
use Throwable;

/**
 * One-click DNS record presets (mail provider and mail platform sets).
 */
class DnsPresetManager
{
    public const PRESETS = [
        'mailu' => 'Mailu mail server',
        'google' => 'Google Workspace',
        'microsoft' => 'Microsoft 365',
        'dmarc' => 'DMARC policy (monitor only)',
    ];

    public function __construct(
        private DnsManager $dns,
        private MailuClient $mailu,
    ) {}

    /**
     * @return list<array{name: string, type: string, content: string, priority: ?int, ttl: int}>
     */
    public function records(Domain $domain, string $preset): array
    {
        $ip = trim((string) config('panel.server_ip'));

        return match ($preset) {
            'mailu' => $this->mailuRecords($domain),
            'google' => [
                ['name' => '@', 'type' => 'MX', 'content' => 'smtp.google.com.', 'priority' => 1, 'ttl' => 3600],
                ['name' => '@', 'type' => 'MX', 'content' => 'smtp2.google.com.', 'priority' => 5, 'ttl' => 3600],
                ['name' => '@', 'type' => 'MX', 'content' => 'smtp3.google.com.', 'priority' => 5, 'ttl' => 3600],
                ['name' => '@', 'type' => 'MX', 'content' => 'smtp4.google.com.', 'priority' => 10, 'ttl' => 3600],
                ['name' => '@', 'type' => 'MX', 'content' => 'smtp5.google.com.', 'priority' => 10, 'ttl' => 3600],
                ['name' => '@', 'type' => 'TXT', 'content' => 'v=spf1 include:_spf.google.com ~all', 'priority' => null, 'ttl' => 3600],
            ],
            'microsoft' => [
                ['name' => '@', 'type' => 'MX', 'content' => ''.$domain->domain.'.mail.protection.outlook.com.', 'priority' => 0, 'ttl' => 3600],
                ['name' => '@', 'type' => 'TXT', 'content' => 'v=spf1 include:spf.protection.outlook.com -all', 'priority' => null, 'ttl' => 3600],
                ['name' => 'autodiscover', 'type' => 'CNAME', 'content' => 'autodiscover.outlook.com.', 'priority' => null, 'ttl' => 3600],
            ],
            'dmarc' => [
                ['name' => '_dmarc', 'type' => 'TXT', 'content' => 'v=DMARC1; p=none; rua=mailto:postmaster@'.$domain->domain, 'priority' => null, 'ttl' => 3600],
            ],
            default => throw new RuntimeException("Unknown DNS preset: {$preset}"),
        };
    }

    /**
     * @return array{created: int, existing: int, records: list<string>}
     */
    public function apply(Domain $domain, string $preset): array
    {
        $created = 0;
        $existing = 0;
        $applied = [];

        foreach ($this->records($domain, $preset) as $record) {
            $status = $this->dns->ensureRecord(
                $domain,
                $record['name'],
                $record['type'],
                $record['content'],
                $record['ttl'],
                $record['priority'],
            );

            if ($status === 'created') {
                $created++;
            } else {
                $existing++;
            }

            $applied[] = "{$record['name']} {$record['type']}";
        }

        return ['created' => $created, 'existing' => $existing, 'records' => $applied];
    }

    /**
     * @return list<array{name: string, type: string, content: string, priority: ?int, ttl: int}>
     */
    private function mailuRecords(Domain $domain): array
    {
        $records = [];
        $mailHost = $this->mailHostname($domain);

        if (! $this->mailu->configured()) {
            throw new RuntimeException('Mailu is not connected yet. Connect Mailu first, or add the mail records manually.');
        }

        try {
            $mailDomain = $this->mailu->domain($domain->domain);
        } catch (Throwable $exception) {
            throw new RuntimeException('Add the domain to Mailu first (Mail page) so its DNS records can be read: '.$exception->getMessage());
        }

        $mx = trim((string) ($mailDomain['dns_mx'] ?? ''));
        if ($mx !== '') {
            $priority = 10;
            $host = $mx;

            if (preg_match('/^(\d{1,5})\s+(\S+)$/', $mx, $matches) === 1) {
                $priority = (int) $matches[1];
                $host = $matches[2];
            }

            $records[] = ['name' => '@', 'type' => 'MX', 'content' => $host, 'priority' => $priority, 'ttl' => 3600];
        } elseif ($mailHost !== null) {
            $records[] = ['name' => '@', 'type' => 'MX', 'content' => $mailHost, 'priority' => 10, 'ttl' => 3600];
        }

        $spf = trim((string) ($mailDomain['dns_spf'] ?? ''));
        if ($spf !== '') {
            $records[] = ['name' => '@', 'type' => 'TXT', 'content' => $spf, 'priority' => null, 'ttl' => 3600];
        }

        $dkim = trim((string) ($mailDomain['dns_dkim'] ?? ''));
        if ($dkim !== '') {
            if (preg_match('/^([^\\s]+)\\s+IN\\s+TXT\\s+"?(.+?)"?$/i', $dkim, $matches) === 1) {
                $records[] = ['name' => $matches[1], 'type' => 'TXT', 'content' => trim($matches[2]), 'priority' => null, 'ttl' => 3600];
            } else {
                $records[] = ['name' => 'mail._domainkey', 'type' => 'TXT', 'content' => $dkim, 'priority' => null, 'ttl' => 3600];
            }
        }

        $dmarc = trim((string) ($mailDomain['dns_dmarc'] ?? ''));
        if ($dmarc !== '') {
            $records[] = ['name' => '_dmarc', 'type' => 'TXT', 'content' => $dmarc, 'priority' => null, 'ttl' => 3600];
        }

        if ($records === []) {
            throw new RuntimeException('Mailu returned no DNS records for this domain. Add them manually on the Mail page.');
        }

        return $records;
    }

    private function mailHostname(Domain $domain): ?string
    {
        $url = trim((string) config('panel.mailu_web_url'));
        $host = $url !== '' ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
