<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SiteChecker
{
    /**
     * @return array{code:int, ms:int, error:?string, ssl:?Carbon}
     */
    public function check(string $url): array
    {
        $started = microtime(true);
        $code = 0;
        $error = null;

        try {
            $response = Http::withOptions(['verify' => true])
                ->timeout(12)
                ->connectTimeout(6)
                ->get($url);
            $code = $response->status();
        } catch (\Throwable $e) {
            $error = Str::limit($e->getMessage(), 500);
        }

        return [
            'code' => $code,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => $error,
            'ssl' => $this->sslExpiry($url),
        ];
    }

    private function sslExpiry(string $url): ?Carbon
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! $host) {
            return null;
        }

        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);

        $client = @stream_socket_client(
            "ssl://{$host}:443",
            $errno,
            $errstr,
            10,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (! $client) {
            return null;
        }

        $params = stream_context_get_params($client);
        fclose($client);

        $cert = $params['options']['ssl']['peer_certificate'] ?? null;

        if (! $cert) {
            return null;
        }

        $info = openssl_x509_parse($cert);

        return isset($info['validTo_time_t'])
            ? Carbon::createFromTimestamp($info['validTo_time_t'])
            : null;
    }
}
