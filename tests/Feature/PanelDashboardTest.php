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
        $user = User::factory()->create();

        $this->actingAs($user)->get("/admin")->assertOk();
        $this->actingAs($user)->get("/admin/sites")->assertOk();
    }
}
