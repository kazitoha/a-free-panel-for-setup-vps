<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Models\AlertChannel;
use App\Models\AlertDelivery;
use App\Models\User;
use App\Services\Alerting\AlertService;
use App\Services\Alerting\AlertSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AlertDeliveryTest extends TestCase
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

    public function test_successful_delivery_is_recorded(): void
    {
        $channel = $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $sent = app(AlertService::class)->dispatch('warning', 'Disk usage high', 'Disk is 91% full.');

        $this->assertSame(1, $sent);

        $delivery = AlertDelivery::query()->sole();

        $this->assertSame($channel->getKey(), $delivery->alert_channel_id);
        $this->assertSame('telegram', $delivery->channel_type);
        $this->assertSame(AlertDelivery::STATUS_SENT, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNotNull($delivery->sent_at);
        $this->assertNotNull($channel->refresh()->last_sent_at);
    }

    public function test_failed_delivery_is_queued_for_retry(): void
    {
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 502)]);

        $sent = app(AlertService::class)->dispatch('critical', 'Site down', 'Example is unreachable.');

        $this->assertSame(0, $sent);

        $delivery = AlertDelivery::query()->sole();

        $this->assertSame(AlertDelivery::STATUS_FAILED, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNotNull($delivery->next_attempt_at);
        $this->assertNull($delivery->sent_at);
    }

    public function test_retry_command_sends_after_the_backoff(): void
    {
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false], 502)
            ->push(['ok' => true], 200)]);

        app(AlertService::class)->dispatch('critical', 'Site down', 'Example is unreachable.');

        $this->assertSame(0, app(AlertService::class)->retryDue()['sent']);

        $this->travel(2)->minutes();

        $result = app(AlertService::class)->retryDue();

        $this->assertSame(1, $result['sent']);

        $delivery = AlertDelivery::query()->sole();
        $this->assertSame(AlertDelivery::STATUS_SENT, $delivery->status);
        $this->assertSame(2, $delivery->attempts);
    }

    public function test_failed_delivery_gives_up_after_three_attempts(): void
    {
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 502)]);

        app(AlertService::class)->dispatch('critical', 'Site down', 'Example is unreachable.');

        $this->travel(2)->minutes();
        app(AlertService::class)->retryDue();

        $this->travel(10)->minutes();
        app(AlertService::class)->retryDue();

        $delivery = AlertDelivery::query()->sole();
        $this->assertSame(3, $delivery->attempts);
        $this->assertSame(AlertDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNull($delivery->next_attempt_at);
        $this->assertSame('Gave up', $delivery->label());
    }

    public function test_quiet_hours_record_a_suppressed_delivery(): void
    {
        $this->enableTelegram();
        Http::fake();
        AlertSettings::put('quiet_hours_start', '00:00');
        AlertSettings::put('quiet_hours_end', '23:59');

        $sent = app(AlertService::class)->dispatch('info', 'Recovery', 'Back to normal.');

        $this->assertSame(0, $sent);
        Http::assertNothingSent();

        $delivery = AlertDelivery::query()->sole();
        $this->assertSame(AlertDelivery::STATUS_SUPPRESSED, $delivery->status);
        $this->assertStringContainsString('quiet hours', (string) $delivery->error);
    }

    public function test_settings_page_lists_recent_deliveries(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        AlertDelivery::query()->create([
            'channel_type' => 'telegram',
            'severity' => 'warning',
            'title' => 'Disk usage high',
            'body' => 'Disk is 91% full.',
            'status' => AlertDelivery::STATUS_FAILED,
            'attempts' => 2,
            'error' => 'Telegram rejected the message',
        ]);

        Livewire::test(ManageSettings::class)
            ->assertSee('Recent alert deliveries')
            ->assertSee('Disk usage high')
            ->assertSee('Telegram rejected the message');
    }
}
