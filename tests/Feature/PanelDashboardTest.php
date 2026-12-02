<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PanelDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_and_sites_pages_load(): void
    {
        if (! extension_loaded('intl')) {
            $this->markTestSkipped('Filament tables need the intl extension; the production server has it.');
        }

        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin')->assertOk();
        $this->actingAs($user)->get('/admin/sites')->assertOk();
    }
}
