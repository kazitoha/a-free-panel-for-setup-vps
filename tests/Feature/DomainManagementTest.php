<?php

namespace Tests\Feature;

use App\Filament\Resources\Domains\Pages\CreateDomain;
use App\Filament\Resources\Domains\Pages\EditDomain;
use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Models\CaddyConfigChange;
use App\Models\Domain;
use App\Models\User;
use App\Services\Domains\DomainManager;
use App\Services\Operations\PackageUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DomainManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-domains-'.bin2hex(random_bytes(6));
        $this->directory = $this->base.'/caddy';
        mkdir($this->directory, 0755, true);

        file_put_contents($this->directory.'/Caddyfile', "{\n\tadmin off\n}\n");

        config([
            'panel.caddy_config_path' => $this->directory,
            'panel.caddy_drafts_path' => $this->base.'/drafts',
            'panel.domain_roots' => ['/var/www'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_admin_can_add_a_laravel_domain_and_queue_caddy_changes(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'example.com',
                'type' => Domain::TYPE_LARAVEL,
                'document_root' => '/var/www/example.com/public',
                'php_version' => '8.4',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $domain = Domain::query()->sole();
        $this->assertSame('example.com', $domain->domain);
        $this->assertSame('/var/www/example.com/public', $domain->document_root);
        $this->assertSame('8.4', $domain->php_version);

        $changes = CaddyConfigChange::query()->orderBy('id')->get();
        $this->assertCount(2, $changes);

        $managed = $changes[0];
        $this->assertSame($this->directory.'/panel-domains.caddy', $managed->target_path);
        $this->assertSame('requested', $managed->status);
        $this->assertSame($admin->email, $managed->requested_by);

        $managedDraft = (string) file_get_contents($managed->draft_path);
        $this->assertStringContainsString('example.com {', $managedDraft);
        $this->assertStringContainsString('root * /var/www/example.com/public', $managedDraft);
        $this->assertStringContainsString('php_fastcgi unix//run/php/php8.4-fpm.sock', $managedDraft);

        $caddyfile = $changes[1];
        $this->assertSame($this->directory.'/Caddyfile', $caddyfile->target_path);
        $this->assertStringContainsString('import panel-domains.caddy', (string) file_get_contents($caddyfile->draft_path));
        $this->assertStringContainsString('admin off', (string) file_get_contents($caddyfile->draft_path));

        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.create']);
    }

    public function test_proxy_domain_renders_reverse_proxy_and_clears_document_root(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'app.example.com',
                'type' => Domain::TYPE_PROXY,
                'proxy_target' => 'http://127.0.0.1:3000',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $domain = Domain::query()->sole();
        $this->assertSame(Domain::TYPE_PROXY, $domain->type);
        $this->assertNull($domain->document_root);
        $this->assertNull($domain->php_version);
        $this->assertSame('http://127.0.0.1:3000', $domain->proxy_target);

        $draft = (string) file_get_contents(CaddyConfigChange::query()->orderBy('id')->firstOrFail()->draft_path);
        $this->assertStringContainsString("app.example.com {\n    encode zstd gzip\n    reverse_proxy http://127.0.0.1:3000\n", $draft);
        $this->assertStringContainsString('output file /var/log/caddy/app.example.com.log', $draft);
        $this->assertStringNotContainsString('php_fastcgi', $draft);
    }

    public function test_invalid_domain_and_document_root_are_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'not a domain',
                'type' => Domain::TYPE_LARAVEL,
                'document_root' => '/etc/passwd',
                'php_version' => '8.4',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['domain', 'document_root']);

        $this->assertSame(0, Domain::query()->count());
        $this->assertSame(0, CaddyConfigChange::query()->count());
    }

    public function test_duplicate_domain_is_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        Domain::factory()->create(['domain' => 'example.com']);

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'example.com',
                'type' => Domain::TYPE_STATIC,
                'document_root' => '/var/www/example.com',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['domain']);

        $this->assertSame(1, Domain::query()->count());
    }

    public function test_second_change_before_apply_updates_the_pending_draft_instead_of_queueing_again(): void
    {
        $this->actingAs(User::factory()->create());

        $this->createDomainThroughForm('one.example.com', '/var/www/one.example.com/public');
        $this->createDomainThroughForm('two.example.com', '/var/www/two.example.com/public');

        $this->assertSame(2, CaddyConfigChange::query()->count());
        $this->assertSame(1, CaddyConfigChange::query()->where('target_path', $this->directory.'/panel-domains.caddy')->count());
        $this->assertSame(1, CaddyConfigChange::query()->where('target_path', $this->directory.'/Caddyfile')->count());

        $managed = CaddyConfigChange::query()->where('target_path', $this->directory.'/panel-domains.caddy')->sole();
        $draft = (string) file_get_contents($managed->draft_path);

        $this->assertStringContainsString('one.example.com {', $draft);
        $this->assertStringContainsString('two.example.com {', $draft);
    }

    public function test_deactivating_a_domain_removes_it_from_the_generated_config(): void
    {
        $this->actingAs(User::factory()->create());

        $domain = $this->createDomainThroughForm('example.com', '/var/www/example.com/public');

        Livewire::test(EditDomain::class, ['record' => $domain->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($domain->fresh()->is_active);

        $managed = CaddyConfigChange::query()->where('target_path', $this->directory.'/panel-domains.caddy')->sole();
        $draft = (string) file_get_contents($managed->draft_path);

        $this->assertStringNotContainsString('example.com {', $draft);
    }

    public function test_deleting_a_domain_queues_a_config_without_that_block(): void
    {
        $this->actingAs(User::factory()->create());

        $domain = $this->createDomainThroughForm('example.com', '/var/www/example.com/public');

        Livewire::test(ListDomains::class)
            ->callTableAction('delete', $domain);

        $this->assertSame(0, Domain::query()->count());

        $managed = CaddyConfigChange::query()->where('target_path', $this->directory.'/panel-domains.caddy')->sole();
        $this->assertStringNotContainsString('example.com {', (string) file_get_contents($managed->draft_path));
    }

    public function test_existing_import_line_does_not_queue_a_caddyfile_change(): void
    {
        $this->actingAs(User::factory()->create());

        file_put_contents(
            $this->directory.'/Caddyfile',
            "{\n\tadmin off\n}\n\nimport panel-domains.caddy\n",
        );

        $this->createDomainThroughForm('example.com', '/var/www/example.com/public');

        $this->assertSame(1, CaddyConfigChange::query()->count());
        $this->assertSame(
            $this->directory.'/panel-domains.caddy',
            CaddyConfigChange::query()->sole()->target_path,
        );
    }

    public function test_render_rejects_an_unsafe_proxy_target(): void
    {
        $factory = Domain::factory();
        $factory = $factory->proxy("http://127.0.0.1:3000\n}\nmalicious {");
        $created = $factory->create();
        $this->assertModelExists($created);

        $this->expectException(RuntimeException::class);

        app(DomainManager::class)->render();
    }

    public function test_operators_cannot_access_or_manage_domains(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)->get('/admin/domains')->assertForbidden();
        $this->actingAs($operator)->get('/admin/domains/create')->assertForbidden();

        $this->assertTrue(Gate::forUser($operator)->denies('create', Domain::class));
        $this->assertTrue(Gate::forUser(User::factory()->create())->allows('create', Domain::class));
    }

    private function createDomainThroughForm(string $domain, string $documentRoot): Domain
    {
        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => $domain,
                'type' => Domain::TYPE_LARAVEL,
                'document_root' => $documentRoot,
                'php_version' => (string) app(PackageUpdates::class)->currentPhpSeries(),
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        return Domain::query()->where('domain', $domain)->sole();
    }
}
