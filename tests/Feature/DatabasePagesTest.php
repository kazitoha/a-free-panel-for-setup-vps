<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageDatabase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DatabasePagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_health_tab_loads(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/database')
            ->assertOk()
            ->assertSee('Read-only database access is not configured');
    }

    public function test_database_browse_tab_loads(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/database?tab=browse')
            ->assertOk();
    }

    public function test_database_tabs_switch_and_reject_unknown_tabs(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageDatabase::class)
            ->assertSet('tab', 'health')
            ->call('setTab', 'browse')
            ->assertSet('tab', 'browse')
            ->call('setTab', 'nope')
            ->assertSet('tab', 'browse');
    }
}
