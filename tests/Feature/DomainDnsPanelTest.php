<?php

namespace Tests\Feature;

use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Livewire\DomainDnsPanel;
use App\Models\Domain;
use App\Models\User;
use App\Services\Dns\PowerDnsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DomainDnsPanelTest extends TestCase
{
    use RefreshDatabase;

    private function domainWithZone(string $domain = 'example.com'): Domain
    {
        return Domain::factory()->create([
            'domain' => $domain,
            'dns_zone' => $domain,
        ]);
    }

    public function test_opening_dns_for_a_domain_without_a_zone_creates_it_and_shows_records(): void
    {
        config(['panel.server_ip' => '203.0.113.10']);

        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('findZone')->with('example.com')->andReturn(null);
            $mock->shouldReceive('createZone')->once()->with('example.com');
            $mock->shouldReceive('addRecord')->once()->with('example.com', '@', 'A', '203.0.113.10', 3600);
            $mock->shouldReceive('addRecord')->once()->with('example.com', 'www', 'A', '203.0.113.10', 3600);
            $mock->shouldReceive('records')->andReturn([
                ['name' => 'example.com', 'type' => 'A', 'ttl' => 3600, 'content' => '203.0.113.10', 'disabled' => false],
            ]);
        });

        $this->actingAs(User::factory()->create());

        $domain = Domain::factory()->create(['domain' => 'example.com', 'dns_zone' => null]);

        Livewire::test(DomainDnsPanel::class, ['domain' => $domain])
            ->assertSee('example.com')
            ->assertSee('203.0.113.10');

        $this->assertSame('example.com', $domain->fresh()->dns_zone);
        $this->assertDatabaseHas('activity_logs', ['event' => 'domain.dns']);
    }

    public function test_admin_can_add_a_dns_record(): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('records')->andReturn([]);
            $mock->shouldReceive('addRecord')->once()->with('example.com', 'mail', 'A', '203.0.113.10', 600, null);
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(DomainDnsPanel::class, ['domain' => $this->domainWithZone()])
            ->set('newRecord.name', 'mail')
            ->set('newRecord.type', 'A')
            ->set('newRecord.ttl', 600)
            ->set('newRecord.content', '203.0.113.10')
            ->call('createRecord')
            ->assertHasNoErrors()
            ->assertSet('newRecord.content', '');

        $this->assertDatabaseHas('activity_logs', ['event' => 'dns.record.create']);
    }

    public function test_record_validation_rejects_an_invalid_type(): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('records')->andReturn([]);
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(DomainDnsPanel::class, ['domain' => $this->domainWithZone()])
            ->set('newRecord.type', 'INVALID')
            ->set('newRecord.content', 'x')
            ->call('createRecord')
            ->assertHasErrors(['newRecord.type']);
    }

    public function test_admin_can_edit_a_dns_record(): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('records')->andReturn([
                ['name' => 'www.example.com', 'type' => 'A', 'ttl' => 300, 'content' => '203.0.113.10', 'disabled' => false],
            ]);
            $mock->shouldReceive('updateRecord')->once()->with(
                'example.com',
                'www.example.com',
                'A',
                '203.0.113.10',
                'www.example.com',
                'A',
                '203.0.113.11',
                600,
                null,
            );
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(DomainDnsPanel::class, ['domain' => $this->domainWithZone()])
            ->call('startEdit', 0)
            ->set('editRecord.ttl', 600)
            ->set('editRecord.content', '203.0.113.11')
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->assertSet('editRecord', null);

        $this->assertDatabaseHas('activity_logs', ['event' => 'dns.record.update']);
    }

    public function test_admin_can_delete_a_dns_record(): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('records')->andReturn([
                ['name' => 'www.example.com', 'type' => 'A', 'ttl' => 300, 'content' => '203.0.113.10', 'disabled' => false],
            ]);
            $mock->shouldReceive('deleteRecord')->once()->with('example.com', 'www.example.com', 'A', '203.0.113.10');
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(DomainDnsPanel::class, ['domain' => $this->domainWithZone()])
            ->call('deleteRecord', 0);

        $this->assertDatabaseHas('activity_logs', ['event' => 'dns.record.delete']);
    }

    public function test_zone_creation_failure_is_not_masked_by_the_following_zone_read(): void
    {
        config(['panel.server_ip' => '203.0.113.10']);

        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('findZone')->andReturn(null);
            $mock->shouldReceive('createZone')->andThrow(new \RuntimeException('The MySQL server is running with the --read-only option (HTTP 500)'));
            $mock->shouldReceive('records')->andThrow(new \RuntimeException('Not Found (HTTP 404)'));
        });

        $this->actingAs(User::factory()->create());

        $domain = Domain::factory()->create(['domain' => 'example.com', 'dns_zone' => null]);

        Livewire::test(DomainDnsPanel::class, ['domain' => $domain])
            ->assertSee('read-only option')
            ->assertDontSee('Not Found (HTTP 404)');
    }

    public function test_cloudflare_domain_does_not_create_a_local_powerdns_zone(): void
    {
        config([
            'panel.server_ip' => '203.0.113.10',
            'panel.cloudflare_api_token' => '',
        ]);

        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('findZone');
            $mock->shouldNotReceive('createZone');
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('records')->never();
        });

        $this->actingAs(User::factory()->create());

        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'dns_provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
            'dns_zone' => null,
        ]);

        Livewire::test(DomainDnsPanel::class, ['domain' => $domain])
            ->assertSee('Cloudflare DNS')
            ->assertSee('Cloudflare API token is not configured')
            ->assertSee('203.0.113.10');

        $this->assertNull($domain->fresh()->dns_zone);
        $this->assertDatabaseMissing('activity_logs', ['event' => 'domain.dns']);
    }

    public function test_unconfigured_powerdns_points_admin_to_the_setup_page(): void
    {
        config([
            'panel.pdns_api_url' => '',
            'panel.pdns_api_key' => '',
        ]);

        $this->actingAs(User::factory()->create());

        Livewire::test(DomainDnsPanel::class, ['domain' => $this->domainWithZone()])
            ->assertSee('PowerDNS is not connected yet')
            ->assertSee('Setup page')
            ->assertDontSee('PDNS_API_KEY');
    }

    public function test_operator_cannot_open_the_dns_editor(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR]));

        $this->withoutExceptionHandling();
        $this->expectException(HttpException::class);

        Livewire::test(DomainDnsPanel::class, ['domain' => $this->domainWithZone()]);
    }

    public function test_domains_table_lists_every_domain_and_opens_the_dns_modal(): void
    {
        config(['panel.server_ip' => '203.0.113.10']);

        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('records')->andReturn([
                ['name' => 'www.example.com', 'type' => 'A', 'ttl' => 3600, 'content' => '203.0.113.10', 'disabled' => false],
            ]);
        });

        $active = $this->domainWithZone('active.example.com');
        $inactive = Domain::factory()->inactive()->create([
            'domain' => 'inactive.example.com',
            'dns_zone' => 'inactive.example.com',
        ]);

        $this->actingAs(User::factory()->create());

        Livewire::test(ListDomains::class)
            ->assertCanSeeTableRecords([$active, $inactive])
            ->assertTableActionExists('dns', record: $active)
            ->assertTableActionHasLabel('dns', 'DNS', record: $active)
            ->mountTableAction('dns', $active);
    }
}
