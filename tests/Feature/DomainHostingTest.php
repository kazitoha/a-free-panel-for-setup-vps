<?php

namespace Tests\Feature;

use App\Filament\Resources\Domains\Pages\CreateDomain;
use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class DomainHostingTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $caddyDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-hosting-'.bin2hex(random_bytes(6));
        $this->caddyDir = $this->base.'/caddy';

        mkdir($this->caddyDir, 0755, true);
        mkdir($this->base.'/www', 0755, true);
        file_put_contents($this->caddyDir.'/Caddyfile', "{\n\tadmin off\n}\n");

        config([
            'panel.caddy_config_path' => $this->caddyDir,
            'panel.caddy_drafts_path' => $this->base.'/drafts',
            'panel.domain_roots' => [$this->base.'/www'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    private function laravelDomain(string $name, array $attributes = []): Domain
    {
        $root = $this->base.'/www/'.$name;
        mkdir($root.'/public', 0755, true);
        file_put_contents(
            $root.'/artisan',
            '<?php echo "artisan:".implode(" ", array_slice($argv, 1));'
        );

        return Domain::factory()->create(array_merge([
            'domain' => $name.'.example.com',
            'type' => Domain::TYPE_LARAVEL,
            'document_root' => $root.'/public',
            'php_version' => '8.4',
        ], $attributes));
    }

    public function test_scheduler_command_runs_enabled_laravel_domains(): void
    {
        $domain = $this->laravelDomain('app', ['scheduler_enabled' => true]);

        $this->artisan('domains:scheduler')->assertSuccessful();

        $domain->refresh();
        $state = $domain->runtime_state['scheduler'];

        $this->assertSame('success', $state['status']);
        $this->assertSame(0, $state['exit_code']);
        $this->assertStringContainsString('artisan:schedule:run', $state['output']);
        $this->assertNotNull($state['at']);
    }

    public function test_scheduler_command_ignores_disabled_and_non_laravel_domains(): void
    {
        $disabled = $this->laravelDomain('disabled', ['scheduler_enabled' => false]);

        $phpSite = Domain::factory()->create([
            'domain' => 'site.example.com',
            'type' => Domain::TYPE_PHP,
            'document_root' => $this->base.'/www/site',
            'php_version' => '8.4',
            'scheduler_enabled' => true,
        ]);

        $this->artisan('domains:scheduler')->assertSuccessful();

        $this->assertNull($disabled->fresh()->runtime_state);
        $this->assertNull($phpSite->fresh()->runtime_state);
    }

    public function test_missing_artisan_marks_the_runtime_as_failed(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'empty.example.com',
            'type' => Domain::TYPE_LARAVEL,
            'document_root' => $this->base.'/www/empty/public',
            'php_version' => '8.4',
            'scheduler_enabled' => true,
        ]);

        $this->artisan('domains:scheduler')->assertSuccessful();

        $state = $domain->fresh()->runtime_state['scheduler'];

        $this->assertSame('failed', $state['status']);
        $this->assertNull($state['exit_code']);
        $this->assertStringContainsString('No artisan file found', $state['output']);
    }

    public function test_worker_command_drains_the_queue_with_a_bounded_run(): void
    {
        $domain = $this->laravelDomain('worker', ['queue_worker_enabled' => true]);

        $this->artisan('domains:worker')->assertSuccessful();

        $state = $domain->fresh()->runtime_state['worker'];

        $this->assertSame('success', $state['status']);
        $this->assertStringContainsString(
            'artisan:queue:work --stop-when-empty --max-time=25 --tries=3',
            $state['output']
        );
    }

    public function test_queued_deploy_runs_inside_the_app_root_and_is_audited(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);

        $domain = $this->laravelDomain('deploy', [
            'deploy_command' => 'echo deployed > marker.txt && pwd',
            'deploy_requested_at' => now(),
            'deploy_requested_by' => $admin->email,
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $domain->refresh();
        $root = $domain->resolvedAppRoot();

        $this->assertSame('success', $domain->deploy_status);
        $this->assertSame(0, $domain->deploy_exit_code);
        $this->assertNull($domain->deploy_requested_at);
        $this->assertNotNull($domain->deploy_started_at);
        $this->assertNotNull($domain->deploy_finished_at);
        $this->assertNotNull($domain->deploy_duration_ms);
        $this->assertFileExists($root.'/marker.txt');
        $this->assertStringContainsString($root, (string) $domain->deploy_output);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'domain.deploy',
            'actor' => $admin->email,
            'subject_id' => $domain->getKey(),
        ]);
    }

    public function test_failed_deploy_records_exit_code_and_output(): void
    {
        $domain = $this->laravelDomain('broken', [
            'deploy_command' => 'echo boom; exit 3',
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $domain->refresh();

        $this->assertSame('failed', $domain->deploy_status);
        $this->assertSame(3, $domain->deploy_exit_code);
        $this->assertStringContainsString('boom', (string) $domain->deploy_output);
    }

    public function test_deploy_without_an_app_root_fails_instead_of_running_in_the_panel(): void
    {
        $marker = $this->base.'/should-not-exist';

        $domain = Domain::factory()->proxy()->create([
            'domain' => 'node.example.com',
            'app_root' => null,
            'deploy_command' => 'touch '.$marker,
            'deploy_requested_at' => now(),
        ]);

        $this->artisan('domains:deploy')->assertSuccessful();

        $domain->refresh();

        $this->assertSame('failed', $domain->deploy_status);
        $this->assertNull($domain->deploy_exit_code);
        $this->assertStringContainsString('application root is not set', (string) $domain->deploy_output);
        $this->assertFileDoesNotExist($marker);
    }

    public function test_admin_can_save_runtime_and_deploy_settings_through_the_form(): void
    {
        $this->actingAs(User::factory()->create());

        $root = $this->base.'/www/form.example.com';

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'form.example.com',
                'type' => Domain::TYPE_LARAVEL,
                'document_root' => $root.'/public',
                'app_root' => $root,
                'php_version' => '8.4',
                'scheduler_enabled' => true,
                'queue_worker_enabled' => true,
                'deploy_command' => 'git pull --ff-only && php artisan migrate --force',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $domain = Domain::query()->sole();

        $this->assertSame($root, $domain->app_root);
        $this->assertTrue($domain->scheduler_enabled);
        $this->assertTrue($domain->queue_worker_enabled);
        $this->assertSame('git pull --ff-only && php artisan migrate --force', $domain->deploy_command);
    }

    public function test_non_laravel_sites_never_enable_the_laravel_runtime(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'static.example.com',
                'type' => Domain::TYPE_STATIC,
                'document_root' => $this->base.'/www/static.example.com',
                'scheduler_enabled' => true,
                'queue_worker_enabled' => true,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $domain = Domain::query()->sole();

        $this->assertFalse($domain->scheduler_enabled);
        $this->assertFalse($domain->queue_worker_enabled);
    }

    public function test_proxy_deploy_requires_an_app_root_and_rejects_unsafe_paths(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'proxy.example.com',
                'type' => Domain::TYPE_PROXY,
                'proxy_target' => 'http://127.0.0.1:3000',
                'app_root' => '/etc',
                'deploy_command' => 'git pull',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['app_root']);

        $this->assertSame(0, Domain::query()->count());
    }

    public function test_deploy_action_queues_the_domain_deploy(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);

        $domain = $this->laravelDomain('action', [
            'deploy_command' => 'echo deploy',
        ]);

        Livewire::test(ListDomains::class)
            ->callTableAction('deploy', $domain)
            ->assertHasNoTableActionErrors();

        $domain->refresh();

        $this->assertSame('queued', $domain->deploy_status);
        $this->assertNotNull($domain->deploy_requested_at);
        $this->assertSame($admin->email, $domain->deploy_requested_by);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'domain.deploy.request',
            'actor' => $admin->email,
            'subject_id' => $domain->getKey(),
        ]);
    }
}
