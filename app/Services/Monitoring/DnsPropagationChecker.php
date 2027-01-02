<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\Http;
use Throwable;

class DnsPropagationChecker
{
    /**
     * @var array<string, string>
     */
    private const RESOLVERS = [
        'Google' => 'https://dns.google/resolve',
        'Cloudflare' => 'https://cloudflare-dns.com/dns-query',
    ];

    /**
     * @return array{domain: string, type: string, consistent: bool, resolvers: list<array{name: string, ok: bool, records: list<string>, error: ?string}>}
     */
    public function check(string $domain, string $type = 'A'): array
    {
        $domain = strtolower(trim($domain, '.'));
        $type = strtoupper(trim($type));

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domain) !== 1) {
            throw new \RuntimeException('Enter a valid domain name.');
        }

        if (! in_array($type, ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'CAA', 'SRV'], true)) {
            throw new \RuntimeException('Unsupported DNS record type.');
        }

        $results = [];

        foreach (self::RESOLVERS as $name => $url) {
            try {
                $response = Http::timeout(8)
                    ->acceptJson()
                    ->withHeaders(['Accept' => 'application/dns-json'])
                    ->get($url, ['name' => $domain, 'type' => $type]);

                if (! $response->successful()) {
                    throw new \RuntimeException('HTTP '.$response->status());
                }

                $answers = $response->json('Answer');
                $records = [];

                if (is_array($answers)) {
                    foreach ($answers as $answer) {
                        if (is_array($answer) && isset($answer['data'])) {
                            $records[] = (string) $answer['data'];
                        }
                    }
                }

                sort($records);
                $results[] = ['name' => $name, 'ok' => true, 'records' => $records, 'error' => null];
            } catch (Throwable $exception) {
                $results[] = ['name' => $name, 'ok' => false, 'records' => [], 'error' => $exception->getMessage()];
            }
        }

        $successful = array_values(array_filter($results, fn (array $row): bool => $row['ok']));
        $consistent = $successful !== [] && count(array_unique(array_map(
            fn (array $row): string => implode('|', $row['records']),
            $successful,
        ))) === 1;

        return [
            'domain' => $domain,
            'type' => $type,
            'consistent' => $consistent,
            'resolvers' => $results,
        ];
    }
}
