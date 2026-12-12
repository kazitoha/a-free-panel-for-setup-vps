<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Models\AlertChannel;
use App\Models\Incident;
use App\Models\Site;
use App\Models\User;
use App\Services\Alerting\AlertService;
use App\Services\Alerting\AlertSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AlertingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function enableTelegram(): AlertChannel
    {
        $channel = AlertSettings::channel('telegram');

        $channel->update([
            'is_active' => true,
            'config' => ['bot_token' => '123:test', 'chat_id' => '999'],
        ]);

        return $channel;
    }

    private function fakeTelegram(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);
    }

    private function site(): Site
    {
        return Site::create([
            'name' => 'Example',
            'url' => 'https://example.test',
            'type' => 'laravel',
            'is_active' => true,
        ]);
    }

    /**
     * @return array{code:int, ms:int, error:?string, ssl:?Carbon}
     */
    private function siteResult(int $code = 200, ?Carbon $ssl = null, ?string $error = null): array
    {
        return ['code' => $code, 'ms' => 42, 'error' => $error, 'ssl' => $ssl];
    }

    private function alerts(): AlertService
    {
        return app(AlertService::class);
    }

    public function test_site_down_creates_incident_and_notifies_telegram(): void
    {
        $this->enableTelegram();
        $this->fakeTelegram();
        $site = $this->site();

        $this->alerts()->siteChecked($site, true, $this->siteResult(0, error: 'connection refused'));

        $incident = Incident::query()->sole();

        $this->assertSame("site:{$site->id}:down", $incident->key);
        $this->assertSame('critical', $incident->severity);
        $this->assertTrue($incident->isOpen());
        $this->assertSame(1, $incident->notifications);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'sendMessage')
            && $request['chat_id'] === '999');
    }

    public function test_recovery_resolves_incident_and_sends_recovery_notice(): void
    {
        $this->enableTelegram();
        $this->fakeTelegram();
        $site = $this->site();

        $this->alerts()->siteChecked($site, true, $this->siteResult(0));
        $this->alerts()->siteChecked($site, false, $this->siteResult(200));

        $incident = Incident::query()->sole();

        $this->assertFalse($incident->isOpen());
        $this->assertNotNull($incident->resolved_at);
        $this->assertSame(1, $incident->notifications);

        Http::assertSentCount(2);
    }

    public function test_repeated_failure_does_not_duplicate_incident(): void
    {
        $this->enableTelegram();
        $this->fakeTelegram();
        $site = $this->site();

        $this->alerts()->siteChecked($site, true, $this->siteResult(0));
        $this->alerts()->siteChecked($site, false, $this->siteResult(0));

        $this->assertSame(1, Incident::query()->count());
        $this->assertSame(1, Incident::query()->sole()->notifications);

        Http::assertSentCount(1);
    }

    public function test_ssl_alert_escalates_and_resolves_after_renewal(): void
    {
        $this->enableTelegram();
        $this->fakeTelegram();
        $site = $this->site();

        $this->alerts()->siteChecked($site, true, $this->siteResult(200, now()->addDays(15)));
        $this->alerts()->siteChecked($site, true, $this->siteResult(200, now()->addDays(15)));

        $incident = Incident::query()->sole();
        $this->assertSame('warning', $incident->severity);

        $this->alerts()->siteChecked($site, true, $this->siteResult(200, now()->addDays(5)));

        $incident->refresh();
        $this->assertSame('critical', $incident->severity);
        $this->assertTrue($incident->isOpen());

        $this->alerts()->siteChecked($site, true, $this->siteResult(200, now()->addDays(60)));

        $incident->refresh();
        $this->assertFalse($incident->isOpen());

        Http::assertSentCount(3);
    }

    public function test_disk_and_service_alerts(): void
    {
        $this->enableTelegram();
        $this->fakeTelegram();

        $this->alerts()->serverChecked([
            'disk' => ['percent' => 91.5],
            'services' => [],
        ]);

        $disk = Incident::query()->where('key', 'server:disk')->sole();
        $this->assertSame('critical', $disk->severity);
        $this->assertTrue($disk->isOpen());

        $this->alerts()->serverChecked([
            'disk' => ['percent' => 40],
            'services' => ['caddy' => 'inactive'],
        ]);

        $this->assertFalse($disk->refresh()->isOpen());

        $service = Incident::query()->where('key', 'server:service:caddy')->sole();
        $this->assertTrue($service->isOpen());

        $this->alerts()->serverChecked([
            'disk' => ['percent' => 40],
            'services' => ['caddy' => 'active'],
        ]);

        $this->assertFalse($service->refresh()->isOpen());
    }

    public function test_quiet_hours_suppress_warnings_but_not_critical_alerts(): void
    {
        $this->enableTelegram();
        $this->fakeTelegram();

        AlertSettings::put('quiet_hours_start', '00:00');
        AlertSettings::put('quiet_hours_end', '23:59');
        AlertSettings::put('timezone', 'Asia/Dhaka');

        $this->alerts()->serverChecked([
            'disk' => ['percent' => 86],
            'services' => [],
        ]);

        $this->assertTrue(Incident::query()->where('key', 'server:disk')->sole()->isOpen());
        Http::assertNothingSent();

        $site = $this->site();
        $this->alerts()->siteChecked($site, true, $this->siteResult(0));

        $this->assertTrue(Incident::query()->where('key', "site:{$site->id}:down")->sole()->isOpen());
        Http::assertSentCount(1);
    }

    public function test_admin_pages_render(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/incidents')->assertOk();
        $this->actingAs($user)->get('/admin/settings')->assertOk();
    }

    public function test_settings_page_saves_telegram_configuration(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageSettings::class)
            ->set('data.telegram_enabled', true)
            ->set('data.telegram_token', '555:token')
            ->set('data.telegram_chat_id', '12345')
            ->set('data.ssl_warning_days', 30)
            ->set('data.ssl_critical_days', 10)
            ->set('data.disk_threshold_percent', 80)
            ->set('data.cooldown_minutes', 15)
            ->set('data.timezone', 'Asia/Dhaka')
            ->call('save')
            ->assertHasNoErrors();

        $channel = AlertSettings::channel('telegram');

        $this->assertTrue($channel->is_active);
        $this->assertSame('555:token', data_get($channel->config, 'bot_token'));
        $this->assertSame('12345', data_get($channel->config, 'chat_id'));
        $this->assertSame(30, AlertSettings::int('ssl_warning_days'));
        $this->assertSame(15, AlertSettings::int('cooldown_minutes'));
    }
}
