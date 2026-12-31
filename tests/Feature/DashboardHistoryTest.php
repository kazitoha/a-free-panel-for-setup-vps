<?php

namespace Tests\Feature;

use App\Filament\Widgets\ServerStats;
use App\Filament\Widgets\SiteResponseTrend;
use App\Models\ServerStatHistory;
use App\Models\Site;
use App\Models\SiteCheck;
use App\Models\User;
use App\Services\Monitoring\ServerHistory;
use App\Services\Monitoring\UptimeHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_server_check_records_a_history_sample(): void
    {
        $this->artisan('server:check')->assertSuccessful();

        $row = ServerStatHistory::query()->sole();

        $this->assertNotNull($row->captured_at);
        $this->assertGreaterThanOrEqual(0, $row->memory_percent);
        $this->assertGreaterThan(0, $row->disk_percent);
    }

    public function test_server_history_series_buckets_and_prunes_samples(): void
    {
        ServerStatHistory::query()->create([
            'load_1' => 1.5, 'load_5' => 1.2, 'load_15' => 1.0,
            'memory_percent' => 40.0, 'disk_percent' => 60.0,
            'captured_at' => now()->subHours(2),
        ]);
        ServerStatHistory::query()->create([
            'load_1' => 2.5, 'load_5' => 2.0, 'load_15' => 1.5,
            'memory_percent' => 45.0, 'disk_percent' => 61.0,
            'captured_at' => now(),
        ]);
        ServerStatHistory::query()->create([
            'load_1' => 9.9, 'load_5' => 9.9, 'load_15' => 9.9,
            'memory_percent' => 99.0, 'disk_percent' => 99.0,
            'captured_at' => now()->subDays(10),
        ]);

        $history = app(ServerHistory::class);
        $series = $history->series('memory_percent', 24, 24);

        $this->assertCount(2, $series);
        $this->assertSame([40.0, 45.0], $series);
        $this->assertSame([], $history->series('unknown_metric'));

        $this->assertSame(1, $history->prune(7));
        $this->assertSame(2, ServerStatHistory::query()->count());
    }

    public function test_response_time_series_averages_checks_across_sites(): void
    {
        $site = Site::query()->create([
            'name' => 'Example', 'url' => 'https://example.com', 'type' => 'laravel', 'server' => 'vps-1',
        ]);

        foreach ([100, 300] as $ms) {
            SiteCheck::query()->create([
                'site_id' => $site->getKey(),
                'status_code' => 200,
                'response_ms' => $ms,
                'is_up' => true,
                'checked_at' => now()->subHour(),
            ]);
        }

        $series = app(UptimeHistory::class)->responseSeries(24, 24);

        $this->assertCount(1, $series);
        $this->assertEquals(200.0, $series[0]);
    }

    public function test_dashboard_renders_with_history_and_check_samples(): void
    {
        $this->actingAs(User::factory()->create());

        ServerStatHistory::query()->create([
            'load_1' => 0.4, 'load_5' => 0.3, 'load_15' => 0.2,
            'memory_percent' => 35.0, 'disk_percent' => 55.0,
            'captured_at' => now()->subHour(),
        ]);

        $site = Site::query()->create([
            'name' => 'Example', 'url' => 'https://example.com', 'type' => 'laravel', 'server' => 'vps-1',
            'is_active' => true, 'last_status_code' => 200, 'last_checked_at' => now(),
        ]);

        SiteCheck::query()->create([
            'site_id' => $site->getKey(),
            'status_code' => 200,
            'response_ms' => 120,
            'is_up' => true,
            'checked_at' => now()->subMinutes(5),
        ]);

        $this->get('/admin')->assertOk();

        Livewire::test(SiteResponseTrend::class)
            ->assertSee('Response time')
            ->assertSee('120 ms')
            ->assertSee('100.00%');

        Livewire::test(ServerStats::class)
            ->assertSee('CPU load')
            ->assertSee('Memory')
            ->assertSee('Disk');
    }

    public function test_checks_prune_also_removes_old_server_history(): void
    {
        ServerStatHistory::query()->create([
            'load_1' => 1, 'load_5' => 1, 'load_15' => 1,
            'memory_percent' => 50, 'disk_percent' => 50,
            'captured_at' => now()->subDays(30),
        ]);

        $this->artisan('checks:prune')->assertSuccessful();

        $this->assertSame(0, ServerStatHistory::query()->count());
    }
}
