<?php

namespace App\Services\Dns;

/**
 * Reads the PowerDNS connection details written by the installer.
 *
 * The installer stores the API URL/key in the panel .env and mirrors them to
 * a shared root-owned file readable by PHP-FPM. When the .env keys are
 * missing (for example after an older install), the panel still connects to
 * PowerDNS automatically instead of asking the admin to copy API keys.
 */
class PowerDnsRuntimeConfig
{
    public const PATH = '/etc/powerdns/panel-api.env';

    /**
     * @return array{api_url: string, api_key: string, server_id: string, default_nameservers: list<string>}
     */
    public static function load(?string $path = null): array
    {
        $values = self::parse($path ?? self::PATH);

        return [
            'api_url' => trim((string) ($values['PDNS_API_URL'] ?? '')),
            'api_key' => trim((string) ($values['PDNS_API_KEY'] ?? '')),
            'server_id' => trim((string) ($values['PDNS_SERVER_ID'] ?? '')),
            'default_nameservers' => array_values(array_filter(
                array_map('trim', explode(',', trim((string) ($values['PDNS_DEFAULT_NAMESERVERS'] ?? '')))),
                static fn (string $nameserver): bool => $nameserver !== '',
            )),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function parse(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return [];
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if (! is_array($lines)) {
            return [];
        }

        $values = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);

            if ($key !== '') {
                $values[$key] = trim($value, " \t\n\r\0\x0B\"'");
            }
        }

        return $values;
    }
}
