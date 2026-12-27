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

class AlertChannelsTest extends TestCase
{
    use RefreshDatabase;

    private function activate(string $type, array $config): AlertChannel
    {
        $channel = AlertSettings::channel($type);
        $channel->update(['is_active' => true, 'config' => $config]);

        return $channel;
    }

    public function test_slack_discord_and_webhook_channels_deliver_and_are_recorded(): void
    {
        Http::fake([
            'https://hooks.slack.com/*' => Http::response('ok', 200),
            'https://discord.com/*' => Http::response('', 204),
            'https://example.com/hook' => Http::response('', 200),
        ]);

        $this->activate('slack', ['webhook_url' => 'https://hooks.slack.com/services/T/B/X']);
        $this->activate('discord', ['webhook_url' => 'https://discord.com/api/webhooks/1/token']);
        $this->activate('webhook', ['url' => 'https://example.com/hook', 'token' => 'secret-token']);

        $sent = app(AlertService::class)->dispatch('critical', 'Server down', 'Something broke');

        $this->assertSame(3, $sent);
        $this->assertSame(3, AlertDelivery::query()->where('status', AlertDelivery::STATUS_SENT)->count());

        Http::assertSent(fn ($request): bool => $request->url() === 'https://hooks.slack.com/services/T/B/X'
            && str_contains((string) $request['text'], 'Server down'));

        Http::assertSent(fn ($request): bool => $request->url() === 'https://discord.com/api/webhooks/1/token'
            && str_contains((string) $request['content'], 'Server down'));

        Http::assertSent(fn ($request): bool => $request->url() === 'https://example.com/hook'
            && $request->hasHeader('Authorization', 'Bearer secret-token')
            && $request['title'] === 'Server down'
            && $request['source'] !== null);
    }

    public function test_a_rejected_webhook_is_marked_failed_for_retry(): void
    {
        Http::fake([
            'https://example.com/hook' => Http::response('nope', 500),
        ]);

        $this->activate('webhook', ['url' => 'https://example.com/hook']);

        $sent = app(AlertService::class)->dispatch('critical', 'Server down', 'Broken');

        $this->assertSame(0, $sent);

        $delivery = AlertDelivery::query()->sole();
        $this->assertSame(AlertDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNotNull($delivery->next_attempt_at);
    }

    public function test_settings_page_saves_slack_discord_and_webhook_configuration(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageSettings::class)
            ->set('data.slack_enabled', true)
            ->set('data.slack_webhook_url', 'https://hooks.slack.com/services/T/B/X')
            ->set('data.discord_enabled', true)
            ->set('data.discord_webhook_url', 'https://discord.com/api/webhooks/1/token')
            ->set('data.webhook_enabled', true)
            ->set('data.webhook_url', 'https://example.com/hook')
            ->set('data.webhook_token', 'tok')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(AlertSettings::channel('slack')->is_active);
        $this->assertSame('https://hooks.slack.com/services/T/B/X', data_get(AlertSettings::channel('slack')->config, 'webhook_url'));
        $this->assertTrue(AlertSettings::channel('discord')->is_active);
        $this->assertTrue(AlertSettings::channel('webhook')->is_active);
        $this->assertSame('tok', data_get(AlertSettings::channel('webhook')->config, 'token'));
    }
}
