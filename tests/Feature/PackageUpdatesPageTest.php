<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageUpdates;
use App\Models\PackageUpdate;
use App\Models\User;
use App\Services\Operations\PackageUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PackageUpdatesPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_updates_page_loads(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/updates')->assertOk();
    }

    public function test_it_lists_allowlisted_and_phpmyadmin_rows(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeUpdates();

        Livewire::test(ManageUpdates::class)
            ->call('setTab', 'packages')
            ->assertOk()
            ->assertSee('caddy')
            ->assertSee('mysql-server-8.0')
            ->assertSee('phpmyadmin')
            ->assertSee('System package (no one-click row action)')
            ->assertSee('Update all');
    }

    public function test_it_queues_one_package_and_refuses_duplicates(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeUpdates();

        Livewire::test(ManageUpdates::class)
            ->call('requestUpgrade', 'caddy')
            ->assertHasNoErrors();

        Livewire::test(ManageUpdates::class)
            ->call('requestUpgrade', 'caddy');

        $this->assertSame(1, PackageUpdate::query()->where('package', 'caddy')->count());
        $this->assertSame('requested', PackageUpdate::query()->first()?->status);
    }

    public function test_update_all_queues_one_system_upgrade_and_phpmyadmin(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeUpdates();

        Livewire::test(ManageUpdates::class)
            ->call('requestAllUpgrades')
            ->assertHasNoErrors();

        $this->assertEqualsCanonicalizing(
            ['system-packages', 'phpmyadmin'],
            PackageUpdate::query()->pluck('package')->all(),
        );
    }

    public function test_the_scheduler_routes_the_system_package_row_to_the_system_upgrade(): void
    {
        PackageUpdate::query()->create([
            'package' => 'system-packages',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        $service = new class extends PackageUpdates
        {
            /** @var list<string> */
            public array $calls = [];

            public function systemUpgrade(): array
            {
                $this->calls[] = 'system-upgrade';

                return ['ok' => true, 'exit_code' => 0, 'output' => 'done'];
            }

            public function upgrade(string $package): array
            {
                $this->calls[] = $package;

                return ['ok' => true, 'exit_code' => 0, 'output' => 'done'];
            }
        };

        $this->assertSame(1, $service->runRequested());
        $this->assertSame(['system-upgrade'], $service->calls);
        $this->assertSame('success', PackageUpdate::query()->first()?->status);
    }

    public function test_the_table_renders_no_updates(): void
    {
        $this->actingAs(User::factory()->create());
        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function upgradable(): array
            {
                return [];
            }

            public function phpMyAdminUpdate(): array
            {
                return [];
            }
        });

        Livewire::test(ManageUpdates::class)
            ->call('setTab', 'packages')
            ->assertOk()
            ->assertSee('No updates available');
    }

    /**
     * A service that reports three rows: one allowlisted apt package, one that
     * is not allowlisted, and the phpMyAdmin tarball.
     */
    private function fakeUpdates(): void
    {
        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function upgradable(): array
            {
                return [
                    ['name' => 'caddy', 'source' => 'noble', 'current' => '2.9.1', 'new' => '2.10.0'],
                    ['name' => 'mysql-server-8.0', 'source' => 'noble-updates', 'current' => '8.0.45', 'new' => '8.0.46'],
                    ['name' => 'nginx', 'source' => 'noble', 'current' => '1.24.0', 'new' => '1.24.1'],
                ];
            }

            public function phpMyAdminUpdate(): array
            {
                return [[
                    'name' => 'phpmyadmin',
                    'source' => 'tarball',
                    'current' => '5.2.1',
                    'new' => '5.2.3',
                ]];
            }

            public function agentAvailable(): bool
            {
                return true;
            }

            public function canUpgrade(string $package): bool
            {
                return in_array($package, ['caddy', 'mysql-server-8.0', 'phpmyadmin'], true);
            }
        });
    }
}
