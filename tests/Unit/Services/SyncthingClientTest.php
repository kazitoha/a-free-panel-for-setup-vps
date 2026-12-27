<?php

namespace Tests\Unit\Services;

use App\Services\Connect\SyncthingClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncthingClientTest extends TestCase
{
    public function test_ensure_folder_updates_an_existing_folder_and_encodes_empty_versioning_params_as_an_object(): void
    {
        $requests = [];

        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => $request->body()];

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/rest/config/defaults/folder')) {
                return Http::response([
                    'versioning' => ['type' => '', 'params' => []],
                    'devices' => [],
                ]);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/rest/config/folders')) {
                return Http::response([['id' => 'panel-existing']]);
            }

            if ($request->method() === 'PUT' && str_ends_with($request->url(), '/rest/config/folders/panel-existing')) {
                return Http::response(['id' => 'panel-existing']);
            }

            return Http::response([], 404);
        });

        $client = new SyncthingClient('secret-key');
        $client->ensureFolder('panel-existing', 'App', '/var/www/app', 'LOCAL-ID', 'REMOTE-ID');

        $put = collect($requests)->first(fn (array $request): bool => $request['method'] === 'PUT');

        $this->assertNotNull($put);
        $this->assertStringContainsString('"versioning":{"type":"","params":{}}', $put['body']);
        $this->assertStringContainsString('"path":"\/var\/www\/app"', $put['body']);
        $this->assertStringContainsString('"deviceID":"LOCAL-ID"', $put['body']);
        $this->assertStringContainsString('"deviceID":"REMOTE-ID"', $put['body']);
        $this->assertFalse(collect($requests)->contains(fn (array $request): bool => $request['method'] === 'POST'));
    }

    public function test_ensure_device_posts_a_new_device_once(): void
    {
        $requests = [];

        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => $request->body()];

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/rest/config/defaults/device')) {
                return Http::response(['deviceID' => '', 'addresses' => []]);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/rest/config/devices')) {
                return Http::response([]);
            }

            if ($request->method() === 'POST' && str_ends_with($request->url(), '/rest/config/devices')) {
                return Http::response(['deviceID' => 'REMOTE-ID']);
            }

            return Http::response([], 404);
        });

        $client = new SyncthingClient('secret-key');
        $client->ensureDevice('REMOTE-ID', 'Peer', 'tcp://203.0.113.10:22000');

        $post = collect($requests)->first(fn (array $request): bool => $request['method'] === 'POST');

        $this->assertNotNull($post);
        $this->assertStringContainsString('"deviceID":"REMOTE-ID"', $post['body']);
        $this->assertStringContainsString('"tcp:\/\/203.0.113.10:22000"', $post['body']);
        $this->assertFalse(collect($requests)->contains(fn (array $request): bool => $request['method'] === 'PUT'));
    }
}
