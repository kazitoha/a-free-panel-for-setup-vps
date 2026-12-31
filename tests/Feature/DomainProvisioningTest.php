<?php

namespace Tests\Feature;

use App\Filament\Resources\Domains\Pages\CreateDomain;
use App\Models\Domain;
use App\Models\User;
use App\Services\Databases\DatabaseManager;
use App\Services\Dns\PowerDnsClient;
use App\Services\Domains\DomainProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class DomainProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $caddyDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-provision-'.bin2hex(random_bytes(5));
        $this->caddyDir = $this->base.'/caddy';
        mkdir($this->caddyDir, 0755, true);
        mkdir($this->base.'/www', 0755, true);
        file_put_contents($this->caddyDir.'/Caddyfile', "{\n\tadmin off\n}\n");

        config([
            'panel.caddy_config_path' => $this->caddyDir,
            'panel.caddy_drafts_path' => $this->base.'/drafts',
            'panel.domain_roots' => [$this->base.'/www'],
            'panel.pdns_api_url' => '',
            'panel.pdns_api_key' => '',
            'database.connections.mysql_admin.username' => null,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_create_domain_can_provision_document_root_and_database(): void
    {
        $this->mock(DatabaseManager::class, function (MockInterface $mock): void {
            $mock->shouldReceive('available')->andReturnTrue();
            $mock->shouldReceive('databases')->andReturn([]);
            $mock->shouldReceive('users')->andReturn([]);
            $mock->shouldReceive('isProtectedDatabase')->andReturnUsing(fn (string $name): bool => $name === 'mysql');
            $mock->shouldReceive('isProtectedUser')->andReturnUsing(fn (string $name): bool => $name === 'root');
            $mock->shouldReceive('createDatabase')->once()->with('db_example_com');
            $mock->shouldReceive('createUser')->once()->with('usr_example_com', \Mockery::type('string'));
            $mock->shouldReceive('grantPrivileges')->once()->with('usr_example_com', 'db_example_com', ['ALL PRIVILEGES']);
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'example.com',
                'type' => Domain::TYPE_PHP,
                'document_root' => $this->base.'/www/example.com',
                'php_version' => '8.4',
                'is_active' => true,
                'provision_document_root' => true,
                'provision_dns' => false,
                'provision_database' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $domain = Domain::query()->sole();

        $this->assertFileExists($this->base.'/www/example.com/index.php');
        $this->assertSame('db_example_com', $domain->database_name);
        $this->assertSame('usr_example_com', $domain->database_user);
        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.docroot']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.database']);
    }

    public function test_dns_provisioning_creates_zone_and_default_records(): void
    {
        config([
            'panel.pdns_api_url' => 'http://127.0.0.1:8081',
            'panel.pdns_api_key' => 'key',
            'panel.server_ip' => '203.0.113.10',
        ]);

        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('findZone')->once()->with('example.com')->andReturn(null);
            $mock->shouldReceive('createZone')->once()->with('example.com');
            $mock->shouldReceive('addRecord')->once()->with('example.com', '@', 'A', '203.0.113.10', 3600);
            $mock->shouldReceive('addRecord')->once()->with('example.com', 'www', 'A', '203.0.113.10', 3600);
        });

        $this->actingAs(User::factory()->create());

        $domain = Domain::factory()->create(['domain' => 'example.com']);

        $result = app(DomainProvisioner::class)->createDnsZone($domain);

        $this->assertTrue($result['created']);
        $this->assertSame('example.com', $domain->fresh()->dns_zone);
    }

    public function test_existing_dns_zone_is_not_duplicated(): void
    {
        config([
            'panel.pdns_api_url' => 'http://127.0.0.1:8081',
            'panel.pdns_api_key' => 'key',
        ]);

        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('findZone')->once()->andReturn(['id' => 'example.com.']);
            $mock->shouldNotReceive('createZone');
        });

        $domain = Domain::factory()->create(['domain' => 'example.com']);

        $result = app(DomainProvisioner::class)->createDnsZone($domain);

        $this->assertFalse($result['created']);
        $this->assertSame('example.com', $domain->fresh()->dns_zone);
    }

    public function test_create_domain_can_store_cloudflare_dns_settings(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'example.com',
                'type' => Domain::TYPE_PHP,
                'document_root' => $this->base.'/www/example.com',
                'php_version' => '8.4',
                'is_active' => true,
                'dns_provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
                'cloudflare_api_token' => 'cf-secret-token',
                'cloudflare_zone_id' => 'zone-123',
                'cloudflare_proxied' => true,
                'provision_document_root' => false,
                'provision_dns' => false,
                'provision_database' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $domain = Domain::query()->sole();

        $this->assertSame(Domain::DNS_PROVIDER_CLOUDFLARE, $domain->dns_provider);
        $this->assertSame('cf-secret-token', $domain->cloudflare_api_token);
        $this->assertSame('zone-123', $domain->cloudflare_zone_id);
        $this->assertTrue($domain->cloudflare_proxied);
    }

    public function test_cloudflare_dns_provisioning_creates_records_via_api(): void
    {
        config([
            'panel.server_ip' => '203.0.113.10',
            'panel.cloudflare_api_url' => 'https://api.cloudflare.test/client/v4',
            'panel.cloudflare_api_token' => '',
        ]);

        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'GET' && str_ends_with($path, '/zones')) {
                return Http::response(['success' => true, 'result' => [['id' => 'zone-123', 'name' => 'example.com']]]);
            }

            if ($request->method() === 'GET' && str_ends_with($path, '/dns_records')) {
                return Http::response(['success' => true, 'result' => []]);
            }

            if ($request->method() === 'POST' && str_ends_with($path, '/dns_records')) {
                return Http::response(['success' => true, 'result' => ['id' => 'rec-1']], 201);
            }

            return Http::response(['success' => false, 'errors' => []], 500);
        });

        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'dns_provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
            'cloudflare_api_token' => 'cf-token',
        ]);

        $result = app(DomainProvisioner::class)->provisionDns($domain);

        $this->assertTrue($result['created']);
        $this->assertSame('example.com', $result['zone']);
        $this->assertStringContainsString('Cloudflare DNS zone example.com', $result['message']);
        $this->assertSame('zone-123', $domain->fresh()->cloudflare_zone_id);
        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.dns']);
    }

    public function test_cloudflare_dns_without_a_token_returns_manual_instructions(): void
    {
        config([
            'panel.server_ip' => '203.0.113.10',
            'panel.cloudflare_api_token' => '',
        ]);

        Http::fake();

        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'dns_provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
            'cloudflare_api_token' => null,
        ]);

        $result = app(DomainProvisioner::class)->provisionDns($domain);

        $this->assertFalse($result['created']);
        $this->assertStringContainsString('A @', $result['message']);
        $this->assertStringContainsString('203.0.113.10', $result['message']);
        $this->assertStringContainsString('Full (strict)', $result['message']);
        Http::assertNothingSent();
    }
}
