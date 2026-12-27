<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageDns;
use App\Models\User;
use App\Services\PowerDnsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class ManageDnsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_dns_page_shows_configuration_notice_when_api_is_missing(): void
    {
        config(['panel.pdns_api_url' => '', 'panel.pdns_api_key' => '']);

        $admin = User::factory()->create();
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($admin)
            ->get('/admin/dns')
            ->assertOk()
            ->assertSee('PowerDNS API is not configured');

        $this->actingAs($operator)
            ->get('/admin/dns')
            ->assertForbidden();
    }

    public function test_admin_can_create_a_zone_and_records(): void
    {
        config(['panel.server_ip' => '203.0.113.10', 'panel.pdns_default_nameservers' => ['ns1.example.com']]);

        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('zones')->andReturn([]);
            $mock->shouldReceive('createZone')->once()->with('example.com', ['ns1.example.com']);
            $mock->shouldReceive('addRecord')->once()->with('example.com', '@', 'A', '203.0.113.10', 3600);
            $mock->shouldReceive('addRecord')->once()->with('example.com', 'www', 'A', '203.0.113.10', 3600);
            $mock->shouldReceive('addRecord')->once()->with('example.com', 'mail', 'A', '203.0.113.10', 3600, null);
            $mock->shouldReceive('records')->andReturn([
                ['name' => 'example.com', 'type' => 'A', 'ttl' => 3600, 'content' => '203.0.113.10', 'disabled' => false],
            ]);
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(ManageDns::class)
            ->set('newZone.name', 'example.com')
            ->set('newZone.nameservers', 'ns1.example.com')
            ->call('createZone')
            ->assertSet('zone', 'example.com')
            ->set('newRecord.name', 'mail')
            ->set('newRecord.type', 'A')
            ->set('newRecord.content', '203.0.113.10')
            ->call('createRecord')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('activity_logs', ['event' => 'dns.zone.create']);
    }

    public function test_record_validation_rejects_invalid_type(): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('zones')->andReturn([]);
            $mock->shouldReceive('records')->andReturn([]);
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(ManageDns::class)
            ->set('zone', 'example.com')
            ->set('newRecord.type', 'INVALID')
            ->set('newRecord.content', 'x')
            ->call('createRecord')
            ->assertHasErrors(['newRecord.type']);
    }

    public function test_delete_record_invokes_client(): void
    {
        $this->mock(PowerDnsClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('configured')->andReturnTrue();
            $mock->shouldReceive('records')->andReturn([
                ['name' => 'www.example.com', 'type' => 'A', 'ttl' => 300, 'content' => '203.0.113.10', 'disabled' => false],
            ]);
            $mock->shouldReceive('deleteRecord')->once()->with('example.com', 'www.example.com', 'A', '203.0.113.10');
        });

        $this->actingAs(User::factory()->create());

        Livewire::test(ManageDns::class)
            ->set('zone', 'example.com')
            ->call('deleteRecord', 0);

        $this->assertDatabaseHas('activity_logs', ['event' => 'dns.record.delete']);
    }
}
