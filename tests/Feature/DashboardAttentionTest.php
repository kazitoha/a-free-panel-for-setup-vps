<?php

namespace Tests\Feature;

use App\Filament\Widgets\NeedsAttention;
use App\Models\ScheduledTask;
use App\Models\Site;
use App\Models\User;
use App\Services\Monitoring\ServerStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardAttentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ServerStats::class, new class extends ServerStats
        {
            /**
             * @return array<string, mixed>
             */
            public function snapshot(): array
            {
                return ['disk' => ['percent' => 42.0]];
            }
        });
    }

    public function test_dashboard_shows_the_attention_widget(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSee('Needs attention')
            ->assertSee('All clear');
    }

    public function test_down_sites_failed_tasks_updates_and_ssl_warnings_are_listed(): void
    {
        $this->actingAs(User::factory()->create());

        Site::query()->create([
            'name' => 'down.example',
            'url' => 'https://down.example',
            'type' => 'laravel',
            'is_active' => true,
            'last_status_code' => 500,
            'last_checked_at' => now()->subMinutes(3),
        ]);

        Site::query()->create([
            'name' => 'ssl.example',
            'url' => 'https://ssl.example',
            'type' => 'static',
            'is_active' => true,
            'last_status_code' => 200,
            'last_checked_at' => now(),
            'ssl_expires_at' => now()->addDays(6),
        ]);

        ScheduledTask::query()->create([
            'name' => 'Broken task',
            'command' => 'false',
            'cron_expression' => '* * * * *',
            'is_active' => true,
            'last_status' => 'failed',
        ]);

        Cache::put('package.upgradable', [
            ['name' => 'caddy', 'source' => 'apt', 'current' => '2.8.0', 'new' => '2.9.0'],
        ], now()->addMinutes(20));

        Livewire::test(NeedsAttention::class)
            ->assertSee('down.example is unreachable')
            ->assertSee('1 scheduled task has failed')
            ->assertSee('1 package update is available')
            ->assertSee('SSL for ssl.example expires in')
            ->assertDontSee('All clear');
    }

    public function test_disk_pressure_is_reported_from_the_cached_snapshot(): void
    {
        $this->actingAs(User::factory()->create());

        $this->app->instance(ServerStats::class, new class extends ServerStats
        {
            /**
             * @return array<string, mixed>
             */
            public function snapshot(): array
            {
                return ['disk' => ['percent' => 92.0]];
            }
        });

        Livewire::test(NeedsAttention::class)
            ->assertSee('Disk is 92% full');
    }
}
