<?php

namespace Tests\Feature;

use App\Filament\Pages\Health;
use App\Models\User;
use App\Services\Monitoring\DiskUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class DiskUsagePageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'scanned_at' => now()->toIso8601String(),
            'disk' => [
                'total' => 100 * 1024 ** 3,
                'used' => 48 * 1024 ** 3,
                'free' => 52 * 1024 ** 3,
                'percent' => 48.0,
            ],
            'inodes' => ['total' => 1000, 'used' => 250, 'free' => 750, 'percent' => 25.0],
            'roots' => [
                ['path' => '/var/www', 'bytes' => 20 * 1024 ** 3, 'percent' => 41.7],
            ],
            'top_dirs' => [
                ['path' => '/var/lib/docker', 'bytes' => 30 * 1024 ** 3],
            ],
            'large_files' => [
                ['path' => '/var/log/big.log', 'bytes' => 100 * 1024 ** 2],
            ],
            'docker' => [
                ['type' => 'Images', 'size' => '10GB', 'reclaimable' => '1GB (10%)'],
            ],
        ];
    }

    public function test_disk_page_renders_cached_snapshot(): void
    {
        Cache::put(DiskUsage::CACHE_KEY, $this->snapshot(), now()->addHour());

        $this->actingAs(User::factory()->create())
            ->get('/admin/health?tab=disk')
            ->assertOk()
            ->assertSee('Disk analysis')
            ->assertSee('/var/www')
            ->assertSee('/var/log/big.log');
    }

    public function test_disk_page_renders_basic_totals_without_a_scan(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/health?tab=disk')
            ->assertOk()
            ->assertSee('No detailed scan yet');
    }

    public function test_request_scan_marks_cached_snapshot_for_refresh(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Health::class)
            ->set('tab', 'disk')
            ->call('requestScan')
            ->assertHasNoErrors();

        $this->assertTrue(Cache::has(DiskUsage::REQUEST_KEY));
    }

    public function test_health_tabs_switch_between_overview_disk_and_services(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Health::class)
            ->assertSet('tab', 'overview')
            ->call('setTab', 'disk')
            ->assertSet('tab', 'disk')
            ->assertSee('Disk analysis')
            ->call('setTab', 'services')
            ->assertSet('tab', 'services')
            ->assertSee('Read from the scheduler')
            ->call('setTab', 'nope')
            ->assertSet('tab', 'services');
    }

    public function test_needs_scan_is_false_for_a_fresh_snapshot(): void
    {
        Cache::put(DiskUsage::CACHE_KEY, $this->snapshot(), now()->addHour());

        $this->assertFalse(app(DiskUsage::class)->needsScan());
    }

    public function test_needs_scan_is_true_when_a_rescan_is_requested(): void
    {
        Cache::put(DiskUsage::CACHE_KEY, $this->snapshot(), now()->addHour());
        Cache::put(DiskUsage::REQUEST_KEY, now()->getTimestamp(), now()->addHour());

        $this->assertTrue(app(DiskUsage::class)->needsScan());
    }
}
