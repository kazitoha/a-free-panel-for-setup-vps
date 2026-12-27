<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class UserRolesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<string>
     */
    private function adminOnlyUrls(): array
    {
        return [
            '/admin/files',
            '/admin/updates',
            '/admin/php-versions',
            '/admin/backups',
            '/admin/ports',
            '/admin/connect',
            '/admin/caddy',
            '/admin/domains',
            '/admin/domains/create',
            '/admin/settings',
            '/admin/security',
            '/admin/users',
            '/admin/users/create',
            '/admin/setup',
        ];
    }

    /**
     * @return list<string>
     */
    private function readOnlyUrls(): array
    {
        return [
            '/admin',
            '/admin/sites',
            '/admin/incidents',
            '/admin/health',
            '/admin/logs',
            '/admin/activity',
        ];
    }

    public function test_operators_can_read_monitoring_pages(): void
    {
        $operator = User::factory()->operator()->create();

        foreach ($this->readOnlyUrls() as $url) {
            $this->actingAs($operator)->get($url)->assertOk();
        }
    }

    public function test_operators_cannot_open_admin_only_pages(): void
    {
        $operator = User::factory()->operator()->create();

        foreach ($this->adminOnlyUrls() as $url) {
            $this->actingAs($operator)->get($url)->assertForbidden();
        }
    }

    public function test_admins_can_open_every_page(): void
    {
        $admin = User::factory()->create();

        foreach ([...$this->readOnlyUrls(), ...$this->adminOnlyUrls()] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_operator_cannot_create_or_edit_sites(): void
    {
        $operator = User::factory()->operator()->create();
        $site = Site::query()->create([
            'name' => 'Example',
            'url' => 'https://example.com',
            'type' => 'laravel',
            'server' => 'vps-1',
            'is_active' => true,
            'notifications_enabled' => true,
        ]);

        $this->actingAs($operator)->get('/admin/sites/create')->assertForbidden();
        $this->actingAs($operator)->get("/admin/sites/{$site->getKey()}/edit")->assertForbidden();
        $this->assertTrue(Gate::forUser($operator)->denies('update', $site));
    }

    public function test_admin_can_create_a_site(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->get('/admin/sites/create')->assertOk();
    }

    public function test_user_policy_keeps_operators_out_and_protects_the_current_account(): void
    {
        $admin = User::factory()->create();
        $operator = User::factory()->operator()->create();

        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', User::class));
        $this->assertTrue(Gate::forUser($operator)->denies('viewAny', User::class));
        $this->assertTrue(Gate::forUser($admin)->denies('delete', $admin));
        $this->assertTrue(Gate::forUser($admin)->allows('delete', $operator));
    }

    public function test_factory_states_assign_roles(): void
    {
        $this->assertSame(User::ROLE_ADMIN, User::factory()->admin()->create()->role);
        $this->assertSame(User::ROLE_OPERATOR, User::factory()->operator()->create()->role);
    }
}
