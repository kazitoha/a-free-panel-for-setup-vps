<?php

namespace Tests\Feature;

use App\Models\AppInstall;
use App\Models\Domain;
use App\Models\User;
use App\Services\Domains\AppInstaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class AppInstallerTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-app-'.bin2hex(random_bytes(5));
        mkdir($this->base.'/www', 0755, true);
        mkdir($this->base.'/caddy', 0755, true);
        file_put_contents($this->base.'/caddy/Caddyfile', "{\n\tadmin off\n}\n");

        config([
            'panel.domain_roots' => [$this->base.'/www'],
            'panel.caddy_config_path' => $this->base.'/caddy',
            'panel.caddy_drafts_path' => $this->base.'/drafts',
            'panel.domain_backup_path' => $this->base.'/backups',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_request_rejects_duplicate_domains_and_unknown_templates(): void
    {
        $user = User::factory()->create();
        Domain::factory()->create(['domain' => 'taken.example.com']);
        $installer = app(AppInstaller::class);

        try {
            $installer->request('static', 'taken.example.com', [], $user->getKey());
            $this->fail('Expected duplicate domain rejection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $installer->request('unknown', 'new.example.com', [], $user->getKey());
    }

    public function test_static_template_creates_domain_files_and_caddy_draft(): void
    {
        $user = User::factory()->create();
        $installer = app(AppInstaller::class);

        $install = $installer->request('static', 'static.example.com', [
            'create_dns' => false,
            'create_database' => false,
        ], $user->getKey());

        $this->assertSame('requested', $install->status);
        $this->assertSame(1, $installer->runPending());
        $install->refresh();

        $this->assertSame('success', $install->status, (string) $install->message);
        $this->assertNotNull($install->domain_id);
        $this->assertFileExists($this->base.'/www/static.example.com/index.html');

        $domain = Domain::query()->where('domain', 'static.example.com')->firstOrFail();
        $this->assertSame(Domain::TYPE_STATIC, $domain->type);
        $this->assertSame($this->base.'/www/static.example.com', $domain->document_root);

        $contents = implode("\n", array_map('file_get_contents', glob($this->base.'/drafts/*') ?: []));
        $this->assertStringContainsString('static.example.com', $contents);
    }

    public function test_wordpress_without_database_fails_cleanly(): void
    {
        $user = User::factory()->create();
        $installer = app(AppInstaller::class);
        $install = AppInstall::query()->create([
            'template' => 'wordpress',
            'domain' => 'wp.example.com',
            'document_root' => $this->base.'/www/wp.example.com',
            'app_root' => $this->base.'/www/wp.example.com',
            'php_version' => '8.4',
            'create_dns' => false,
            'status' => 'requested',
            'requested_by' => $user->getKey(),
        ]);

        $this->assertFalse($installer->install($install));
        $install->refresh();

        $this->assertSame('failed', $install->status);
        $this->assertStringContainsString('needs a database', (string) $install->message);
    }

    private function latestDraft(): string
    {
        $drafts = glob($this->base.'/drafts/*') ?: [];
        sort($drafts);

        return (string) end($drafts);
    }
}
