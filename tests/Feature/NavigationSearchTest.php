<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\Support\PanelGlobalSearchProvider;
use Filament\Facades\Filament;
use Filament\Livewire\GlobalSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NavigationSearchTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<string>
     */
    private function titlesFor(string $query): array
    {
        $results = app(PanelGlobalSearchProvider::class)->getResults($query);

        if ($results === null) {
            return [];
        }

        return collect($results->getCategories()->get('Pages & tools') ?? [])
            ->map(fn ($result): string => (string) $result->title)
            ->values()
            ->all();
    }

    public function test_search_matches_navigation_by_label_group_and_keywords(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->assertContains('Mail', $this->titlesFor('mail'));
        $this->assertContains('Firewall', $this->titlesFor('firewall'));
        $this->assertContains('File manager', $this->titlesFor('upload'));

        // Keyword aliases: caddy -> Web server config, cron -> System schedules.
        $this->assertContains('Web server config', $this->titlesFor('caddyfile'));
        $this->assertContains('System schedules', $this->titlesFor('cron'));
        $this->assertContains('Backups', $this->titlesFor('restore'));
        $this->assertContains('Connect', $this->titlesFor('pairing'));

        // Case-insensitive and group matching.
        $this->assertContains('Databases', $this->titlesFor('MYSQL'));
        $this->assertContains('Alert settings', $this->titlesFor('telegram'));
        $this->assertSame([], $this->titlesFor('zzz-not-a-page'));
        $this->assertNull(app(PanelGlobalSearchProvider::class)->getResults('   '));
    }

    public function test_topbar_search_renders_matching_options_and_their_group(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(GlobalSearch::class)
            ->set('search', 'backup')
            ->assertSee('Pages &amp; tools', false)
            ->assertSee('Backups')
            ->assertSee('Maintenance');
    }

    public function test_operators_do_not_see_admin_only_pages_in_search(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $titles = $this->titlesFor('backup');

        $this->assertNotContains('Backups', $titles);
        $this->assertNotContains('Alert settings', $titles);

        $incidents = $this->titlesFor('incidents');
        $this->assertContains('Incidents', $incidents);
    }

    public function test_global_search_still_returns_resource_record_results(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Domain::factory()->create([
            'domain' => 'search-shop.example.com',
        ]);

        $results = app(PanelGlobalSearchProvider::class)->getResults('search-shop');

        $this->assertNotNull($results);
        $this->assertTrue(collect($results->getCategories()->keys())->contains(fn ($key): bool => str_contains(strtolower((string) $key), 'domain')));
    }
}
