<?php

namespace Tests\Feature;

use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Models\CaddyConfigChange;
use App\Models\Domain;
use App\Models\User;
use App\Services\Dns\PowerDnsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class DomainSyncTest extends TestCase
{
    use RefreshDatabase;

    private function mockZones(array $names): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock) use ($names): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('zones')->andReturn(array_map(
                fn (string $name): array => [
                    'id' => $name.'.',
                    'name' => $name.'.',
                    'kind' => 'Native',
                    'serial' => '1',
                ],
                $names,
            ));
        });
    }

    public function test_listing_domains_imports_powerdns_zones_as_inactive_domains(): void
    {
        config(['panel.caddy_config_path' => sys_get_temp_dir(), 'panel.caddy_drafts_path' => sys_get_temp_dir()]);

        $existing = Domain::factory()->create([
            'domain' => 'existing.example.com',
            'dns_zone' => 'existing.example.com',
            'is_active' => true,
        ]);

        $linked = Domain::factory()->create([
            'domain' => 'linked.example.com',
            'dns_zone' => null,
        ]);

        $covered = Domain::factory()->create([
            'domain' => 'app.example.com',
            'dns_zone' => 'example.com',
        ]);

        $this->mockZones([
            'existing.example.com',
            'example.com',
            'linked.example.com',
            'brandnew.example.com',
            '1.0.0.127.in-addr.arpa',
        ]);

        $this->actingAs(User::factory()->create());

        Livewire::test(ListDomains::class)
            ->assertCanSeeTableRecords([$existing, $brandnew = Domain::query()->where('domain', 'brandnew.example.com')->firstOrFail()]);

        $brandnew->refresh();

        $this->assertSame(Domain::TYPE_STATIC, $brandnew->type);
        $this->assertFalse($brandnew->is_active);
        $this->assertSame('brandnew.example.com', $brandnew->dns_zone);
        $this->assertNull($brandnew->document_root);

        $this->assertSame('linked.example.com', $linked->fresh()->dns_zone);
        $this->assertSame(4, Domain::query()->count());
        $this->assertSame(0, Domain::query()->where('domain', 'example.com')->count());
        $this->assertSame(0, Domain::query()->where('domain', 'like', '%in-addr.arpa')->count());
        $this->assertSame(0, CaddyConfigChange::query()->count());
        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.sync']);
    }

    public function test_sync_action_reports_imported_domains(): void
    {
        $this->mockZones(['one.example.com', 'two.example.com']);

        $this->actingAs(User::factory()->create());

        Livewire::test(ListDomains::class)
            ->callAction('syncPowerDns');

        $this->assertSame(2, Domain::query()->where('is_active', false)->count());
    }

    public function test_automatic_sync_is_cached_between_page_loads(): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('zones')->once()->andReturn([]);
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(ListDomains::class);

        Livewire::test(ListDomains::class);
    }

    public function test_sync_does_nothing_when_powerdns_is_not_configured(): void
    {
        config(['panel.pdns_api_url' => '', 'panel.pdns_api_key' => '']);

        $this->actingAs(User::factory()->create());

        Livewire::test(ListDomains::class);

        $this->assertSame(0, Domain::query()->count());
        $this->assertDatabaseMissing('activity_logs', ['event' => 'domain.sync']);
    }
}
