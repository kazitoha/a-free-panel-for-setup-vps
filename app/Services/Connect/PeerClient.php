<?php

namespace App\Services\Connect;

use App\Models\ConnectPeer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class PeerClient
{
    public const HEADER_NODE = 'X-Peer-Node';

    public const HEADER_TIMESTAMP = 'X-Peer-Timestamp';

    public const HEADER_SIGNATURE = 'X-Peer-Signature';

    public const HEADER_CONNECT_KEY = 'X-Connect-Key';

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public function handshake(string $baseUrl, string $key, array $node, string $secret): array
    {
        $url = rtrim($baseUrl, '/').'/api/connect/handshake';
        $body = (string) json_encode(['node' => $node, 'secret' => $secret]);

        try {
            $response = Http::acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                ->withHeaders([self::HEADER_CONNECT_KEY => $key])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (ConnectionException $exception) {
            throw new ConnectException('Could not reach the other server. Check the URL, HTTPS, and firewall.', 0, $exception);
        }

        return $this->decode($response, 'The other server rejected the connection request.');
    }

    /**
     * @param  array<string, mixed>  $permissions
     * @return array<string, mixed>
     */
    public function approve(ConnectPeer $peer, array $permissions): array
    {
        return $this->signedPost($peer, '/api/connect/approve', ['permissions' => $permissions]);
    }

    /**
     * @return array<string, mixed>
     */
    public function state(ConnectPeer $peer): array
    {
        return $this->signedPost($peer, '/api/connect/state', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function disconnect(ConnectPeer $peer): array
    {
        return $this->signedPost($peer, '/api/connect/disconnect', []);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function sync(ConnectPeer $peer, array $plan): array
    {
        return $this->signedPost($peer, '/api/connect/sync', ['plan' => $plan]);
    }

    /**
     * @return array<string, mixed>
     */
    public function retry(ConnectPeer $peer): array
    {
        return $this->signedPost($peer, '/api/connect/retry', []);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function signedPost(ConnectPeer $peer, string $path, array $payload): array
    {
        $body = $payload === [] ? '{}' : (string) json_encode($payload);
        $timestamp = (string) time();
        $signature = self::sign($peer->peer_secret, $timestamp, 'POST', $path, $body);
        $url = rtrim($peer->url, '/').$path;

        try {
            $response = Http::acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                ->withHeaders([
                    self::HEADER_NODE => app(PanelIdentity::class)->id(),
                    self::HEADER_TIMESTAMP => $timestamp,
                    self::HEADER_SIGNATURE => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (ConnectionException $exception) {
            throw new ConnectException('Could not reach the other server.', 0, $exception);
        }

        return $this->decode($response, 'The other server rejected the request.');
    }

    public static function sign(string $secret, string $timestamp, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', implode("\n", [$timestamp, strtoupper($method), $path, $body]), $secret);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response, string $fallback): array
    {
        $json = $response->json();

        if (! is_array($json)) {
            throw new ConnectException(
                $response->successful() ? 'The other server returned an invalid response.' : $fallback,
                $response->status() > 0 ? $response->status() : 502,
            );
        }

        if (! $response->successful() || ($json['ok'] ?? false) !== true) {
            $message = is_string($json['message'] ?? null) && trim($json['message']) !== ''
                ? $json['message']
                : $fallback;

            throw new ConnectException($message, $response->status() > 0 ? $response->status() : 502);
        }

        return $json;
    }
}
