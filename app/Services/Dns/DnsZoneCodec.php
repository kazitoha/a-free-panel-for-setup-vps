<?php

namespace App\Services\Dns;

use RuntimeException;

/**
 * Export and import simple line-based DNS zones.
 *
 * Each line is: name TYPE ttl content (MX priority may be part of the content).
 * TXT content is quoted automatically by the provider.
 */
class DnsZoneCodec
{
    /**
     * @param  list<array{name: string, type: string, ttl: int, content: string, disabled?: bool}>  $records
     */
    public function export(string $zone, array $records): string
    {
        $zone = rtrim(strtolower($zone), '.');
        $lines = [];

        foreach ($records as $record) {
            if (in_array(strtoupper($record['type']), ['SOA', 'NS'], true)) {
                continue;
            }

            $name = rtrim(strtolower((string) $record['name']), '.');
            $relative = $name === $zone ? '@' : (str_ends_with($name, '.'.$zone) ? substr($name, 0, -(strlen($zone) + 1)) : $name);
            $content = (string) $record['content'];

            if (strtoupper($record['type']) === 'TXT') {
                $content = trim($content);
                if (strlen($content) >= 2 && str_starts_with($content, '"') && str_ends_with($content, '"')) {
                    $content = substr($content, 1, -1);
                }
            }

            $lines[] = sprintf('%s %s %d %s', $relative, strtoupper((string) $record['type']), (int) $record['ttl'], $content);
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<array{name: string, type: string, ttl: int, content: string, priority: ?int}>
     */
    public function parse(string $text, string $zone): array
    {
        $zone = rtrim(strtolower($zone), '.');
        $records = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $lineNumber => $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, ';') || str_starts_with($line, '#')) {
                continue;
            }

            $parts = preg_split('/\s+/', $line, 4) ?: [];

            if (count($parts) < 3) {
                throw new RuntimeException('Line '.($lineNumber + 1).' must be: name TYPE ttl content');
            }

            $name = $parts[0];
            $type = strtoupper($parts[1]);
            $ttl = $parts[2];
            $content = $parts[3] ?? null;

            if (! in_array($type, PowerDnsClient::RECORD_TYPES, true)) {
                throw new RuntimeException('Line '.($lineNumber + 1).": unsupported record type {$type}.");
            }

            if (! ctype_digit((string) $ttl)) {
                // Allow omitting TTL: name TYPE content.
                $content = trim($parts[2].' '.($parts[3] ?? ''));
                $ttl = 3600;
            }

            if ($content === null || trim((string) $content) === '') {
                throw new RuntimeException('Line '.($lineNumber + 1).': record content is missing.');
            }

            $content = trim((string) $content);
            $priority = null;

            if ($type === 'MX') {
                if (preg_match('/^(\d{1,5})\s+(\S+)$/', $content, $matches) === 1) {
                    $priority = (int) $matches[1];
                    $content = $matches[2];
                }
            }

            $records[] = [
                'name' => $name,
                'type' => $type,
                'ttl' => (int) $ttl,
                'content' => $content,
                'priority' => $priority,
            ];
        }

        return $records;
    }
}
