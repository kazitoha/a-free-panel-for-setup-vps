<?php

namespace App\Services\Hosting;

use RuntimeException;

class SslInspector
{
    /**
     * Inspect the certificate currently served for a domain on this server.
     *
     * @return array{reachable: bool, error: ?string, cert: ?array<string, mixed>}
     */
    public function inspectDomain(string $domain, string $host = '127.0.0.1', int $port = 443, int $timeout = 5): array
    {
        $domain = strtolower(trim($domain, '.'));

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domain) !== 1) {
            return ['reachable' => false, 'error' => 'Invalid domain name.', 'cert' => null];
        }

        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'peer_name' => $domain,
                'SNI_enabled' => true,
            ],
        ]);

        $client = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($client === false) {
            return [
                'reachable' => false,
                'error' => $errstr !== '' ? $errstr : 'Could not connect to the local TLS port.',
                'cert' => null,
            ];
        }

        $params = stream_context_get_params($client);
        fclose($client);

        $peer = $params['options']['ssl']['peer_certificate'] ?? null;

        if ($peer === null) {
            return ['reachable' => true, 'error' => 'No certificate was presented.', 'cert' => null];
        }

        $pem = '';

        if (! openssl_x509_export($peer, $pem)) {
            return ['reachable' => true, 'error' => 'Could not export the presented certificate.', 'cert' => null];
        }

        return ['reachable' => true, 'error' => null, 'cert' => $this->parseCertificate($pem)];
    }

    /**
     * @return array{subject: string, issuer: string, valid_from: string, valid_to: string, days_left: int, serial: string, sans: list<string>, pem: string}|null
     */
    public function parseCertificate(string $pem): ?array
    {
        $info = @openssl_x509_parse($pem);

        if (! is_array($info)) {
            return null;
        }

        $validFrom = (int) ($info['validFrom_time_t'] ?? 0);
        $validTo = (int) ($info['validTo_time_t'] ?? 0);
        $sans = [];

        if (is_array($info['extensions']['subjectAltName'] ?? null)) {
            $sans = array_values(array_map('strval', $info['extensions']['subjectAltName']));
        } elseif (is_string($info['extensions']['subjectAltName'] ?? null)) {
            $sans = array_values(array_filter(array_map('trim', explode(',', $info['extensions']['subjectAltName']))));
        }

        return [
            'subject' => $this->dn($info['subject'] ?? []),
            'issuer' => $this->dn($info['issuer'] ?? []),
            'valid_from' => $validFrom > 0 ? date(DATE_ATOM, $validFrom) : '—',
            'valid_to' => $validTo > 0 ? date(DATE_ATOM, $validTo) : '—',
            'days_left' => $validTo > 0 ? (int) floor(($validTo - time()) / 86400) : 0,
            'serial' => (string) ($info['serialNumberHex'] ?? $info['serialNumber'] ?? '—'),
            'sans' => $sans,
            'pem' => $pem,
        ];
    }

    /**
     * Validate that a PEM certificate and private key belong together.
     */
    public function validateKeyPair(string $certPem, string $keyPem): void
    {
        $certPem = trim($certPem);
        $keyPem = trim($keyPem);

        if (! str_contains($certPem, 'BEGIN CERTIFICATE')) {
            throw new RuntimeException('The certificate must be a PEM block starting with BEGIN CERTIFICATE.');
        }

        if (! str_contains($keyPem, 'PRIVATE KEY')) {
            throw new RuntimeException('The private key must be a PEM block starting with BEGIN PRIVATE KEY or BEGIN RSA PRIVATE KEY.');
        }

        if (strlen($certPem) > 65536 || strlen($keyPem) > 65536) {
            throw new RuntimeException('The certificate or key is too large.');
        }

        $cert = @openssl_x509_read($certPem);

        if ($cert === false) {
            throw new RuntimeException('The certificate is not valid PEM.');
        }

        $key = @openssl_pkey_get_private($keyPem);

        if ($key === false) {
            throw new RuntimeException('The private key is not valid PEM.');
        }

        if (@openssl_x509_check_private_key($cert, $key) !== true) {
            throw new RuntimeException('The certificate and private key do not match.');
        }
    }

    /**
     * @param  array<string, mixed>  $dn
     */
    private function dn(array $dn): string
    {
        $parts = [];

        foreach (['CN', 'O', 'OU', 'C'] as $key) {
            if (is_string($dn[$key] ?? null) && trim($dn[$key]) !== '') {
                $parts[] = $key.'='.trim($dn[$key]);
            }
        }

        return $parts === [] ? '—' : implode(', ', $parts);
    }
}
