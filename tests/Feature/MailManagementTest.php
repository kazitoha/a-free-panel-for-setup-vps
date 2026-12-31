<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageMail;
use App\Models\ComponentInstall;
use App\Models\User;
use App\Services\Operations\ServerSetup;
use App\Services\Operations\SetupAgent;
use App\Services\Support\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class MailManagementTest extends TestCase
{
    use RefreshDatabase;

    private function configureMailu(): void
    {
        config([
            'panel.mailu_api_url' => 'https://mail.example.test',
            'panel.mailu_api_token' => 'apitoken',
            'panel.mailu_web_url' => 'https://mail.example.test',
        ]);
    }

    private function fakeMailu(): void
    {
        Http::fake([
            'https://mail.example.test/api/v1/domain' => Http::response([
                ['name' => 'example.com', 'max_users' => -1],
            ], 200),
            'https://mail.example.test/api/v1/domain/example.com' => Http::response([
                'name' => 'example.com',
                'dns_mx' => '10 mail.example.com.',
                'dns_spf' => 'v=spf1 mx ~all',
                'dns_dkim' => 'mail._domainkey IN TXT "v=DKIM1; k=rsa; p=ABC"',
                'dns_dmarc' => 'v=DMARC1; p=quarantine',
            ], 200),
            'https://mail.example.test/api/v1/user' => function (Request $request) {
                if ($request->method() === 'POST') {
                    return Http::response(['code' => 200, 'message' => 'created'], 200);
                }

                return Http::response([
                    ['email' => 'info@example.com', 'quota_bytes' => 1048576000, 'quota_bytes_used' => 2048, 'enabled' => true, 'displayed_name' => 'Info'],
                    ['email' => 'other@elsewhere.test', 'enabled' => true],
                ], 200);
            },
            'https://mail.example.test/api/v1/user/*' => function (Request $request) {
                return Http::response(['code' => 200, 'message' => 'ok'], 200);
            },
            'https://mail.example.test/api/v1/alias' => function (Request $request) {
                if ($request->method() === 'POST') {
                    return Http::response(['code' => 200, 'message' => 'created'], 200);
                }

                return Http::response([
                    ['email' => 'sales@example.com', 'destination' => ['info@example.com']],
                    ['email' => 'other@elsewhere.test', 'destination' => ['x@elsewhere.test']],
                ], 200);
            },
            'https://mail.example.test/api/v1/alias/*' => Http::response(['code' => 200, 'message' => 'deleted'], 200),
        ]);
    }

    private function fakeSetup(bool $agentAvailable = true): void
    {
        $this->app->instance(ServerSetup::class, new class(app(SetupAgent::class), app(ActivityLogger::class), $agentAvailable) extends ServerSetup
        {
            public function __construct(
                SetupAgent $agent,
                ActivityLogger $activity,
                private bool $agentAvailable,
            ) {
                parent::__construct($agent, $activity);
            }

            public function isInstalled(string $component): bool
            {
                return false;
            }

            public function agentAvailable(): bool
            {
                return $this->agentAvailable;
            }
        });
    }

    public function test_page_shows_setup_notice_and_install_button_when_not_configured(): void
    {
        config([
            'app.url' => 'https://panel.example.test',
            'panel.mailu_api_url' => '',
            'panel.mailu_api_token' => '',
        ]);
        $this->fakeSetup();

        $this->actingAs(User::factory()->create());

        Livewire::test(ManageMail::class)
            ->assertSee('Mailu API is not configured')
            ->assertSee('Install mail system')
            ->assertSet('mailHostname', 'mail.example.test')
            ->assertSet('mailDomain', 'example.test');
    }

    public function test_install_mail_system_button_queues_a_mailu_install(): void
    {
        config([
            'panel.mailu_api_url' => '',
            'panel.mailu_api_token' => '',
        ]);
        $this->fakeSetup();

        $this->actingAs(User::factory()->create());

        Livewire::test(ManageMail::class)
            ->set('mailHostname', 'Mail.Example.com')
            ->set('mailDomain', 'Example.com')
            ->call('installMailu')
            ->assertHasNoErrors()
            ->assertNotified('Mailu install queued');

        $row = ComponentInstall::query()->sole();
        $this->assertSame('mailu', $row->component);
        $this->assertSame(ComponentInstall::STATUS_REQUESTED, $row->status);
        $this->assertSame([
            'mail_hostname' => 'mail.example.com',
            'mail_domain' => 'example.com',
        ], $row->options);
    }

    public function test_pending_mailu_install_replaces_the_install_button(): void
    {
        config([
            'panel.mailu_api_url' => '',
            'panel.mailu_api_token' => '',
        ]);
        $this->fakeSetup();

        ComponentInstall::query()->create([
            'component' => 'mailu',
            'status' => ComponentInstall::STATUS_RUNNING,
            'requested_by' => 'admin@example.com',
        ]);

        $this->actingAs(User::factory()->create());

        Livewire::test(ManageMail::class)
            ->assertSee('Installing…')
            ->assertDontSee('Install mail system');
    }

    public function test_page_lists_domains_mailboxes_aliases_and_dns_records(): void
    {
        $this->configureMailu();
        $this->fakeMailu();
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageMail::class)
            ->assertSet('domain', 'example.com')
            ->assertSee('v=spf1 mx ~all')
            ->assertSee('v=DMARC1; p=quarantine')
            ->assertSee('mail._domainkey')
            ->call('setTab', 'mailboxes')
            ->assertSee('info@example.com')
            ->assertDontSee('other@elsewhere.test')
            ->call('setTab', 'aliases')
            ->assertSee('sales@example.com');
    }

    public function test_admin_can_create_reset_and_delete_mailboxes(): void
    {
        $this->configureMailu();
        $this->fakeMailu();
        $this->actingAs(User::factory()->create());

        $page = Livewire::test(ManageMail::class)
            ->set('newUser.local', 'support')
            ->set('newUser.name', 'Support')
            ->set('newUser.password', 'super-secret-pass')
            ->set('newUser.quota_mb', 512)
            ->call('createUser')
            ->assertHasNoErrors();

        $this->assertSame('support@example.com', $page->get('credentials')['email']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://mail.example.test/api/v1/user'
            && $request['email'] === 'support@example.com'
            && $request['raw_password'] === 'super-secret-pass'
            && $request['quota_bytes'] === 512 * 1024 * 1024
            && $request->hasHeader('Authorization', 'Bearer apitoken'));

        $page->call('resetUserPassword', 'support@example.com')->assertHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === 'https://mail.example.test/api/v1/user/support%40example.com'
            && strlen((string) $request['raw_password']) >= 8);

        $page->call('deleteUser', 'support@example.com')->assertHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://mail.example.test/api/v1/user/support%40example.com');

        $this->assertDatabaseHas('activity_logs', ['event' => 'mail.user.create']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'mail.user.password']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'mail.user.delete']);
    }

    public function test_admin_can_create_and_delete_aliases(): void
    {
        $this->configureMailu();
        $this->fakeMailu();
        $this->actingAs(User::factory()->create());

        $page = Livewire::test(ManageMail::class)
            ->set('newAlias.local', 'team')
            ->set('newAlias.destinations', 'info@example.com, second@example.com')
            ->call('createAlias')
            ->assertHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://mail.example.test/api/v1/alias'
            && $request['email'] === 'team@example.com'
            && $request['destination'] === ['info@example.com', 'second@example.com']);

        $page->call('deleteAlias', 'sales@example.com')->assertHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://mail.example.test/api/v1/alias/sales%40example.com');

        $this->assertDatabaseHas('activity_logs', ['event' => 'mail.alias.create']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'mail.alias.delete']);
    }

    public function test_page_renders_the_cached_mail_queue_snapshot(): void
    {
        $this->configureMailu();
        $this->fakeMailu();
        $this->actingAs(User::factory()->create());

        Cache::put('mail.queue', [
            'available' => true,
            'output' => 'ABC123* 2048 Mon Dec 27 info@example.com',
            'error' => null,
            'at' => now()->toIso8601String(),
        ], 600);

        Livewire::test(ManageMail::class)
            ->call('setTab', 'queue')
            ->assertSee('ABC123* 2048 Mon Dec 27 info@example.com');
    }

    public function test_api_error_is_shown_instead_of_crashing(): void
    {
        $this->configureMailu();
        Http::fake([
            'https://mail.example.test/api/v1/*' => Http::response(['message' => 'Invalid authorization header'], 403),
        ]);
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageMail::class)
            ->assertSee('Invalid authorization header');
    }
}
