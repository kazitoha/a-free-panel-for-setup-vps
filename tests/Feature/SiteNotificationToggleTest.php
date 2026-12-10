<?php

namespace Tests\Feature;

use App\Models\AlertChannel;
use App\Models\Incident;
use App\Models\Site;
use App\Services\Alerting\AlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SiteNotificationToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_muted_site_does_not_create_incidents_or_send_mail(): void
    {
        Mail::fake();
        $this->emailChannel();

        $site = $this->site(['notifications_enabled' => false]);

        $incident = app(AlertService::class)->raise(
            key: "site:{$site->id}:down",
            type: 'site_down',
            severity: 'critical',
            title: "Site down: {$site->name}",
            body: 'No response',
            site: $site,
        );

        $this->assertNull($incident);
        $this->assertDatabaseCount('incidents', 0);
        Mail::assertNothingSent();
    }

    public function test_enabled_site_creates_incident_and_sends_mail(): void
    {
        Mail::fake();
        $channel = $this->emailChannel();

        $site = $this->site(['notifications_enabled' => true]);

        $incident = app(AlertService::class)->raise(
            key: "site:{$site->id}:down",
            type: 'site_down',
            severity: 'critical',
            title: "Site down: {$site->name}",
            body: 'No response',
            site: $site,
        );

        $this->assertInstanceOf(Incident::class, $incident);
        $this->assertDatabaseHas('incidents', [
            'site_id' => $site->id,
            'key' => "site:{$site->id}:down",
            'resolved_at' => null,
        ]);
        $this->assertSame(1, $incident->fresh()->notifications);
        $this->assertNotNull($incident->fresh()->last_notified_at);
        $this->assertNotNull($channel->fresh()->last_sent_at);
    }

    public function test_disabling_notifications_resolves_open_incident_without_recovery_mail(): void
    {
        Mail::fake();
        $this->emailChannel();

        $site = $this->site(['notifications_enabled' => true]);

        $incident = Incident::query()->create([
            'site_id' => $site->id,
            'key' => "site:{$site->id}:down",
            'type' => 'site_down',
            'severity' => 'critical',
            'title' => "Site down: {$site->name}",
            'body' => 'No response',
            'started_at' => now()->subMinutes(10),
        ]);

        $site->update(['notifications_enabled' => false]);

        $incident->refresh();

        $this->assertNotNull($incident->resolved_at);
        $this->assertStringContainsString('notifications were disabled', (string) $incident->body);
        Mail::assertNothingSent();
    }

    public function test_muted_site_does_not_send_recovery_mail_when_resolved(): void
    {
        Mail::fake();
        $this->emailChannel();

        $site = $this->site(['notifications_enabled' => false]);

        Incident::query()->create([
            'site_id' => $site->id,
            'key' => "site:{$site->id}:down",
            'type' => 'site_down',
            'severity' => 'critical',
            'title' => "Site down: {$site->name}",
            'body' => 'No response',
            'started_at' => now()->subMinutes(10),
        ]);

        app(AlertService::class)->resolve(
            key: "site:{$site->id}:down",
            title: "Site recovered: {$site->name}",
            body: 'Back up',
        );

        $this->assertNotNull(Incident::query()->first()?->resolved_at);
        Mail::assertNothingSent();
    }

    private function site(array $attributes = []): Site
    {
        return Site::query()->create(array_merge([
            'name' => 'Example',
            'url' => 'https://example.test',
            'type' => 'laravel',
            'server' => 'vps-1',
            'is_active' => true,
            'notifications_enabled' => true,
            'sort_order' => 0,
        ], $attributes));
    }

    private function emailChannel(): AlertChannel
    {
        return AlertChannel::query()->create([
            'name' => 'Email',
            'type' => 'email',
            'config' => ['to' => ['ops@example.test']],
            'is_active' => true,
        ]);
    }
}
