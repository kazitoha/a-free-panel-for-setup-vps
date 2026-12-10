<?php

namespace Tests\Feature;

use App\Filament\Pages\ManagePhpVersions;
use App\Models\PackageUpdate;
use App\Models\User;
use App\Services\PackageUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertSee('Install a new PHP version')
            ->assertSee('Installed PHP versions');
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

    public function test_it_rejects_an_invalid_version(): void
    {
        $this->actingAs(User::factory()->create());
        $this->fakeService();

        Livewire::test(ManagePhpVersions::class)
            ->set('installVersion', '8.6.1')
            ->call('queueInstall');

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
        });
    }
}
