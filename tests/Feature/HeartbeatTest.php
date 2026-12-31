<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Filament\Widgets\HeartbeatStatus;
use App\Models\AlertChannel;
use App\Models\AlertDelivery;
use App\Models\Incident;
use App\Models\Site;
use App\Models\User;
use App\Services\Alerting\AlertSettings;
use App\Services\Monitoring\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class HeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private function enableTelegram(): AlertChannel
    {
        $channel = AlertSettings::channel('telegram');

        $channel->update([
            'is_active' => true,
            'config' => ['bot_token' => '123:test', 'chat_id' => '999'],
        ]);

        return $channel;
    }

    public function test_first_run_records_the_scheduler_tick_without_alerts(): void
    {
        $this->enableTelegram();
        Http::fake();

        $result = app(Heartbeat::class)->run();

        $this->assertFalse($result['stale_alerted']);
        $this->assertFalse($result['heartbeat_sent']);
        $this->assertSame(0, Incident::query()->count());
        $this->assertNotNull(AlertSettings::get('heartbeat_last_seen_at'));
        Http::assertNothingSent();
    }

    public function test_a_gap_in_scheduler_ticks_raises_an_incident_and_notifies(): void
    {
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->travelTo(now()->subMinutes(40));
        app(Heartbeat::class)->run();

        $this->travelBack();
        $result = app(Heartbeat::class)->run();

        $this->assertTrue($result['stale_alerted']);

        $incident = Incident::query()->where('key', 'panel:scheduler')->sole();
        $this->assertTrue($incident->isOpen());
        $this->assertSame('critical', $incident->severity);
        $this->assertStringContainsString('Monitoring was offline', $incident->title);

        $this->assertSame(1, AlertDelivery::query()->where('status', AlertDelivery::STATUS_SENT)->count());
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'sendMessage'));
    }

    public function test_the_next_tick_resolves_the_gap_incident(): void
    {
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->travelTo(now()->subMinutes(40));
        app(Heartbeat::class)->run();
        $this->travelBack();
        app(Heartbeat::class)->run();

        app(Heartbeat::class)->run();

        $this->assertFalse(Incident::query()->where('key', 'panel:scheduler')->sole()->isOpen());
    }

    public function test_daily_heartbeat_sends_once_per_day_at_the_configured_time(): void
    {
        config(['panel.heartbeat_stale_after_minutes' => 9999]);
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        Site::query()->create([
            'name' => 'Example',
            'url' => 'https://example.test',
            'type' => 'laravel',
            'is_active' => true,
            'last_status_code' => 200,
        ]);

        AlertSettings::put('timezone', 'Asia/Dhaka');
        AlertSettings::put('heartbeat_enabled', '1');
        AlertSettings::put('heartbeat_time', '09:00');

        $this->travelTo(now('Asia/Dhaka')->setTime(8, 0));
        $this->artisan('panel:heartbeat')->assertSuccessful();

        $this->assertSame(0, AlertDelivery::query()->where('title', 'Panel is alive')->count());

        $this->travelTo(now('Asia/Dhaka')->setTime(9, 5));
        $this->artisan('panel:heartbeat')->assertSuccessful();

        $delivery = AlertDelivery::query()->where('title', 'Panel is alive')->sole();
        $this->assertSame(AlertDelivery::STATUS_SENT, $delivery->status);
        $this->assertStringContainsString('Sites: 1 up, 0 down', $delivery->body);
        $this->assertNotNull(AlertSettings::get('heartbeat_last_sent_at'));

        $this->travelTo(now('Asia/Dhaka')->setTime(9, 10));
        $this->artisan('panel:heartbeat')->assertSuccessful();

        $this->assertSame(1, AlertDelivery::query()->where('title', 'Panel is alive')->count());
    }

    public function test_force_option_sends_even_when_the_daily_heartbeat_is_disabled(): void
    {
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->artisan('panel:heartbeat', ['--force' => true])->assertSuccessful();

        $delivery = AlertDelivery::query()->where('title', 'Panel is alive')->sole();
        $this->assertSame(AlertDelivery::STATUS_SENT, $delivery->status);
    }

    public function test_dashboard_shows_the_scheduler_state(): void
    {
        $user = User::factory()->create();

        app(Heartbeat::class)->run();

        $this->actingAs($user)->get('/admin')->assertOk();

        Livewire::test(HeartbeatStatus::class)
            ->assertSee('Scheduler')
            ->assertSee('Daily heartbeat');
    }

    public function test_settings_page_saves_the_heartbeat_schedule(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(ManageSettings::class)
            ->set('data.timezone', 'Asia/Dhaka')
            ->set('data.heartbeat_enabled', true)
            ->set('data.heartbeat_time', '07:30')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(AlertSettings::heartbeatEnabled());
        $this->assertSame('07:30', AlertSettings::heartbeatTime());
    }
}
