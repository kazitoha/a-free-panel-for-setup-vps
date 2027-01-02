<?php

namespace Tests\Feature;

use App\Livewire\DomainSslPanel;
use App\Models\Domain;
use App\Models\User;
use App\Services\Domains\DomainManager;
use App\Services\Hosting\CaddyAgent;
use App\Services\Hosting\SslInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class DomainSslTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-ssl-'.bin2hex(random_bytes(5));
        mkdir($this->base.'/caddy', 0755, true);
        file_put_contents($this->base.'/caddy/Caddyfile', "{\n\tadmin off\n}\n");

        config([
            'panel.caddy_config_path' => $this->base.'/caddy',
            'panel.caddy_drafts_path' => $this->base.'/drafts',
            'panel.domain_roots' => ['/var/www'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_ssl_inspector_parses_a_certificate_and_rejects_a_mismatched_key(): void
    {
        [$certPem, $keyPem] = $this->generateKeyPair('example.com');
        [, $otherKeyPem] = $this->generateKeyPair('other.example.com');

        $inspector = new SslInspector;
        $inspector->validateKeyPair($certPem, $keyPem);

        $parsed = $inspector->parseCertificate($certPem);
        $this->assertNotNull($parsed);
        $this->assertStringContainsString('CN=example.com', $parsed['subject']);
        $this->assertGreaterThanOrEqual(0, $parsed['days_left']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('do not match');
        $inspector->validateKeyPair($certPem, $otherKeyPem);
    }

    public function test_ssl_inspector_rejects_garbage_pem(): void
    {
        $this->expectException(RuntimeException::class);
        app(SslInspector::class)->validateKeyPair('not a cert', 'not a key');
    }

    public function test_custom_ssl_domain_renders_tls_directive_in_caddy_block(): void
    {
        $domain = Domain::factory()->create(['domain' => 'secure.example.com', 'ssl_mode' => Domain::SSL_MODE_CUSTOM]);

        $block = app(DomainManager::class)->block($domain);

        $this->assertStringContainsString('tls /etc/caddy/certs/secure.example.com.crt /etc/caddy/certs/secure.example.com.key', $block);
    }

    public function test_admin_can_install_a_custom_certificate_through_the_panel(): void
    {
        $this->actingAs(User::factory()->create());
        $domain = Domain::factory()->create(['domain' => 'secure.example.com']);
        [$certPem, $keyPem] = $this->generateKeyPair('secure.example.com');

        $this->mock(CaddyAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('available')->andReturnTrue();
            $mock->shouldReceive('installCertificate')->once()->andReturn(['ok' => true]);
        });

        Livewire::test(DomainSslPanel::class, ['domain' => $domain])
            ->set('certPem', $certPem)
            ->set('keyPem', $keyPem)
            ->call('installCustom')
            ->assertSet('error', null);

        $this->assertSame(Domain::SSL_MODE_CUSTOM, $domain->fresh()->ssl_mode);
        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.ssl.custom']);
    }

    public function test_switching_back_to_automatic_updates_the_domain(): void
    {
        $this->actingAs(User::factory()->create());
        $domain = Domain::factory()->create(['domain' => 'secure.example.com', 'ssl_mode' => Domain::SSL_MODE_CUSTOM]);

        $this->mock(CaddyAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('available')->andReturnTrue();
            $mock->shouldReceive('removeCertificate')->once()->andReturn(['ok' => true]);
        });

        Livewire::test(DomainSslPanel::class, ['domain' => $domain])
            ->call('useAuto')
            ->assertSet('error', null);

        $this->assertSame(Domain::SSL_MODE_AUTO, $domain->fresh()->ssl_mode);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function generateKeyPair(string $commonName): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => $commonName], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);

        return [(string) $certPem, (string) $keyPem];
    }
}
