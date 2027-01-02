<?php

namespace Tests\Feature;

use App\Services\Dns\PowerDnsClient;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class PowerDnsClientTest extends TestCase
{
    private function configureClient(): void
    {
        config([
            'panel.pdns_api_url' => 'http://127.0.0.1:8081',
            'panel.pdns_api_key' => 'secret-key',
            'panel.pdns_server_id' => 'localhost',
            'panel.pdns_default_nameservers' => ['ns1.example.com', 'ns2.example.com'],
        ]);
    }

    public function test_it_requires_url_and_key(): void
    {
        config(['panel.pdns_api_url' => '', 'panel.pdns_api_key' => '']);

        $client = app(PowerDnsClient::class);

        $this->assertFalse($client->configured());
        $this->expectException(RuntimeException::class);
        $client->zones();
    }

    public function test_it_lists_zones_from_the_api(): void
    {
        $this->configureClient();
        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones' => Http::response([
                ['id' => 'example.com.', 'name' => 'example.com.', 'kind' => 'Native', 'serial' => 123],
                ['id' => 'a.test.', 'name' => 'a.test.', 'kind' => 'Native', 'serial' => 1],
            ]),
        ]);

        $zones = app(PowerDnsClient::class)->zones();

        $this->assertSame(['a.test', 'example.com'], array_column($zones, 'name'));
        Http::assertSent(fn ($request): bool => $request->hasHeader('X-API-Key', 'secret-key'));
    }

    public function test_it_creates_a_zone_with_default_nameservers_and_a_records(): void
    {
        $this->configureClient();
        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones' => Http::response(['id' => 'example.com.'], 201),
            '*' => Http::response(['rrsets' => []]),
        ]);

        app(PowerDnsClient::class)->createZone('Example.com');

        Http::assertSent(function ($request): bool {
            return $request->method() === 'POST'
                && $request['name'] === 'example.com.'
                && $request['kind'] === 'Native'
                && $request['nameservers'] === ['ns1.example.com.', 'ns2.example.com.'];
        });
    }

    public function test_it_uses_per_zone_nameservers_when_no_defaults_are_configured(): void
    {
        $this->configureClient();
        config(['panel.pdns_default_nameservers' => []]);

        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones' => Http::response(['id' => 'example.com.'], 201),
        ]);

        app(PowerDnsClient::class)->createZone('example.com');

        Http::assertSent(function ($request): bool {
            return $request->method() === 'POST'
                && $request['nameservers'] === ['ns1.example.com.', 'ns2.example.com.'];
        });
    }

    public function test_it_adds_normalized_records_via_patch(): void
    {
        $this->configureClient();
        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones/example.com.' => Http::sequence()
                ->push(['rrsets' => []])
                ->push(['rrsets' => []], 204)
                ->push(['rrsets' => []])
                ->push(['rrsets' => []], 204),
        ]);

        $client = app(PowerDnsClient::class);
        $client->addRecord('example.com', 'www', 'a', '203.0.113.10', 300);
        $client->addRecord('example.com', '@', 'TXT', 'v=spf1 ~all', 3600);

        Http::assertSent(function ($request): bool {
            return $request->method() === 'PATCH'
                && $request['rrsets'][0]['name'] === 'www.example.com.'
                && $request['rrsets'][0]['type'] === 'A'
                && $request['rrsets'][0]['ttl'] === 300
                && $request['rrsets'][0]['records'][0]['content'] === '203.0.113.10';
        });

        Http::assertSent(function ($request): bool {
            return $request->method() === 'PATCH'
                && $request['rrsets'][0]['name'] === 'example.com.'
                && $request['rrsets'][0]['type'] === 'TXT'
                && $request['rrsets'][0]['records'][0]['content'] === '"v=spf1 ~all"';
        });
    }

    public function test_it_validates_record_content(): void
    {
        $client = app(PowerDnsClient::class);

        $this->assertSame('10 mail.example.com.', $client->normalizeContent('example.com.', 'MX', 'mail', 10));
        $this->assertSame('0 issue "letsencrypt.org"', $client->normalizeContent('example.com.', 'CAA', '0 issue "letsencrypt.org"'));
        $this->assertSame('10 5 443 service.example.com.', $client->normalizeContent('example.com.', 'SRV', '10 5 443 service'));

        $this->expectException(RuntimeException::class);
        $client->normalizeContent('example.com.', 'A', 'not-an-ip');
    }

    public function test_it_normalizes_record_names_inside_the_zone(): void
    {
        $client = app(PowerDnsClient::class);

        $this->assertSame('example.com.', $client->normalizeRecordName('example.com', '@'));
        $this->assertSame('www.example.com.', $client->normalizeRecordName('example.com', 'www'));
        $this->assertSame('www.example.com.', $client->normalizeRecordName('example.com', 'www.example.com'));

        $this->expectException(RuntimeException::class);
        $client->normalizeRecordName('example.com', 'evil.test.');
    }

    public function test_delete_record_replaces_rrset_or_deletes_it(): void
    {
        $this->configureClient();
        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones/example.com.' => Http::sequence()
                ->push(['rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 300,
                        'records' => [
                            ['content' => '203.0.113.10', 'disabled' => false],
                            ['content' => '203.0.113.11', 'disabled' => false],
                        ],
                    ],
                ]])
                ->push([], 204)
                ->push(['rrsets' => [
                    [
                        'name' => 'www.example.com.',
                        'type' => 'A',
                        'ttl' => 300,
                        'records' => [['content' => '203.0.113.11', 'disabled' => false]],
                    ],
                ]])
                ->push([], 204),
        ]);

        $client = app(PowerDnsClient::class);
        $client->deleteRecord('example.com', 'www', 'A', '203.0.113.10');
        $client->deleteRecord('example.com', 'www', 'A', '203.0.113.11');

        Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
            && $request['rrsets'][0]['changetype'] === 'REPLACE'
            && count($request['rrsets'][0]['records']) === 1);

        Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
            && $request['rrsets'][0]['changetype'] === 'DELETE');
    }

    public function test_find_zone_returns_null_only_when_powerdns_reports_not_found(): void
    {
        $this->configureClient();
        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones/missing.example.' => Http::response(['error' => 'Not Found'], 404),
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones/broken.example.' => Http::response(['error' => 'Internal Server Error'], 500),
        ]);

        $client = app(PowerDnsClient::class);

        $this->assertNull($client->findZone('missing.example'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Internal Server Error (HTTP 500)');
        $client->findZone('broken.example');
    }
}
