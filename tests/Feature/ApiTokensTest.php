<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiTokensTest extends TestCase
{
    use RefreshDatabase;

    public function test_token_issue_and_lookup_hashes_the_token(): void
    {
        $admin = User::factory()->create();
        [$token, $plain] = ApiToken::issue('CI', ['domains.read'], $admin);

        $this->assertStringStartsWith('vps_', $plain);
        $this->assertSame(hash('sha256', $plain), $token->fresh()->token_hash);
        $this->assertTrue($token->hasScope('domains.read'));
        $this->assertFalse($token->hasScope('dns.write'));
        $this->assertNotNull(ApiToken::findByToken($plain));
        $this->assertNull(ApiToken::findByToken('vps_wrong'));
    }

    public function test_api_requires_a_valid_bearer_token_and_scope(): void
    {
        Domain::factory()->create(['domain' => 'example.com', 'is_active' => true]);

        $this->getJson('/api/v1/domains')->assertStatus(401);

        [, $plain] = ApiToken::issue('Reader', ['status.read']);
        $this->withToken($plain)->getJson('/api/v1/domains')->assertStatus(403);

        [, $domainRead] = ApiToken::issue('Domains', ['domains.read']);
        $this->withToken($domainRead)->getJson('/api/v1/domains')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.0.domain', 'example.com');
    }

    public function test_api_can_deploy_a_domain_and_reports_usage(): void
    {
        $domain = Domain::factory()->create(['domain' => 'example.com', 'deploy_command' => 'git pull']);
        [, $plain] = ApiToken::issue('Deployer', ['domains.read', 'deploy.write']);

        $this->withToken($plain)
            ->postJson('/api/v1/domains/example.com/deploy')
            ->assertStatus(202)
            ->assertJson(['ok' => true, 'status' => 'queued']);

        $this->assertSame('queued', $domain->fresh()->deploy_status);
        $this->assertNotNull(ApiToken::query()->first()->last_used_at);

        $this->withToken($plain)->getJson('/api/v1/domains/example.com')
            ->assertOk()
            ->assertJsonPath('data.domain', 'example.com');
    }

    public function test_api_dns_endpoints_use_the_configured_provider(): void
    {
        config([
            'panel.pdns_api_url' => 'http://127.0.0.1:8081',
            'panel.pdns_api_key' => 'key',
        ]);

        $domain = Domain::factory()->create(['domain' => 'example.com', 'dns_zone' => 'example.com']);

        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones/example.com.' => Http::response([
                'name' => 'example.com.',
                'rrsets' => [],
            ]),
        ]);

        [, $plain] = ApiToken::issue('DNS', ['dns.read', 'dns.write']);

        $this->withToken($plain)->getJson('/api/v1/domains/example.com/dns')
            ->assertOk()
            ->assertJsonPath('zone', 'example.com');

        Http::fake([
            'http://127.0.0.1:8081/api/v1/servers/localhost/zones/example.com.' => Http::response(['name' => 'example.com.', 'rrsets' => []]),
        ]);

        $this->withToken($plain)->postJson('/api/v1/domains/example.com/dns', [
            'name' => 'www',
            'type' => 'A',
            'content' => '203.0.113.10',
        ])->assertStatus(201)->assertJson(['ok' => true, 'status' => 'created']);
    }

    public function test_expired_tokens_are_rejected(): void
    {
        [$token, $plain] = ApiToken::issue('Old', ['status.read'], null, 1);
        $token->update(['expires_at' => now()->subMinute()]);

        $this->withToken($plain)->getJson('/api/v1/status')->assertStatus(401);
    }
}
