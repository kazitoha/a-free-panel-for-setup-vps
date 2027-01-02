<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Services\Dns\DnsManager;
use App\Services\Dns\DnsPresetManager;
use App\Services\Dns\DnsZoneCodec;
use App\Services\Dns\PowerDnsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class DnsExtendedTest extends TestCase
{
    use RefreshDatabase;

    public function test_powerdns_normalizes_extended_record_types(): void
    {
        $client = new PowerDnsClient;

        $this->assertSame('"v=spf1 mx ~all"', $client->normalizeContent('example.com', 'SPF', 'v=spf1 mx ~all'));
        $this->assertSame('target.example.com.', $client->normalizeContent('example.com', 'DNAME', 'target.example.com'));
        $this->assertSame('12345 8 2 ABCDEF0123', $client->normalizeContent('example.com', 'DS', '12345 8 2 ABCDEF0123'));
        $this->assertSame('1 1 0a1b2c3d', $client->normalizeContent('example.com', 'SSHFP', '1 1 0a1b2c3d'));
        $this->assertSame('3 1 1 abcdef', $client->normalizeContent('example.com', 'TLSA', '3 1 1 abcdef'));

        $this->expectException(RuntimeException::class);
        $client->normalizeContent('example.com', 'DS', 'not a ds record');
    }

    public function test_dns_zone_codec_imports_and_exports_records(): void
    {
        $codec = new DnsZoneCodec;

        $parsed = $codec->parse("www A 3600 203.0.113.10\n@ MX 3600 10 mail.example.com.\n_dmarc TXT 3600 v=DMARC1; p=none\n; comment\n", 'example.com');

        $this->assertCount(3, $parsed);
        $this->assertSame('www', $parsed[0]['name']);
        $this->assertSame('A', $parsed[0]['type']);
        $this->assertSame(3600, $parsed[0]['ttl']);
        $this->assertSame(10, $parsed[1]['priority']);
        $this->assertSame('mail.example.com.', $parsed[1]['content']);
        $this->assertSame('v=DMARC1; p=none', $parsed[2]['content']);

        $exported = $codec->export('example.com', [
            ['name' => 'www.example.com.', 'type' => 'A', 'ttl' => 3600, 'content' => '203.0.113.10'],
            ['name' => 'example.com.', 'type' => 'SOA', 'ttl' => 3600, 'content' => 'ignored'],
        ]);

        $this->assertSame('www A 3600 203.0.113.10', $exported);

        $this->expectException(RuntimeException::class);
        $codec->parse('www BOGUS 3600 value', 'example.com');
    }

    public function test_presets_build_expected_records_for_google_microsoft_and_dmarc(): void
    {
        $presets = app(DnsPresetManager::class);
        $domain = Domain::factory()->create(['domain' => 'example.com']);

        $google = $presets->records($domain, 'google');
        $this->assertContains('smtp.google.com.', array_column($google, 'content'));
        $this->assertContains('v=spf1 include:_spf.google.com ~all', array_column($google, 'content'));

        $microsoft = $presets->records($domain, 'microsoft');
        $this->assertContains('example.com.mail.protection.outlook.com.', array_column($microsoft, 'content'));

        $dmarc = $presets->records($domain, 'dmarc');
        $this->assertSame('_dmarc', $dmarc[0]['name']);
        $this->assertStringContainsString('v=DMARC1', $dmarc[0]['content']);
    }

    public function test_mailu_preset_uses_the_mailu_domain_records(): void
    {
        config([
            'panel.mailu_api_url' => 'https://mail.example.test/api',
            'panel.mailu_api_token' => 'token',
            'panel.mailu_web_url' => 'https://mail.example.test',
        ]);

        Http::fake([
            'https://mail.example.test/api/v1/domain/example.com' => Http::response([
                'name' => 'example.com',
                'dns_mx' => '10 mail.example.com.',
                'dns_spf' => 'v=spf1 mx ~all',
                'dns_dkim' => 'mail._domainkey IN TXT "v=DKIM1; k=rsa; p=ABC"',
                'dns_dmarc' => 'v=DMARC1; p=quarantine',
            ]),
        ]);

        $domain = Domain::factory()->create(['domain' => 'example.com']);
        $records = app(DnsPresetManager::class)->records($domain, 'mailu');
        $byType = [];

        foreach ($records as $record) {
            $byType[$record['type'].'|'.$record['name']] = $record;
        }

        $this->assertSame('mail.example.com.', $byType['MX|@']['content']);
        $this->assertSame(10, $byType['MX|@']['priority']);
        $this->assertSame('v=spf1 mx ~all', $byType['TXT|@']['content']);
        $this->assertSame('v=DKIM1; k=rsa; p=ABC', $byType['TXT|mail._domainkey']['content']);
        $this->assertSame('v=DMARC1; p=quarantine', $byType['TXT|_dmarc']['content']);
    }

    public function test_preset_apply_creates_only_missing_records(): void
    {
        $domain = Domain::factory()->create(['domain' => 'example.com']);

        $this->mock(DnsManager::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ensureRecord')->once()->andReturn('created');
        });

        $result = app(DnsPresetManager::class)->apply($domain, 'dmarc');

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $result['existing']);
    }

    public function test_dns_manager_skips_existing_powerdns_record(): void
    {
        config([
            'panel.pdns_api_url' => 'http://127.0.0.1:8081',
            'panel.pdns_api_key' => 'key',
        ]);

        $domain = Domain::factory()->create(['domain' => 'example.com', 'dns_provider' => Domain::DNS_PROVIDER_LOCAL, 'dns_zone' => 'example.com']);

        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones/example.com.' => Http::response([
                'name' => 'example.com.',
                'rrsets' => [
                    ['name' => 'example.com.', 'type' => 'TXT', 'ttl' => 3600, 'records' => [['content' => '"v=spf1 mx ~all"', 'disabled' => false]]],
                ],
            ]),
        ]);

        $status = app(DnsManager::class)->ensureRecord($domain, '@', 'TXT', 'v=spf1 mx ~all');

        $this->assertSame('exists', $status);
        Http::assertSentCount(1);
    }
}
