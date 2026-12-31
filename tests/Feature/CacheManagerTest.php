<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageCache;
use App\Models\User;
use App\Services\Support\CacheManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class CacheManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_reports_cache_state(): void
    {
        $summary = app(CacheManager::class)->summary();

        $this->assertArrayHasKey('cache_store', $summary);
        $this->assertArrayHasKey('config_cached', $summary);
        $this->assertArrayHasKey('routes_cached', $summary);
        $this->assertArrayHasKey('compiled_views', $summary);
        $this->assertArrayHasKey('opcache_enabled', $summary);
    }

    public function test_cache_page_loads_for_admin_and_not_operator(): void
    {
        $admin = User::factory()->create();
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($admin)
            ->get('/admin/cache')
            ->assertOk()
            ->assertSee('Cache status');

        Livewire::test(ManageCache::class)
            ->assertSee('Cache status')
            ->call('setTab', 'actions')
            ->assertSee('Clear app cache')
            ->assertSee('Rebuild caches');

        $this->actingAs($operator)
            ->get('/admin/cache')
            ->assertForbidden();
    }

    public function test_cache_actions_are_forwarded_and_audited(): void
    {
        $this->actingAs(User::factory()->create());

        $this->mock(CacheManager::class, function (MockInterface $mock): void {
            $mock->shouldReceive('summary')->andReturn(['cache_store' => 'database']);
            $mock->shouldReceive('clearViews')->once();
            $mock->shouldReceive('clearAll')->once();
        });

        Livewire::test(ManageCache::class)
            ->call('clearViews')
            ->call('clearAll');

        $this->assertDatabaseHas('activity_logs', ['event' => 'cache.clear.views']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'cache.clear.all']);
    }
}
