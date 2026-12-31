<?php

namespace App\Services\Monitoring;

use App\Models\Site;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class SiteChecker
{
    /**
     * Check a stored site according to its monitoring settings.
     *
     * @return array{code:int, ms:int, error:?string, ssl:?Carbon, ok:bool}
     */
    public function checkSite(Site $site): array
    {
        return $site->isTcpCheck()
            ? $this->checkTcp($site)
            : $this->checkHttp($site);
    }

    /**
     * Backwards-compatible simple HTTP check for a raw URL.
     *
     * @return array{code:int, ms:int, error:?string, ssl:?Carbon, ok:bool}
     */
    public function check(string $url): array
    {
        return $this->checkHttp(new Site(['url' => $url]));
    }

    /**
     * @return array{code:int, ms:int, error:?string, ssl:?Carbon, ok:bool}
     */
    private function checkHttp(Site $site): array
    {
        $started = microtime(true);
        $code = 0;
        $error = null;
        $body = '';
        $ok = false;

        try {
            $request = Http::withOptions(['verify' => true])
                ->timeout(12)
                ->connectTimeout(6)
                ->withHeaders($this->headers($site));

            $method = strtoupper((string) ($site->method ?: 'GET'));
            $method = in_array($method, ['GET', 'POST', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true) ? $method : 'GET';

            $response = match ($method) {
                'GET' => $request->get($site->url),
                'HEAD' => $request->head($site->url),
                default => $this->sendWithBody($request, $method, (string) $site->url, $site),
            };

            $code = $response->status();
            $body = $method === 'HEAD' ? '' : $response->body();
            $ok = $this->statusMatches($site, $code);
        } catch (Throwable $e) {
            $error = Str::limit($e->getMessage(), 500);
        }

        if ($ok && $error === null) {
            $keywordError = $this->keywordError($site, $body);

            if ($keywordError !== null) {
                $ok = false;
                $error = $keywordError;
            }
        }

        return [
            'code' => $code,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => $error,
            'ssl' => $this->sslExpiry($site->url),
            'ok' => $ok,
        ];
    }

    private function sendWithBody($request, string $method, string $url, Site $site): Response
    {
        $body = (string) ($site->request_body ?? '');
        $headers = $this->headers($site);
        $contentType = $headers['Content-Type'] ?? $headers['content-type'] ?? 'application/x-www-form-urlencoded';

        return $request->withBody($body, $contentType)->send($method, $url);
    }

    /**
     * @return array{code:int, ms:int, error:?string, ssl:?Carbon, ok:bool}
     */
    private function checkTcp(Site $site): array
    {
        $started = microtime(true);
        $host = $site->resolvedHost();
        $port = $site->resolvedPort();

        if ($host === null || $port === null) {
            return [
                'code' => 0,
                'ms' => 0,
                'error' => 'TCP check needs a host and a port.',
                'ssl' => null,
                'ok' => false,
            ];
        }

        $errno = 0;
        $errstr = '';
        $connection = @stream_socket_client(
            sprintf('tcp://%s:%d', $host, $port),
            $errno,
            $errstr,
            6,
            STREAM_CLIENT_CONNECT,
        );

        if ($connection === false) {
            return [
                'code' => 0,
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => Str::limit("TCP {$host}:{$port} failed: ".($errstr !== '' ? $errstr : 'connection refused'), 500),
                'ssl' => null,
                'ok' => false,
            ];
        }

        fclose($connection);

        $scheme = strtolower((string) parse_url((string) $site->url, PHP_URL_SCHEME));

        return [
            'code' => 200,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => null,
            'ssl' => $scheme === 'https' ? $this->sslExpiry($site->url) : null,
            'ok' => true,
        ];
    }

    private function statusMatches(Site $site, int $code): bool
    {
        if ($site->expected_status !== null && $site->expected_status > 0) {
            return $code === $site->expected_status;
        }

        return $code >= 200 && $code < 400;
    }

    private function keywordError(Site $site, string $body): ?string
    {
        $keyword = trim((string) ($site->keyword ?? ''));

        if ($keyword === '') {
            return null;
        }

        $found = mb_stripos($body, $keyword) !== false;

        if ($site->keyword_absent) {
            return $found ? "Keyword \"{$keyword}\" was found but is marked absent." : null;
        }

        return $found ? null : "Keyword \"{$keyword}\" was not found in the response.";
    }

    /**
     * @return array<string, string>
     */
    private function headers(Site $site): array
    {
        $raw = $site->request_headers;

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw)) {
            return [];
        }

        $headers = [];

        foreach ($raw as $name => $value) {
            if (is_string($name) && trim($name) !== '' && is_scalar($value)) {
                $headers[trim($name)] = trim((string) $value);
            }
        }

        return $headers;
    }

    private function sslExpiry(string $url): ?Carbon
    {
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (! $host || ($scheme !== 'https' && $scheme !== '')) {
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
