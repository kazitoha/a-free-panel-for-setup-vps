<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Models\AlertDelivery;
use App\Models\User;
use App\Services\Alerting\AlertService;
use App\Services\Alerting\AlertSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class MaintenanceWindowTest extends TestCase
{
    use RefreshDatabase;

    private function enableTelegram(): void
    {
        AlertSettings::channel('telegram')->update([
            'is_active' => true,
            'config' => ['bot_token' => '123:test', 'chat_id' => '999'],
        ]);
    }

    private function window(int $fromMinutes, int $toMinutes): void
    {
        AlertSettings::put('timezone', 'Asia/Dhaka');
        AlertSettings::put('maintenance_from', now('Asia/Dhaka')->addMinutes($fromMinutes)->format('Y-m-d H:i:s'));
        AlertSettings::put('maintenance_to', now('Asia/Dhaka')->addMinutes($toMinutes)->format('Y-m-d H:i:s'));
    }

    public function test_maintenance_window_is_active_only_inside_the_range(): void
    {
        $this->window(-30, 30);

        $this->assertTrue(AlertSettings::maintenanceActive());
        $this->assertFalse(AlertSettings::maintenanceActive(now()->addHours(2)));

        $this->window(60, 120);
        $this->assertFalse(AlertSettings::maintenanceActive());
    }

    public function test_alerts_are_muted_but_recorded_during_maintenance(): void
    {
        $this->enableTelegram();
        Http::fake();
        $this->window(-10, 60);

        $sent = app(AlertService::class)->dispatch('critical', 'Site down', 'Example is unreachable.');

        $this->assertSame(0, $sent);
        Http::assertNothingSent();

        $delivery = AlertDelivery::query()->sole();
        $this->assertSame(AlertDelivery::STATUS_SUPPRESSED, $delivery->status);
        $this->assertStringContainsString('maintenance window', (string) $delivery->error);
    }

    public function test_alerts_are_delivered_once_the_window_closes(): void
    {
        $this->enableTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->window(-120, -60);

        $sent = app(AlertService::class)->dispatch('critical', 'Site down', 'Example is unreachable.');

        $this->assertSame(1, $sent);
        $this->assertSame(AlertDelivery::STATUS_SENT, AlertDelivery::query()->sole()->status);
    }

    public function test_settings_page_saves_and_shows_the_window(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $from = now('Asia/Dhaka')->addMinutes(-5)->format('Y-m-d H:i');
        $to = now('Asia/Dhaka')->addHour()->format('Y-m-d H:i');

        Livewire::test(ManageSettings::class)
            ->set('data.maintenance_from', $from)
            ->set('data.maintenance_to', $to)
            ->set('data.maintenance_note', 'Deploying the school app')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($from, AlertSettings::get('maintenance_from'));
        $this->assertSame('Deploying the school app', AlertSettings::get('maintenance_note'));

        Livewire::test(ManageSettings::class)
            ->assertSee('Maintenance window is open')
            ->assertSee('Deploying the school app');
    }
}
