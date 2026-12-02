<?php

namespace Tests\Feature;

use App\Filament\Resources\Sites\Pages\ListSites;
use App\Models\Incident;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SiteActiveToggleTest extends TestCase
{
    use RefreshDatabase;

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
     * @param  array<string, mixed>  $attributes
     */
    private function incident(Site $site, array $attributes = []): Incident
    {
        return Incident::create(array_merge([
            'site_id' => $site->getKey(),
            'key' => "site:{$site->getKey()}:down",
            'type' => 'site_down',
            'severity' => 'critical',
            'title' => "Site down: {$site->name}",
            'body' => 'Connection refused.',
            'started_at' => now()->subMinutes(5),
        ], $attributes));
    }

    public function test_deactivating_site_resolves_open_incidents_and_keeps_history(): void
    {
        $site = $this->site();
        $open = $this->incident($site);
        $resolvedAt = now()->subHour();
        $resolved = $this->incident($site, [
            'key' => "site:{$site->getKey()}:ssl",
            'type' => 'site_ssl',
            'resolved_at' => $resolvedAt,
        ]);

        $site->update(['is_active' => false]);

        $open->refresh();
        $this->assertFalse($site->fresh()->is_active);
        $this->assertNotNull($open->resolved_at);
        $this->assertStringContainsString('site monitoring was disabled', $open->body);

        $this->assertSame(
            $resolvedAt->getTimestamp(),
            $resolved->refresh()->resolved_at->getTimestamp(),
        );
    }

    public function test_active_column_toggle_deactivates_site_and_resolves_incidents(): void
    {
        $user = User::factory()->create();
        $site = $this->site();
        $incident = $this->incident($site);

        $this->actingAs($user);

        Livewire::test(ListSites::class)
            ->call('updateTableColumnState', 'is_active', (string) $site->getKey(), false)
            ->assertHasNoErrors();

        $this->assertFalse($site->fresh()->is_active);
        $this->assertNotNull($incident->refresh()->resolved_at);
    }
}
