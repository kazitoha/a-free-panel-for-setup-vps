<?php

namespace App\Services\Connect;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SyncthingClient
{
    public const BASE_URL = 'http://127.0.0.1:8384';

    private const FOLDER_WATCHER_DELAY_SECONDS = 10;

    public function __construct(
        private string $apiKey,
        private string $baseUrl = self::BASE_URL,
    ) {}

    public function deviceId(): string
    {
        $json = $this->request('GET', '/rest/system/status')->json();
        $id = is_array($json) ? ($json['myID'] ?? null) : null;

        if (! is_string($id) || $id === '') {
            throw new ConnectException('Syncthing did not report its device ID.');
        }

        return $id;
    }

    public function ensureDevice(string $deviceId, string $name, string $address): void
    {
        $defaults = $this->request('GET', '/rest/config/defaults/device')->json();

        if (! is_array($defaults)) {
            throw new ConnectException('Syncthing returned an invalid device template.');
        }

        $payload = array_merge($defaults, [
            'deviceID' => $deviceId,
            'name' => $name,
            'addresses' => array_values(array_unique(array_filter([$address, 'dynamic']))),
            'paused' => false,
            'autoAcceptFolders' => false,
        ]);

        if ($this->configContains('/rest/config/devices', 'deviceID', $deviceId)) {
            $this->request('PUT', '/rest/config/devices/'.rawurlencode($deviceId), $payload);

            return;
        }

        $this->request('POST', '/rest/config/devices', $payload);
    }

    public function ensureFolder(
        string $folderId,
        string $label,
        string $path,
        string $localDeviceId,
        string $remoteDeviceId,
    ): void {
        $defaults = $this->request('GET', '/rest/config/defaults/folder')->json();

        if (! is_array($defaults)) {
            throw new ConnectException('Syncthing returned an invalid folder template.');
        }

        // Go decodes versioning.params as map[string]string; PHP would encode
        // the empty defaults array as [] instead of {}, which Syncthing
        // rejects. Force an empty JSON object when present.
        if (is_array($defaults['versioning'] ?? null)) {
            $versioning = $defaults['versioning'];
            $versioning['params'] = (object) ($versioning['params'] ?? []);
            $defaults['versioning'] = $versioning;
        }

        $payload = array_merge($defaults, [
            'id' => $folderId,
            'label' => $label,
            'path' => $path,
            'type' => 'sendreceive',
            'rescanIntervalS' => 60,
            'fsWatcherEnabled' => true,
            'fsWatcherDelayS' => self::FOLDER_WATCHER_DELAY_SECONDS,
            'paused' => false,
            'devices' => [
                ['deviceID' => $localDeviceId, 'introducedBy' => '', 'encryptionPassword' => ''],
                ['deviceID' => $remoteDeviceId, 'introducedBy' => '', 'encryptionPassword' => ''],
            ],
        ]);

        if ($this->configContains('/rest/config/folders', 'id', $folderId)) {
            $this->request('PUT', '/rest/config/folders/'.rawurlencode($folderId), $payload);

            return;
        }

        $this->request('POST', '/rest/config/folders', $payload);
    }

    private function configContains(string $path, string $key, string $value): bool
    {
        $items = $this->request('GET', $path)->json();

        if (! is_array($items)) {
            return false;
        }

        foreach ($items as $item) {
            if (is_array($item) && ($item[$key] ?? null) === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function request(string $method, string $path, ?array $payload = null): Response
    {
        try {
            $pending = Http::baseUrl($this->baseUrl)
                ->acceptJson()
                ->withHeaders(['X-API-Key' => $this->apiKey])
                ->connectTimeout(2)
                ->timeout(15);

            /** @var Response $response */
            $response = $payload === null
                ? $pending->send($method, $path)
                : $pending->send($method, $path, ['json' => $payload]);

            return $response->throw();
        } catch (ConnectionException $exception) {
            throw new ConnectException('Could not reach the local Syncthing service: '.$exception->getMessage(), 500, $exception);
        } catch (RequestException $exception) {
            $body = trim((string) $exception->response->body());

            throw new ConnectException(
                'Syncthing rejected the configuration: '.($body !== '' ? substr($body, 0, 300) : 'HTTP '.$exception->response->status()),
                500,
                $exception,
            );
        }
    }
}
