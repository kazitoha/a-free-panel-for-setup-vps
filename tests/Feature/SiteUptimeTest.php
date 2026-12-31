<?php

namespace Tests\Feature;

use App\Filament\Widgets\SitesOverview;
use App\Models\Site;
use App\Models\SiteCheck;
use App\Models\User;
use App\Services\Monitoring\SiteChecker;
use App\Services\Monitoring\UptimeHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class SiteUptimeTest extends TestCase
{
    use RefreshDatabase;

    private function site(array $attributes = []): Site
    {
        return Site::query()->create(array_merge([
            'name' => 'Example',
            'url' => 'https://example.test',
            'type' => 'laravel',
            'is_active' => true,
        ], $attributes));
    }

    private function check(Site $site, bool $up, int $ms = 100, int $minutesAgo = 0): SiteCheck
    {
        return SiteCheck::query()->create([
            'site_id' => $site->getKey(),
            'status_code' => $up ? 200 : 0,
            'response_ms' => $ms,
            'is_up' => $up,
            'checked_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    public function test_site_check_command_stores_a_history_row(): void
    {
        $site = $this->site();

        $this->mock(SiteChecker::class, function (MockInterface $mock): void {
            $mock->shouldReceive('checkSite')->once()->andReturn([
                'code' => 200,
                'ms' => 84,
                'error' => null,
                'ssl' => null,
                'ok' => true,
            ]);
        });

        $this->artisan('sites:check')->assertSuccessful();

        $check = SiteCheck::query()->sole();

        $this->assertSame($site->getKey(), $check->site_id);
        $this->assertSame(200, $check->status_code);
        $this->assertSame(84, $check->response_ms);
        $this->assertTrue($check->is_up);
    }

    public function test_uptime_and_average_response_are_calculated_from_history(): void
    {
        $site = $this->site();
        $this->check($site, true, 100, 10);
        $this->check($site, true, 200, 20);
        $this->check($site, false, 300, 30);
        $this->check($site, true, 400, 60 * 24 * 3);

        $this->assertSame(66.7, $site->uptimePercent(24));
        $this->assertSame(200, $site->averageResponseMs(24));
        $this->assertSame(75.0, $site->uptimePercent(24 * 7));
    }

    public function test_summary_counts_failures_and_flapping(): void
    {
        $site = $this->site();
        $this->check($site, true, 100, 50);
        $this->check($site, false, 200, 40);
        $this->check($site, true, 300, 30);
        $this->check($site, false, 400, 20);
        $this->check($site, true, 500, 10);

        $summary = app(UptimeHistory::class)->summary($site);

        $this->assertSame(5, $summary['checks_24h']);
        $this->assertSame(2, $summary['failures_24h']);
        $this->assertSame(4, $summary['transitions_24h']);
        $this->assertNotNull($summary['last_failure']);
        $this->assertSame(60.0, $summary['uptime_24h']);
    }

    public function test_uptime_is_shown_on_the_sites_page_and_dashboard(): void
    {
        $site = $this->site(['last_status_code' => 200]);
        $this->check($site, true);
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/sites')
            ->assertOk()
            ->assertSee('Uptime 24h');

        $this->actingAs($user)->get('/admin')->assertOk();

        Livewire::test(SitesOverview::class)
            ->assertSee('Uptime 24h');
    }

    public function test_prune_command_removes_only_old_samples(): void
    {
        $site = $this->site();
        $this->check($site, true, 100, 60 * 24 * 30);
        $this->check($site, true, 100, 10);

        $this->artisan('checks:prune', ['--days' => 14])->assertSuccessful();

        $this->assertSame(1, SiteCheck::query()->count());
        $this->assertTrue(SiteCheck::query()->sole()->checked_at->gt(now()->subHour()));
    }
}
