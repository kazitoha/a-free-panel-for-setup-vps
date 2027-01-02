<?php

namespace App\Services\Monitoring;

class NetworkDiagnostics
{
    /**
     * @var list<string>
     */
    private const BLACKLISTS = [
        'zen.spamhaus.org',
        'bl.spamcop.net',
        'dnsbl.sorbs.net',
        'b.barracudacentral.org',
    ];

    /**
     * Check a domain or IPv4 address against common DNS blocklists.
     *
     * @return array{target: string, lookup: string, listed: int, results: list<array{zone: string, listed: bool, answers: list<string>}>}
     */
    public function blacklist(string $target): array
    {
        $target = strtolower(trim($target));

        if (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $reversed = implode('.', array_reverse(explode('.', $target)));
            $lookup = $reversed;
        } elseif (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $target) === 1) {
            $lookup = $target;
        } else {
            throw new \RuntimeException('Enter a valid domain name or IPv4 address.');
        }

        $results = [];
        $listed = 0;

        foreach (self::BLACKLISTS as $zone) {
            $query = $lookup.'.'.$zone;
            $answers = [];

            if (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $records = @dns_get_record($query, DNS_A) ?: [];

                foreach ($records as $record) {
                    if (isset($record['ip'])) {
                        $answers[] = (string) $record['ip'];
                    }
                }
            } else {
                $records = @dns_get_record($query, DNS_TXT | DNS_A) ?: [];

                foreach ($records as $record) {
                    if (isset($record['txt'])) {
                        $answers[] = (string) $record['txt'];
                    } elseif (isset($record['ip'])) {
                        $answers[] = (string) $record['ip'];
                    }
                }
            }

            $isListed = $answers !== [];

            if ($isListed) {
                $listed++;
            }

            $results[] = ['zone' => $zone, 'listed' => $isListed, 'answers' => $answers];
        }

        return ['target' => $target, 'lookup' => $lookup, 'listed' => $listed, 'results' => $results];
    }

    /**
     * @return array{host: string, port: int, open: bool, latency_ms: int, error: ?string}
     */
    public function port(string $host, int $port): array
    {
        $host = trim($host);

        if (filter_var($host, FILTER_VALIDATE_IP) === false
            && preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', strtolower($host)) !== 1) {
            throw new \RuntimeException('Enter a valid hostname or IP address.');
        }

        if ($port < 1 || $port > 65535) {
            throw new \RuntimeException('Port must be between 1 and 65535.');
        }

        $started = microtime(true);
        $errno = 0;
        $errstr = '';
        $connection = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5, STREAM_CLIENT_CONNECT);
        $latency = (int) round((microtime(true) - $started) * 1000);

        if ($connection === false) {
            return ['host' => $host, 'port' => $port, 'open' => false, 'latency_ms' => $latency, 'error' => $errstr !== '' ? $errstr : 'Connection failed'];
        }

        fclose($connection);

        return ['host' => $host, 'port' => $port, 'open' => true, 'latency_ms' => $latency, 'error' => null];
    }

    /**
     * Connect to an SMTP, SMTPS or IMAP(S) endpoint and read its banner.
     *
     * @return array{protocol: string, host: string, port: int, ok: bool, latency_ms: int, banner: ?string, error: ?string}
     */
    public function mailBanner(string $protocol, string $host, int $port): array
    {
        $protocol = strtolower(trim($protocol));
        $host = trim($host);

        if (! in_array($protocol, ['smtp', 'imaps', 'imap'], true)) {
            throw new \RuntimeException('Protocol must be smtp, imap or imaps.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false
            && preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', strtolower($host)) !== 1) {
            throw new \RuntimeException('Enter a valid hostname or IP address.');
        }

        if ($port < 1 || $port > 65535) {
            throw new \RuntimeException('Port must be between 1 and 65535.');
        }

        $scheme = match (true) {
            $protocol === 'smtp' => 'tcp',
            default => 'ssl',
        };

        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $started = microtime(true);
        $errno = 0;
        $errstr = '';
        $client = @stream_socket_client("{$scheme}://{$host}:{$port}", $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $context);
        $latency = (int) round((microtime(true) - $started) * 1000);

        if ($client === false) {
            return ['protocol' => $protocol, 'host' => $host, 'port' => $port, 'ok' => false, 'latency_ms' => $latency, 'banner' => null, 'error' => $errstr !== '' ? $errstr : 'Connection failed'];
        }

        stream_set_timeout($client, 5);
        $banner = fgets($client, 512);
        fclose($client);

        return [
            'protocol' => $protocol,
            'host' => $host,
            'port' => $port,
            'ok' => $banner !== false && trim($banner) !== '',
            'latency_ms' => $latency,
            'banner' => $banner !== false ? trim($banner) : null,
            'error' => $banner === false ? 'Connected but no banner was received.' : null,
        ];
    }
}
