<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabasePagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_pages_load(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/database')->assertOk();
        $this->actingAs($user)->get('/admin/database/browse')->assertOk();
    }
}
