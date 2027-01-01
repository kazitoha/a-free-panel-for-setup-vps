<?php

namespace App\Services\Backups;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal dependency-free S3 client (AWS Signature Version 4) that works
 * with Amazon S3, Cloudflare R2, Backblaze B2 and MinIO. Only the operations
 * the panel needs are implemented: put, get and delete an object.
 */
class S3ObjectStore
{
    /**
     * @param  array{endpoint: string, region: string, bucket: string, access_key: string, secret_key: string, prefix: string, path_style: bool}  $config
     */
    public function __construct(private array $config) {}

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function fromConfig(?array $overrides = null): self
    {
        $config = array_merge((array) config('panel.offsite_backup', []), $overrides ?? []);

        return new self([
            'endpoint' => (string) ($config['endpoint'] ?? ''),
            'region' => (string) ($config['region'] ?? 'us-east-1') ?: 'us-east-1',
            'bucket' => (string) ($config['bucket'] ?? ''),
            'access_key' => (string) ($config['access_key'] ?? ''),
            'secret_key' => (string) ($config['secret_key'] ?? ''),
            'prefix' => trim((string) ($config['prefix'] ?? ''), '/'),
            'path_style' => (bool) ($config['path_style'] ?? true),
        ]);
    }

    public function configured(): bool
    {
        return $this->config['endpoint'] !== ''
            && $this->config['bucket'] !== ''
            && $this->config['access_key'] !== ''
            && $this->config['secret_key'] !== '';
    }

    public function objectKey(string $key): string
    {
        $key = ltrim($key, '/');

        return $this->config['prefix'] === '' ? $key : $this->config['prefix'].'/'.$key;
    }

    public function upload(string $key, string $filePath): string
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException('The file to upload does not exist.');
        }

        $body = file_get_contents($filePath);

        if ($body === false) {
            throw new RuntimeException('Could not read the file to upload.');
        }

        $objectKey = $this->objectKey($key);
        $response = $this->send('PUT', $objectKey, $body);

        if (! $response->successful()) {
            throw new RuntimeException($this->describeFailure('upload', $response));
        }

        return $objectKey;
    }

    public function download(string $key, string $destination): void
    {
        $objectKey = $this->objectKey($key);
        $response = $this->send('GET', $objectKey);

        if (! $response->successful()) {
            throw new RuntimeException($this->describeFailure('download', $response));
        }

        if (file_put_contents($destination, $response->body()) === false) {
            throw new RuntimeException('Could not write the downloaded backup to disk.');
        }
    }

    public function delete(string $key): void
    {
        $objectKey = $this->objectKey($key);
        $response = $this->send('DELETE', $objectKey);

        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException($this->describeFailure('delete', $response));
        }
    }

    private function send(string $method, string $objectKey, ?string $body = null): Response
    {
        if (! $this->configured()) {
            throw new RuntimeException('Offsite backup storage is not configured.');
        }

        $body ??= '';
        $payloadHash = hash('sha256', $body);
        $now = now('UTC');
        $amzDate = $now->format('Ymd\THis\Z');
        $dateStamp = $now->format('Ymd');

        [$scheme, $host, $uri] = $this->resolveTarget($objectKey);

        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];

        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalHeaders = "host:{$host}\n"
            ."x-amz-content-sha256:{$payloadHash}\n"
            ."x-amz-date:{$amzDate}\n";

        $canonicalRequest = implode("\n", [
            $method,
            $uri,
            '',
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = "{$dateStamp}/{$this->config['region']}/s3/aws4_request";

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $signingKey = $this->signingKey($dateStamp);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        $authorization = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $this->config['access_key'],
            $scope,
            $signedHeaders,
            $signature,
        );

        $url = $scheme.'://'.$host.$uri;

        $request = Http::withHeaders([
            'Host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'Authorization' => $authorization,
        ])->timeout(300);

        if ($method === 'PUT') {
            return $request->withBody($body, 'application/octet-stream')->send($method, $url);
        }

        if ($method === 'GET') {
            return $request->send('GET', $url);
        }

        return $request->send($method, $url);
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolveTarget(string $objectKey): array
    {
        $endpoint = rtrim($this->config['endpoint'], '/');
        $parts = parse_url($endpoint);

        if ($parts === false || ! isset($parts['host'])) {
            throw new RuntimeException('The offsite endpoint is not a valid URL.');
        }

        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $basePath = rtrim($parts['path'] ?? '', '/');
        $encodedKey = $this->encodeKey($objectKey);

        if ($this->config['path_style'] || str_starts_with($parts['host'], $this->config['bucket'].'.')) {
            $uri = $basePath.'/'.rawurlencode($this->config['bucket']).'/'.$encodedKey;
        } else {
            $host = $this->config['bucket'].'.'.$host;
            $uri = $basePath.'/'.$encodedKey;
        }

        return [$scheme, $host, $uri];
    }

    private function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
    }

    private function signingKey(string $dateStamp): string
    {
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$this->config['secret_key'], true);
        $kRegion = hash_hmac('sha256', $this->config['region'], $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);

        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }

    private function describeFailure(string $action, Response $response): string
    {
        $body = trim($response->body());
        $detail = '';

        if ($body !== '') {
            if (preg_match('/<Message>(.*?)<\/Message>/s', $body, $matches) === 1) {
                $detail = html_entity_decode($matches[1]);
            } elseif (preg_match('/"message"\s*:\s*"([^"]+)"/', $body, $matches) === 1) {
                $detail = $matches[1];
            } else {
                $detail = $body;
            }
        }

        $message = "Offsite {$action} failed (HTTP {$response->status()})";

        return $detail !== '' ? $message.': '.$detail : $message;
    }
}
