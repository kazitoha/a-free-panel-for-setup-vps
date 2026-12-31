<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Pages\Setup;
use App\Models\ComponentInstall;
use App\Models\PanelMeta;
use App\Models\User;
use App\Services\Operations\ServerSetup;
use App\Services\Operations\SetupAgent;
use App\Services\Support\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class SetupPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $installed
     */
    private function fakeSetup(array $installed = ['mysql', 'phpmyadmin'], bool $agentAvailable = true): void
    {
        $this->app->instance(ServerSetup::class, new class(app(SetupAgent::class), app(ActivityLogger::class), $installed, $agentAvailable) extends ServerSetup
        {
            /**
             * @param  list<string>  $installed
             */
            public function __construct(
                SetupAgent $agent,
                ActivityLogger $activity,
                private array $installed,
                private bool $agentAvailable,
            ) {
                parent::__construct($agent, $activity);
            }

            public function isInstalled(string $component): bool
            {
                return in_array($component, $this->installed, true);
            }

            public function agentAvailable(): bool
            {
                return $this->agentAvailable;
            }
        });
    }

    public function test_first_admin_login_is_redirected_to_the_setup_page(): void
    {
        User::factory()->create([
            'email' => 'admin@example.test',
            'password' => 'secret-password',
        ]);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@example.test', 'password' => 'secret-password'])
            ->call('authenticate')
            ->assertRedirect(Setup::getUrl());

        $this->assertNull(PanelMeta::get(ServerSetup::ONBOARDING_KEY));
    }

    public function test_setup_page_lists_components_and_marks_installed_ones(): void
    {
        $this->fakeSetup();
        $this->actingAs(User::factory()->create());

        Livewire::test(Setup::class)
            ->assertOk()
            ->assertSee('Server setup')
            ->assertSee('System components')
            ->assertSee('MySQL')
            ->assertSee('phpMyAdmin')
            ->assertSee('fail2ban')
            ->assertSee('Mailu')
            ->assertSee('Installed')
            ->assertSee('Not installed')
            ->assertSee('Install');

        $this->assertSame('1', PanelMeta::get(ServerSetup::ONBOARDING_KEY));
    }

    public function test_install_button_queues_a_component_install(): void
    {
        $this->fakeSetup();
        $this->actingAs(User::factory()->create());

        Livewire::test(Setup::class)
            ->call('install', 'fail2ban')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('component_installs', [
            'component' => 'fail2ban',
            'status' => ComponentInstall::STATUS_REQUESTED,
        ]);
        $this->assertDatabaseHas('activity_logs', ['event' => 'setup.request']);
    }

    public function test_an_installed_component_cannot_be_queued_again(): void
    {
        $this->fakeSetup();
        $this->actingAs(User::factory()->create());

        Livewire::test(Setup::class)
            ->call('install', 'mysql')
            ->assertNotified('Could not queue the install');

        $this->assertSame(0, ComponentInstall::query()->count());

        $this->expectException(RuntimeException::class);
        app(ServerSetup::class)->request('mysql', 'admin@example.com');
    }

    public function test_mailu_install_accepts_a_hostname_and_domain(): void
    {
        $this->fakeSetup();
        $this->actingAs(User::factory()->create());

        Livewire::test(Setup::class)
            ->set('mailHostname', 'Mail.Example.com')
            ->set('mailDomain', 'Example.com')
            ->call('installMailu')
            ->assertHasNoErrors();

        $row = ComponentInstall::query()->sole();
        $this->assertSame('mailu', $row->component);
        $this->assertSame([
            'mail_hostname' => 'mail.example.com',
            'mail_domain' => 'example.com',
        ], $row->options);
    }

    public function test_mailu_install_rejects_an_invalid_hostname(): void
    {
        $this->fakeSetup();
        $this->actingAs(User::factory()->create());

        Livewire::test(Setup::class)
            ->set('mailHostname', 'not a hostname')
            ->call('installMailu')
            ->assertNotified('Could not queue Mailu');

        $this->assertSame(0, ComponentInstall::query()->count());
    }

    public function test_missing_helper_is_reported_and_nothing_is_queued(): void
    {
        $this->fakeSetup(agentAvailable: false);
        $this->actingAs(User::factory()->create());

        Livewire::test(Setup::class)
            ->call('install', 'fail2ban')
            ->assertNotified('Component installer helper is missing');

        $this->assertSame(0, ComponentInstall::query()->count());
    }

    public function test_scheduler_runs_a_queued_component_install(): void
    {
        $row = ComponentInstall::query()->create([
            'component' => 'mysql',
            'status' => ComponentInstall::STATUS_REQUESTED,
            'requested_by' => 'admin@example.com',
        ]);

        $this->mock(SetupAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('install')->once()->with('mysql', [])->andReturn([
                'ok' => true,
                'exit_code' => 0,
                'output' => 'MySQL installed',
            ]);
        });

        $this->artisan('setup:run')->assertSuccessful();

        $row->refresh();
        $this->assertSame(ComponentInstall::STATUS_SUCCESS, $row->status);
        $this->assertSame(0, $row->exit_code);
        $this->assertSame('MySQL installed', $row->output);
        $this->assertNotNull($row->started_at);
        $this->assertNotNull($row->completed_at);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'setup.run',
            'subject_type' => ComponentInstall::class,
            'subject_id' => $row->id,
        ]);
    }

    public function test_failed_component_install_is_recorded(): void
    {
        $row = ComponentInstall::query()->create([
            'component' => 'powerdns',
            'status' => ComponentInstall::STATUS_REQUESTED,
            'requested_by' => 'admin@example.com',
        ]);

        $this->mock(SetupAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('install')->once()->with('powerdns', [])->andThrow(new RuntimeException('apt failed'));
        });

        $this->artisan('setup:run')->assertFailed();

        $row->refresh();
        $this->assertSame(ComponentInstall::STATUS_FAILED, $row->status);
        $this->assertSame('apt failed', $row->output);
    }

    public function test_operator_cannot_open_the_setup_page(): void
    {
        $this->actingAs(User::factory()->operator()->create())
            ->get(Setup::getUrl())
            ->assertForbidden();
    }
}
