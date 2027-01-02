<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NewPanelPagesRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_new_admin_pages_render_for_an_admin(): void
    {
        $this->actingAs(User::factory()->create());

        $urls = [
            '/admin/domains',
            '/admin/domains/create',
            '/admin/api-tokens',
            '/admin/clients',
            '/admin/install-app',
            '/admin/sftp-users',
            '/admin/diagnostics',
            '/admin/import',
            '/admin/postgres',
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_new_admin_pages_are_forbidden_for_operators(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR]));

        foreach (['/admin/api-tokens', '/admin/clients', '/admin/install-app', '/admin/sftp-users', '/admin/diagnostics', '/admin/import', '/admin/postgres'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }
}
