<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageDatabases;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DatabasePagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_databases_management_tab_loads_by_default(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/databases')
            ->assertOk()
            ->assertSee('Databases & users')
            ->assertSee('Create database');
    }

    public function test_database_health_tab_loads(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/databases?tab=health')
            ->assertOk()
            ->assertSee('Read-only database access is not configured');
    }

    public function test_database_browse_tab_loads(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/databases?tab=browse')
            ->assertOk();
    }

    public function test_database_tabs_switch_and_reject_unknown_tabs(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageDatabases::class)
            ->assertSet('tab', 'manage')
            ->call('setTab', 'health')
            ->assertSet('tab', 'health')
            ->call('setTab', 'browse')
            ->assertSet('tab', 'browse')
            ->call('setTab', 'nope')
            ->assertSet('tab', 'browse');
    }
}
