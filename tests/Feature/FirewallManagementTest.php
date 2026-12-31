<?php

namespace Tests\Feature;

use App\Filament\Pages\ManagePorts;
use App\Models\User;
use App\Services\Security\FirewallAgent;
use App\Services\Security\FirewallManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class FirewallManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_ports_page_requires_authentication(): void
    {
        $this->get('/admin/ports')
            ->assertRedirect('/admin/login');
    }

    public function test_ports_page_loads_for_authenticated_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin/ports')
            ->assertOk()
            ->assertSee('Firewall & ports')
            ->assertSee('UFW firewall')
            ->assertSee('Firewall helper is not ready');
    }

    public function test_valid_firewall_rule_is_queued_and_recorded(): void
    {
        $this->activeFirewallSnapshot();
        $user = User::factory()->create(['email' => 'admin@example.test']);

        $this->actingAs($user);
        Livewire::test(ManagePorts::class)
            ->set('data.operation', 'allow')
            ->set('data.port', 8080)
            ->set('data.protocol', 'tcp')
            ->set('data.source', '')
            ->call('requestRule')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('firewall_rule_changes', [
            'operation' => 'allow',
            'port' => 8080,
            'protocol' => 'tcp',
            'source' => null,
            'requested_by' => 'admin@example.test',
            'status' => 'requested',
        ]);
    }

    public function test_invalid_port_is_rejected_without_queuing_a_change(): void
    {
        $this->activeFirewallSnapshot();
        $user = User::factory()->create();

        $this->actingAs($user);
        Livewire::test(ManagePorts::class)
            ->set('data.operation', 'allow')
            ->set('data.port', 65536)
            ->set('data.protocol', 'tcp')
            ->set('data.source', '')
            ->call('requestRule')
            ->assertHasErrors(['data.port']);

        $this->assertDatabaseCount('firewall_rule_changes', 0);
    }

    public function test_ssh_port_cannot_be_changed_from_the_panel(): void
    {
        $this->activeFirewallSnapshot(sshPorts: [2222]);

        try {
            app(FirewallManager::class)->requestRule('deny', 2222, 'tcp', null, 'admin@example.test');
            $this->fail('The active SSH port must not be changed from the panel.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('SSH port is protected', $exception->getMessage());
        }

        $this->assertDatabaseCount('firewall_rule_changes', 0);
    }

    public function test_source_must_be_a_single_valid_ip_address(): void
    {
        $this->activeFirewallSnapshot();

        try {
            app(FirewallManager::class)->requestRule(
                'allow',
                8080,
                'tcp',
                '127.0.0.1;id',
                'admin@example.test',
            );
            $this->fail('A shell-like source value must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('single valid IP', $exception->getMessage());
        }

        $this->assertDatabaseCount('firewall_rule_changes', 0);
    }

    public function test_existing_manageable_rule_can_be_queued_for_removal(): void
    {
        $ruleKey = str_repeat('b', 64);
        $this->activeFirewallSnapshot(rules: [[
            'rule_key' => $ruleKey,
            'port' => 8443,
            'protocol' => 'tcp',
            'source' => 'Anywhere',
            'manageable' => true,
            'protected' => false,
            'protected_reason' => null,
        ]]);

        app(FirewallManager::class)->requestDeletion($ruleKey, 'admin@example.test');

        $this->assertDatabaseHas('firewall_rule_changes', [
            'operation' => 'delete',
            'rule_key' => $ruleKey,
            'port' => 8443,
            'protocol' => 'tcp',
            'requested_by' => 'admin@example.test',
            'status' => 'requested',
        ]);
    }

    public function test_ssh_rule_cannot_be_removed_from_the_panel(): void
    {
        $ruleKey = str_repeat('a', 64);
        $this->activeFirewallSnapshot(sshPorts: [2222], rules: [[
            'rule_key' => $ruleKey,
            'port' => 2222,
            'protocol' => 'tcp',
            'source' => 'Anywhere',
            'manageable' => true,
            'protected' => true,
            'protected_reason' => 'The active SSH port is protected.',
        ]]);

        try {
            app(FirewallManager::class)->requestDeletion($ruleKey, 'admin@example.test');
            $this->fail('The active SSH rule must not be removable from the panel.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('SSH', $exception->getMessage());
        }

        $this->assertDatabaseCount('firewall_rule_changes', 0);
    }

    public function test_requested_rule_is_processed_by_the_restricted_agent(): void
    {
        $this->activeFirewallSnapshot();
        $change = app(FirewallManager::class)->requestRule(
            'allow',
            8443,
            'tcp',
            '192.0.2.10',
            'admin@example.test',
        );
        $this->mock(FirewallAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('available')->andReturn(true);
            $mock->shouldReceive('apply')
                ->once()
                ->with([
                    'operation' => 'allow',
                    'port' => 8443,
                    'protocol' => 'tcp',
                    'source' => '192.0.2.10',
                ])
                ->andReturn(['ok' => true, 'message' => 'Allow rule applied.']);
        });

        $processed = app(FirewallManager::class)->processRequested();

        $this->assertSame(1, $processed);
        $this->assertSame('success', $change->refresh()->status);
        $this->assertSame('Firewall rule updated.', $change->message);
        $this->assertNotNull($change->completed_at);
    }

    /**
     * @param  list<int>  $sshPorts
     */
    private function activeFirewallSnapshot(array $sshPorts = [2222], array $rules = []): void
    {
        Cache::put('firewall.snapshot', [
            'available' => true,
            'active' => true,
            'default_incoming' => 'deny',
            'default_outgoing' => 'allow',
            'ssh_ports' => $sshPorts,
            'rules' => $rules,
            'fail2ban_rules' => 0,
            'unmanaged_rules' => 0,
            'listeners' => [],
            'error' => null,
            'updated_at' => now()->toIso8601String(),
        ], now()->addMinutes(2));
    }
}
