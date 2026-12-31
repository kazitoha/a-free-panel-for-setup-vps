<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Services\Dns\CloudflareClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CloudflareClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'panel.cloudflare_api_url' => 'https://api.cloudflare.test/client/v4',
            'panel.cloudflare_api_token' => '',
        ]);
    }

    public function test_it_requires_a_token(): void
    {
        $client = app(CloudflareClient::class);

        $this->assertFalse($client->configured());

        $this->expectException(RuntimeException::class);
        $client->findZone('example.com');
    }

    public function test_it_finds_the_parent_zone_for_a_subdomain(): void
    {
        Http::fake([
            'https://api.cloudflare.test/client/v4/zones?name=app.example.com&per_page=1' => Http::response([
                'success' => true,
                'result' => [],
            ]),
            'https://api.cloudflare.test/client/v4/zones?name=example.com&per_page=1' => Http::response([
                'success' => true,
                'result' => [['id' => 'zone-123', 'name' => 'example.com']],
            ]),
        ]);

        $zone = app(CloudflareClient::class)->findZone('app.example.com', 'cf-token');

        $this->assertSame(['id' => 'zone-123', 'name' => 'example.com'], $zone);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer cf-token'));
    }

    public function test_it_creates_a_and_www_records_for_an_apex_domain(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH);

            if ($request->method() === 'GET' && str_ends_with($path, '/zones/zone-123')) {
                return Http::response(['success' => true, 'result' => ['id' => 'zone-123', 'name' => 'example.com']]);
            }

            if ($request->method() === 'GET' && str_ends_with($path, '/zones/zone-123/dns_records')) {
                return Http::response(['success' => true, 'result' => []]);
            }

            if ($request->method() === 'POST' && str_ends_with($path, '/zones/zone-123/dns_records')) {
                return Http::response(['success' => true, 'result' => ['id' => 'rec-'.$request['name']]], 201);
            }

            return Http::response(['success' => false, 'errors' => []], 500);
        });

        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'dns_provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
            'cloudflare_zone_id' => 'zone-123',
        ]);

        $result = app(CloudflareClient::class)->syncDomainRecords($domain, '203.0.113.10', false, 'cf-token');

        $this->assertSame(['example.com', 'www.example.com'], $result['created']);
        $this->assertSame([], $result['updated']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request['name'] === 'example.com'
            && $request['type'] === 'A'
            && $request['content'] === '203.0.113.10'
            && $request['proxied'] === false);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request['name'] === 'www.example.com'
            && $request['content'] === '203.0.113.10');
    }

    public function test_it_updates_an_existing_record_and_skips_unchanged_ones(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH);

            if ($request->method() === 'GET' && str_ends_with($path, '/zones/zone-123')) {
                return Http::response(['success' => true, 'result' => ['id' => 'zone-123', 'name' => 'example.com']]);
            }

            if ($request->method() === 'GET' && str_ends_with($path, '/zones/zone-123/dns_records')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                if (($query['name'] ?? '') === 'example.com') {
                    return Http::response(['success' => true, 'result' => [[
                        'id' => 'rec-apex',
                        'name' => 'example.com',
                        'type' => 'A',
                        'content' => '198.51.100.5',
                        'proxied' => false,
                    ]]]);
                }

                return Http::response(['success' => true, 'result' => [[
                    'id' => 'rec-www',
                    'name' => 'www.example.com',
                    'type' => 'A',
                    'content' => '203.0.113.10',
                    'proxied' => false,
                ]]]);
            }

            if ($request->method() === 'PATCH' && str_ends_with($path, '/zones/zone-123/dns_records/rec-apex')) {
                return Http::response(['success' => true, 'result' => ['id' => 'rec-apex']]);
            }

            return Http::response(['success' => false, 'errors' => []], 500);
        });

        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'dns_provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
            'cloudflare_zone_id' => 'zone-123',
        ]);

        $result = app(CloudflareClient::class)->syncDomainRecords($domain, '203.0.113.10', false, 'cf-token');

        $this->assertSame([], $result['created']);
        $this->assertSame(['example.com'], $result['updated']);
        $this->assertSame(['www.example.com'], $result['unchanged']);
    }

    public function test_api_errors_are_reported_clearly(): void
    {
        Http::fake([
            'https://api.cloudflare.test/client/v4/zones*' => Http::response([
                'success' => false,
                'errors' => [['code' => 9109, 'message' => 'Invalid access token']],
            ], 403),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid access token');

        app(CloudflareClient::class)->findZone('example.com', 'bad-token');
    }
}
