<?php

namespace Tests\Feature;

use App\Filament\Pages\ManagePhpVersions;
use App\Models\Domain;
use App\Models\PackageUpdate;
use App\Models\User;
use App\Services\Operations\PackageUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class PhpVersionsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_renders_when_command_execution_is_disabled(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->assertOk()
            ->assertSee('Installed PHP versions')
            ->call('setTab', 'install')
            ->assertSee('Install a new PHP version');
    }

    public function test_it_lists_available_versions_with_installed_ones_disabled(): void
    {
        Cache::put('package.php.available', ['7.4', '8.3', '8.4', '8.5', '8.6']);

        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->call('setTab', 'install')
            ->assertOk()
            ->assertSee('Select a PHP version')
            ->assertSeeHtml('<option value="7.4">PHP 7.4</option>')
            ->assertSeeHtml('<option value="8.3">PHP 8.3</option>')
            ->assertSeeHtml('<option value="8.4" disabled>PHP 8.4 — Installed</option>')
            ->assertSeeHtml('<option value="8.6">PHP 8.6</option>')
            ->assertDontSeeHtml('<option value="8.4">PHP 8.4</option>');
    }

    public function test_it_queues_a_php_install(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->set('installVersion', '8.6')
            ->call('queueInstall')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('package_updates', [
            'package' => 'php8.6',
            'status' => 'requested',
        ]);
    }

    public function test_it_queues_an_older_php_series_from_the_repository_list(): void
    {
        Cache::put('package.php.available', ['7.4', '8.4']);

        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->call('setTab', 'install')
            ->set('installVersion', '7.4')
            ->call('queueInstall')
            ->assertHasNoErrors()
            ->call('setTab', 'jobs')
            ->assertSee('PHP7.4');

        $this->assertDatabaseHas('package_updates', [
            'package' => 'php7.4',
            'status' => 'requested',
        ]);
    }

    public function test_an_installed_series_cannot_be_queued_again(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->set('installVersion', '8.4')
            ->call('queueInstall')
            ->assertNotified('PHP 8.4 is already installed');

        $this->assertSame(0, PackageUpdate::query()->count());
    }

    public function test_it_rejects_an_invalid_version(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->set('installVersion', 'latest')
            ->call('queueInstall');

        Livewire::test(ManagePhpVersions::class)
            ->set('installVersion', '')
            ->call('queueInstall');

        $this->assertSame(0, PackageUpdate::query()->count());
    }

    public function test_it_normalizes_the_entered_version(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->set('installVersion', 'PHP 8.6')
            ->call('queueInstall')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('package_updates', [
            'package' => 'php8.6',
            'status' => 'requested',
        ]);
    }

    public function test_it_queues_an_unused_non_current_php_series_for_uninstall(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUninstallVersions();

        Livewire::test(ManagePhpVersions::class)
            ->assertOk()
            ->assertSee('Uninstall')
            ->call('uninstallSeries', '7.4')
            ->assertNotified('PHP 7.4 uninstall queued');

        $this->assertDatabaseHas('package_updates', [
            'package' => 'php-uninstall-7.4',
            'status' => 'requested',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'php.uninstall',
            'description' => 'Queued the uninstall of PHP 7.4',
        ]);
    }

    public function test_it_refuses_to_uninstall_the_current_php_series(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUninstallVersions();

        Livewire::test(ManagePhpVersions::class)
            ->call('uninstallSeries', '8.4')
            ->assertNotified('Cannot uninstall PHP 8.4');

        $this->assertDatabaseMissing('package_updates', [
            'package' => 'php-uninstall-8.4',
        ]);
    }

    public function test_it_refuses_to_uninstall_a_series_used_by_an_inactive_domain(): void
    {
        Domain::factory()->inactive()->create([
            'type' => Domain::TYPE_PHP,
            'php_version' => '7.4',
        ]);

        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUninstallVersions();

        Livewire::test(ManagePhpVersions::class)
            ->call('uninstallSeries', '7.4')
            ->assertNotified('Cannot uninstall PHP 7.4');

        $this->assertDatabaseMissing('package_updates', [
            'package' => 'php-uninstall-7.4',
        ]);
    }

    public function test_the_package_worker_rechecks_domain_usage_before_uninstalling(): void
    {
        Domain::factory()->create([
            'php_version' => '7.4',
        ]);

        $this->fakeServiceWithUninstallVersions();

        $result = app(PackageUpdates::class)->upgrade('php-uninstall-7.4');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('configured to use it', $result['output']);
    }

    public function test_it_shows_php_uninstall_jobs_in_history(): void
    {
        PackageUpdate::query()->create([
            'package' => 'php-uninstall-7.4',
            'requested_by' => 'admin@example.com',
            'status' => 'success',
            'exit_code' => 0,
        ]);

        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUninstallVersions();

        Livewire::test(ManagePhpVersions::class)
            ->call('setTab', 'jobs')
            ->assertOk()
            ->assertSee('Recent PHP jobs')
            ->assertSee('PHP 7.4 — uninstalled');
    }

    public function test_it_refuses_to_uninstall_while_a_php_package_operation_is_pending(): void
    {
        PackageUpdate::query()->create([
            'package' => 'php7.4-fpm',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUninstallVersions();

        Livewire::test(ManagePhpVersions::class)
            ->call('uninstallSeries', '7.4')
            ->assertNotified('PHP 7.4 already has a queued package operation');

        $this->assertSame(1, PackageUpdate::query()->count());
    }

    public function test_it_refuses_a_series_the_repositories_do_not_carry(): void
    {
        Cache::put('package.php.available', ['8.1', '8.2', '8.3', '8.4', '8.5', '8.6']);

        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->set('installVersion', '8.7')
            ->call('queueInstall')
            ->assertNotified('PHP 8.7 is not in the apt repositories yet');

        $this->assertSame(0, PackageUpdate::query()->count());
    }

    private function fakeService(): void
    {
        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function canRunCommands(): bool
            {
                return false;
            }

            public function agentAvailable(): bool
            {
                return true;
            }

            public function phpVersions(): array
            {
                return ['8.4'];
            }
        });
    }

    private function fakeServiceWithUninstallVersions(): void
    {
        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function canRunCommands(): bool
            {
                return false;
            }

            public function agentAvailable(): bool
            {
                return true;
            }

            public function phpVersions(): array
            {
                return ['7.4', '8.4'];
            }

            public function currentPhpSeries(): ?string
            {
                return '8.4';
            }
        });
    }

    private function fakeServiceWithUpdates(): void
    {
        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function canRunCommands(): bool
            {
                return false;
            }

            public function agentAvailable(): bool
            {
                return true;
            }

            public function phpVersions(): array
            {
                return ['8.2', '8.4'];
            }

            public function upgradable(): array
            {
                return [
                    ['name' => 'php8.2-cli', 'source' => 'noble', 'current' => '8.2.1', 'new' => '8.2.2'],
                    ['name' => 'php8.2-fpm', 'source' => 'noble', 'current' => '8.2.1', 'new' => '8.2.2'],
                    ['name' => 'php8.4-fpm', 'source' => 'noble', 'current' => '8.4.1', 'new' => '8.4.1'],
                    ['name' => 'nginx', 'source' => 'noble', 'current' => '1.24', 'new' => '1.25'],
                ];
            }

            public function canUpgrade(string $package): bool
            {
                return str_starts_with($package, 'php8.2-');
            }
        });
    }

    public function test_it_counts_patch_updates_per_installed_series(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUpdates();

        Livewire::test(ManagePhpVersions::class)
            ->assertSee('2 available')
            ->assertSee('Up to date')
            ->assertSee('Update 2');
    }

    public function test_it_queues_every_patch_upgrade_of_a_series(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUpdates();

        Livewire::test(ManagePhpVersions::class)
            ->call('updateSeries', '8.2')
            ->assertHasNoErrors();

        $this->assertEqualsCanonicalizing(
            ['php8.2-cli', 'php8.2-fpm'],
            PackageUpdate::query()->pluck('package')->all(),
        );
    }

    public function test_an_already_queued_series_is_not_queued_twice(): void
    {
        PackageUpdate::query()->create([
            'package' => 'php8.2-cli',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        $this->actingAs(User::factory()->create());
        $this->fakeServiceWithUpdates();

        Livewire::test(ManagePhpVersions::class)
            ->assertSee('Queued');

        Livewire::test(ManagePhpVersions::class)
            ->call('updateSeries', '8.2')
            ->assertNotified('1 PHP 8.2 upgrade queued');

        $this->assertSame(1, PackageUpdate::query()->where('package', 'php8.2-cli')->count());
        $this->assertSame(1, PackageUpdate::query()->where('package', 'php8.2-fpm')->count());
    }
}
