<?php

namespace Tests\Feature;

use App\Filament\Pages\SystemSchedules;
use App\Models\User;
use App\Services\Operations\ServiceAgent;
use App\Services\Operations\SystemSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\TestCase;

class SystemScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_cron_parser_handles_system_and_user_formats_and_skips_noise(): void
    {
        $schedule = app(SystemSchedule::class);

        $entries = $schedule->parseCron(<<<'CRON'
# comment
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin

17 * * * * root cd / && run-parts --report /etc/cron.hourly
@reboot www-data /usr/bin/php /var/www/panel/artisan schedule:run >> /dev/null 2>&1
*/5 * * * * www-data /usr/bin/php /var/www/app/artisan schedule:run
CRON, '/etc/crontab', true);

        $this->assertCount(3, $entries);
        $this->assertSame('root', $entries[0]['user']);
        $this->assertSame('17 * * * *', $entries[0]['schedule']);
        $this->assertStringContainsString('cron.hourly', $entries[0]['command']);
        $this->assertSame('@reboot', $entries[1]['schedule']);
        $this->assertSame('www-data', $entries[1]['user']);

        $rootEntries = $schedule->parseCron('0 3 * * * /usr/local/bin/backup.sh', 'root crontab', false, 'root');
        $this->assertSame('root', $rootEntries[0]['user']);
        $this->assertSame('/usr/local/bin/backup.sh', $rootEntries[0]['command']);
    }

    public function test_timer_parser_maps_systemctl_json_rows(): void
    {
        $timers = app(SystemSchedule::class)->parseTimers([
            ['unit' => 'apt-daily.timer', 'activates' => 'apt-daily.service', 'next' => 'n/a', 'last' => 'today'],
            ['unrelated' => true],
        ]);

        $this->assertCount(1, $timers);
        $this->assertSame('apt-daily.timer', $timers[0]['unit']);
        $this->assertSame('apt-daily.service', $timers[0]['activates']);
    }

    public function test_system_command_refreshes_the_cached_snapshot_including_root_crontab(): void
    {
        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('available')->andReturn(true);
            $mock->shouldReceive('rootCrontab')->once()->andReturn([
                'ok' => true,
                'output' => '15 2 * * * /usr/local/bin/nightly.sh',
            ]);
            $mock->shouldReceive('mailQueue')->andReturn(['ok' => true, 'output' => 'Mail queue is empty']);
        });

        $this->artisan('system:schedules')->assertSuccessful();

        $cached = Cache::get(SystemSchedule::CACHE_KEY);
        $this->assertIsArray($cached);
        $this->assertTrue($cached['helper']);
        $this->assertNotNull($cached['generated_at']);
        $this->assertTrue(collect($cached['cron'])->contains(
            fn (array $entry): bool => $entry['source'] === 'root crontab'
                && $entry['user'] === 'root'
                && str_contains($entry['command'], 'nightly.sh')
        ));
    }

    public function test_page_renders_cached_schedules(): void
    {
        $this->actingAs(User::factory()->create());

        Cache::put(SystemSchedule::CACHE_KEY, [
            'cron' => [[
                'source' => 'root crontab',
                'user' => 'root',
                'schedule' => '0 3 * * *',
                'command' => '/usr/local/bin/backup.sh',
                'raw' => '0 3 * * * /usr/local/bin/backup.sh',
            ]],
            'timers' => [[
                'unit' => 'apt-daily.timer',
                'activates' => 'apt-daily.service',
                'next' => 'Mon 06:00',
                'last' => 'Sun 06:00',
            ]],
            'root_crontab' => '0 3 * * * /usr/local/bin/backup.sh',
            'helper' => true,
            'generated_at' => now()->toIso8601String(),
        ], 3600);

        $this->get(SystemSchedules::getUrl())->assertOk();
    }

    public function test_mail_queue_command_caches_agent_output(): void
    {
        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('available')->andReturn(true);
            $mock->shouldReceive('mailQueue')->once()->andReturn([
                'ok' => true,
                'output' => "-Queue ID- --Size--\nABC123 1234 Mon Dec 27 user@example.com",
            ]);
        });

        $this->artisan('mail:queue')->assertSuccessful();

        $cached = Cache::get('mail.queue');
        $this->assertTrue($cached['available']);
        $this->assertNull($cached['error']);
        $this->assertStringContainsString('ABC123', $cached['output']);
    }
}
