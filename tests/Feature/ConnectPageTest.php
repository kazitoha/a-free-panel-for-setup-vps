<?php

namespace Tests\Feature;

use App\Filament\Pages\Connect;
use App\Models\ConnectInvite;
use App\Models\ConnectPeer;
use App\Models\User;
use App\Services\Connect\ConnectInviteManager;
use App\Services\Connect\ConnectPermissions;
use App\Services\Connect\ConnectSyncManager;
use App\Services\Connect\PanelIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ConnectPageTest extends TestCase
{
    use RefreshDatabase;

    private function configureOwnServer(string $url = 'https://panel-two.test'): void
    {
        config([
            'app.url' => $url,
            'panel.domain_roots' => [],
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function masterInventory(): array
    {
        return [
            'app_commit' => '1234567890ab',
            'laravel' => app()->version(),
            'php' => PHP_VERSION,
            'mysql' => '8.0.46',
            'os' => 'Ubuntu 24.04',
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'domains' => ['example.com'],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePeer(array $attributes = []): ConnectPeer
    {
        return ConnectPeer::query()->create(array_merge([
            'installation_id' => '11111111-1111-4111-8111-111111111111',
            'label' => 'panel-one',
            'url' => 'https://panel-one.test',
            'role' => ConnectPeer::ROLE_MASTER,
            'status' => ConnectPeer::STATUS_AWAITING_PERMISSION,
            'peer_secret' => str_repeat('a', 64),
            'remote_inventory' => $this->masterInventory(),
        ], $attributes));
    }

    public function test_connect_page_shows_both_pairing_cards_for_admins(): void
    {
        $this->configureOwnServer();

        $this->actingAs(User::factory()->create())
            ->get('/admin/connect')
            ->assertOk()
            ->assertSee('Add 2nd server')
            ->assertSee('Connect 1st server')
            ->assertSee('Generate invite');
    }

    public function test_generating_an_invite_shows_a_one_time_key_and_stores_only_its_hash(): void
    {
        $this->configureOwnServer('https://panel-one.test');
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(Connect::class)
            ->call('createInvite')
            ->assertSet('inviteKey', fn (mixed $key): bool => is_string($key)
                && preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $key) === 1)
            ->assertNotified('Invite generated');

        $key = (string) $component->get('inviteKey');
        $invite = ConnectInvite::query()->firstOrFail();

        $this->assertSame(hash('sha256', str_replace('-', '', $key)), $invite->token_hash);
        $this->assertTrue($invite->expires_at->isFuture());
        $this->assertDatabaseMissing('connect_invites', ['token_hash' => $key]);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.invite']);

        Livewire::test(Connect::class)
            ->assertSet('inviteKey', null)
            ->assertSee('An invite is active');
    }

    public function test_generating_a_new_invite_revokes_the_previous_key(): void
    {
        $this->configureOwnServer('https://panel-one.test');
        $this->actingAs(User::factory()->create());

        $invites = app(ConnectInviteManager::class);
        $component = Livewire::test(Connect::class)
            ->call('createInvite');

        $firstKey = (string) $component->get('inviteKey');
        $this->assertNotNull($invites->findUsable($firstKey));

        $component->call('createInvite');

        $secondKey = (string) $component->get('inviteKey');
        $this->assertNotSame($firstKey, $secondKey);
        $this->assertNull($invites->findUsable($firstKey));
        $this->assertNotNull($invites->findUsable($secondKey));
    }

    public function test_self_connect_with_own_url_shows_the_own_server_message_without_calling_http(): void
    {
        $this->configureOwnServer('https://panel-one.test');
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(Connect::class)->call('createInvite');
        $key = (string) $component->get('inviteKey');

        $component
            ->set('peerUrlInput', 'https://panel-one.test/admin/connect')
            ->set('peerKeyInput', $key)
            ->call('connect')
            ->assertSet('connectError', 'This is your own server. Enter the other server\'s URL and key.');

        $this->assertDatabaseCount('connect_peers', 0);
        Http::assertNothingSent();
    }

    public function test_self_connect_through_another_hostname_is_detected_from_the_handshake_identity(): void
    {
        $this->configureOwnServer('https://panel-one.test');
        $this->actingAs(User::factory()->create());
        $ownId = app(PanelIdentity::class)->id();

        Http::fake([
            'https://alias.panel-one.test/api/connect/handshake' => Http::response([
                'ok' => true,
                'role' => 'master',
                'node' => [
                    'installation_id' => $ownId,
                    'label' => 'same-server',
                    'url' => 'https://panel-one.test',
                    'inventory' => $this->masterInventory(),
                ],
            ]),
        ]);

        Livewire::test(Connect::class)
            ->set('peerUrlInput', 'https://alias.panel-one.test')
            ->set('peerKeyInput', 'AAAA-BBBB-CCCC-DDDD')
            ->call('connect')
            ->assertSet('connectError', 'This is your own server. Enter the other server\'s URL and key.');

        $this->assertDatabaseCount('connect_peers', 0);
    }

    public function test_joining_server_one_stores_the_peer_and_shows_the_comparison(): void
    {
        $this->configureOwnServer('https://panel-two.test');
        $this->actingAs(User::factory()->create());

        Http::fake([
            'https://panel-one.test/api/connect/handshake' => Http::response([
                'ok' => true,
                'role' => 'master',
                'node' => [
                    'installation_id' => '11111111-1111-4111-8111-111111111111',
                    'label' => 'panel-one',
                    'url' => 'https://panel-one.test',
                    'inventory' => $this->masterInventory(),
                ],
            ]),
        ]);

        Livewire::test(Connect::class)
            ->set('peerUrlInput', 'https://panel-one.test/')
            ->set('peerKeyInput', 'abcd-efgh-jkln-mnpq')
            ->call('connect')
            ->assertSet('connectError', null)
            ->assertSet('selectedDatabases', ['app_db'])
            ->assertSet('selectedFolders', ['/var/www/app'])
            ->assertSee('Server 2 (Slave)')
            ->assertSee('Server 1 (Master)')
            ->assertSee('app_db')
            ->assertNotified('Connection established');

        $peer = ConnectPeer::query()->firstOrFail();

        $this->assertSame('https://panel-one.test', $peer->url);
        $this->assertSame('master', $peer->role);
        $this->assertSame('slave', $peer->localRole());
        $this->assertSame(ConnectPeer::STATUS_AWAITING_PERMISSION, $peer->status);
        $this->assertSame($this->masterInventory(), $peer->remote_inventory);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.handshake']);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://panel-one.test/api/connect/handshake'
            && $request->hasHeader('X-Connect-Key', 'abcd-efgh-jkln-mnpq')
            && $request['secret'] !== ''
            && $request['node']['installation_id'] === app(PanelIdentity::class)->id());
    }

    public function test_approving_shares_the_selection_and_waits_for_the_peer(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());
        $peer = $this->makePeer();

        Http::fake([
            'https://panel-one.test/api/connect/approve' => Http::response([
                'ok' => true,
                'approved' => false,
                'approved_at' => null,
                'permissions' => null,
                'connected' => false,
            ]),
        ]);

        Livewire::test(Connect::class)
            ->call('approve')
            ->assertHasNoErrors()
            ->assertSet('approvalError', null)
            ->assertNotified('Approval sent');

        $peer->refresh();

        $this->assertSame([
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ], $peer->permissions);
        $this->assertNotNull($peer->local_approved_at);
        $this->assertSame(ConnectPeer::STATUS_AWAITING_PEER, $peer->status);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.approve']);
    }

    public function test_approval_connects_the_servers_when_the_peer_already_approved_the_same_set(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());
        $peer = $this->makePeer();

        $permissions = [
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ];

        Http::fake([
            'https://panel-one.test/api/connect/approve' => Http::response([
                'ok' => true,
                'approved' => true,
                'approved_at' => now()->toIso8601String(),
                'permissions' => $permissions,
                'connected' => true,
            ]),
        ]);

        Livewire::test(Connect::class)
            ->call('approve')
            ->assertSet('approvalError', null)
            ->assertNotified('Servers connected');

        $peer->refresh();

        $this->assertSame($permissions, $peer->permissions);
        $this->assertSame($permissions, $peer->peer_permissions);
        $this->assertSame(ConnectPeer::STATUS_CONNECTED, $peer->status);
        $this->assertNotNull($peer->connected_at);
        $this->assertSame('pending', $peer->sync_status);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.connected']);
    }

    public function test_connected_page_shows_sync_progress_and_requeues_both_servers_after_a_failure(): void
    {
        $this->configureOwnServer();
        Http::preventStrayRequests();
        Http::fake([
            'https://panel-one.test/api/connect/retry' => Http::response([
                'ok' => true,
                'sync_status' => 'pending',
                'sync_steps' => [
                    'syncthing' => ['status' => 'done', 'message' => null],
                    'mysql' => ['status' => 'pending', 'message' => null],
                    'folders' => ['status' => 'pending', 'message' => null],
                ],
                'sync_error' => null,
            ]),
        ]);
        $this->actingAs(User::factory()->create());

        $peer = $this->makePeer([
            'status' => ConnectPeer::STATUS_CONNECTED,
            'connected_at' => now(),
            'permissions' => ['databases' => ['app_db'], 'folders' => ['/var/www/app'], 'share_env' => false],
            'peer_permissions' => ['databases' => ['app_db'], 'folders' => ['/var/www/app'], 'share_env' => false],
            'local_approved_at' => now(),
            'peer_approved_at' => now(),
            'sync_status' => 'failed',
            'sync_error' => 'MySQL dump failed: access denied',
            'sync_steps' => [
                'syncthing' => ['status' => 'done', 'message' => null],
                'mysql' => ['status' => 'failed', 'message' => 'MySQL dump failed: access denied'],
                'folders' => ['status' => 'pending', 'message' => null],
            ],
            'peer_sync_status' => 'failed',
            'peer_sync_error' => 'The other server timed out.',
            'peer_sync_at' => now(),
        ]);

        Livewire::test(Connect::class)
            ->assertSee('Data sync')
            ->assertSee('Sync failed')
            ->assertSee('MySQL dump failed: access denied')
            ->assertSee('Backup and create MySQL replica')
            ->assertSee('Retry sync')
            ->assertSee('Server 1 (Master) sync status')
            ->assertSee('The other server timed out.')
            ->call('retrySync')
            ->assertNotified('Sync queued');

        $peer->refresh();

        $this->assertSame('pending', $peer->sync_status);
        $this->assertNull($peer->sync_error);
        $this->assertSame('pending', $peer->sync_steps['mysql']['status']);
        $this->assertSame('pending', $peer->peer_sync_status);
        $this->assertNull($peer->peer_sync_error);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://panel-one.test/api/connect/retry'
            && $request->method() === 'POST'
            && $request->hasHeader('X-Peer-Signature'));
    }

    public function test_waiting_page_shows_peer_failure_and_offers_retry(): void
    {
        $this->configureOwnServer();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());

        $this->makePeer([
            'status' => ConnectPeer::STATUS_CONNECTED,
            'connected_at' => now(),
            'permissions' => ['databases' => ['app_db'], 'folders' => ['/var/www/app'], 'share_env' => false],
            'peer_permissions' => ['databases' => ['app_db'], 'folders' => ['/var/www/app'], 'share_env' => false],
            'local_approved_at' => now(),
            'peer_approved_at' => now(),
            'sync_status' => 'waiting',
            'sync_error' => 'Waiting for Server 2 to finish the replica and folder setup.',
            'sync_steps' => [
                'syncthing' => ['status' => 'done', 'message' => null],
                'mysql' => ['status' => 'done', 'message' => null],
                'folders' => ['status' => 'done', 'message' => null],
            ],
            'peer_sync_status' => 'failed',
            'peer_sync_error' => 'MySQL dump timed out.',
            'peer_sync_at' => now(),
        ]);

        Livewire::test(Connect::class)
            ->assertSee('Waiting for peer')
            ->assertSee('Server 1 (Master) sync status')
            ->assertSee('MySQL dump timed out.')
            ->assertSee('Retry sync');
    }

    public function test_connected_page_marks_a_synced_connection(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());

        $this->makePeer([
            'status' => ConnectPeer::STATUS_CONNECTED,
            'connected_at' => now(),
            'permissions' => ['databases' => ['app_db'], 'folders' => ['/var/www/app'], 'share_env' => false],
            'peer_permissions' => ['databases' => ['app_db'], 'folders' => ['/var/www/app'], 'share_env' => false],
            'local_approved_at' => now(),
            'peer_approved_at' => now(),
            'sync_status' => 'synced',
            'sync_finished_at' => now(),
            'sync_steps' => [
                'syncthing' => ['status' => 'done', 'message' => null],
                'mysql' => ['status' => 'done', 'message' => null],
                'folders' => ['status' => 'done', 'message' => null],
            ],
        ]);

        Livewire::test(Connect::class)
            ->assertSee('Servers connected and synced')
            ->assertSee('Synced')
            ->assertDontSee('Retry sync');
    }

    public function test_approval_requires_a_selection_from_server_one(): void
    {
        $this->configureOwnServer();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        $peer = $this->makePeer();

        Livewire::test(Connect::class)
            ->set('selectedDatabases', [])
            ->set('selectedFolders', [])
            ->call('approve')
            ->assertSet('approvalError', 'Select at least one database or folder to share.');

        $this->assertNull($peer->fresh()->local_approved_at);
    }

    public function test_approval_rejects_a_database_that_server_one_does_not_have(): void
    {
        $this->configureOwnServer();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        $peer = $this->makePeer();

        Livewire::test(Connect::class)
            ->set('selectedDatabases', ['ghost_db'])
            ->set('selectedFolders', [])
            ->call('approve')
            ->assertSet('approvalError', 'These databases are not available on Server 1: ghost_db.');

        $this->assertNull($peer->fresh()->local_approved_at);
    }

    public function test_page_warns_when_the_two_servers_approved_different_selections(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());
        $peer = $this->makePeer([
            'permissions' => ['databases' => ['app_db'], 'folders' => [], 'share_env' => false],
            'peer_permissions' => ['databases' => ['other_db'], 'folders' => [], 'share_env' => false],
            'local_approved_at' => now(),
            'peer_approved_at' => now(),
            'status' => ConnectPeer::STATUS_AWAITING_PEER,
        ]);

        $this->assertTrue($peer->permissionsConflict());

        Livewire::test(Connect::class)
            ->assertSee('Selections differ')
            ->assertSee('The other server approved a different selection.');
    }

    public function test_polling_syncs_the_peers_approval_and_marks_the_connection_connected(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());

        $permissions = [
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ];

        $peer = $this->makePeer([
            'permissions' => $permissions,
            'local_approved_at' => now(),
            'status' => ConnectPeer::STATUS_AWAITING_PEER,
        ]);

        Http::fake([
            'https://panel-one.test/api/connect/state' => Http::response([
                'ok' => true,
                'role' => 'master',
                'node' => [
                    'installation_id' => $peer->installation_id,
                    'label' => 'panel-one',
                    'url' => 'https://panel-one.test',
                    'inventory' => $this->masterInventory(),
                ],
                'approved' => true,
                'approved_at' => now()->toIso8601String(),
                'permissions' => $permissions,
                'connected' => true,
            ]),
        ]);

        Livewire::test(Connect::class)
            ->call('poll')
            ->assertSee('Servers connected');

        $peer->refresh();

        $this->assertSame(ConnectPeer::STATUS_CONNECTED, $peer->status);
        $this->assertNotNull($peer->connected_at);
        $this->assertNotNull($peer->peer_approved_at);
    }

    public function test_disconnecting_removes_the_peer_and_notifies_it(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());
        $peer = $this->makePeer();

        Http::fake([
            'https://panel-one.test/api/connect/disconnect' => Http::response(['ok' => true]),
        ]);

        Livewire::test(Connect::class)
            ->call('disconnect')
            ->assertNotified('Disconnected')
            ->assertSee('Connect 1st server');

        $this->assertDatabaseCount('connect_peers', 0);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.disconnected']);
    }

    public function test_connecting_again_while_already_connected_is_rejected(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());
        $this->makePeer();

        Livewire::test(Connect::class)
            ->set('peerUrlInput', 'https://panel-two.test')
            ->set('peerKeyInput', 'AAAA-BBBB-CCCC-DDDD')
            ->call('connect')
            ->assertSet('connectError', 'This server is already connected to panel-one. Disconnect it first.');
    }

    public function test_selection_controls_select_and_clear_all_items(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());

        $inventory = $this->masterInventory();
        $inventory['databases'] = ['app_db', 'extra_db'];
        $inventory['folders'] = ['/var/www/app', '/var/www/new'];

        $this->makePeer(['remote_inventory' => $inventory]);

        Livewire::test(Connect::class)
            ->call('clearDatabases')
            ->assertSet('selectedDatabases', [])
            ->call('clearFolders')
            ->assertSet('selectedFolders', [])
            ->call('selectAllDatabases')
            ->assertSet('selectedDatabases', ['app_db', 'extra_db'])
            ->call('selectAllFolders')
            ->assertSet('selectedFolders', ['/var/www/app', '/var/www/new']);
    }

    public function test_synced_page_lists_unshared_items_and_one_click_add_requeues_sync(): void
    {
        $this->configureOwnServer();
        $this->actingAs(User::factory()->create());

        $permissions = [
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ];
        $newPermissions = [
            'databases' => ['app_db', 'extra_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ];

        Http::fake([
            'https://panel-one.test/api/connect/approve' => Http::response([
                'ok' => true,
                'approved' => true,
                'approved_at' => now()->toIso8601String(),
                'permissions' => $newPermissions,
                'connected' => true,
            ]),
        ]);

        $inventory = $this->masterInventory();
        $inventory['databases'] = ['app_db', 'extra_db'];

        $peer = $this->makePeer([
            'status' => ConnectPeer::STATUS_CONNECTED,
            'connected_at' => now(),
            'local_approved_at' => now(),
            'peer_approved_at' => now(),
            'permissions' => $permissions,
            'peer_permissions' => $permissions,
            'remote_inventory' => $inventory,
            'sync_status' => ConnectSyncManager::STATUS_SYNCED,
            'sync_finished_at' => now(),
            'sync_steps' => [
                'syncthing' => ['status' => 'done', 'message' => null],
                'mysql' => ['status' => 'done', 'message' => null],
                'folders' => ['status' => 'done', 'message' => null],
            ],
            'sync_plan' => [
                'master_device_id' => 'MASTER-DEVICE-ID-1234',
                'slave_device_id' => 'SLAVE-DEVICE-ID-5678',
                'replication_user' => 'panel_repl',
                'replication_password' => 'replication-secret-123456',
                'master_ready' => true,
                'slave_ready' => true,
                'permissions_hash' => ConnectPermissions::hash($permissions),
            ],
        ]);

        Livewire::test(Connect::class)
            ->assertSee('Servers connected and synced')
            ->assertSee('Not syncing yet')
            ->assertSee('extra_db')
            ->assertSee('Add to sync')
            ->call('addSharedItem', 'databases', 'extra_db')
            ->assertNotified('Added to sync')
            ->assertSet('selectedDatabases', ['app_db', 'extra_db']);

        $peer->refresh();

        $this->assertSame($newPermissions, $peer->permissions);
        $this->assertSame($newPermissions, $peer->peer_permissions);
        $this->assertSame(ConnectSyncManager::STATUS_PENDING, $peer->sync_status);
        $this->assertNull($peer->sync_steps);
        $this->assertArrayNotHasKey('master_ready', $peer->sync_plan);
        $this->assertArrayNotHasKey('slave_ready', $peer->sync_plan);
        $this->assertSame(
            ConnectPermissions::hash($newPermissions),
            $peer->sync_plan['permissions_hash'],
        );
    }

    public function test_synced_page_explains_items_that_exist_only_on_this_server(): void
    {
        $base = sys_get_temp_dir().'/connect-local-only-'.bin2hex(random_bytes(6));
        mkdir($base.'/local-only-site', 0755, true);

        try {
            $this->configureOwnServer();
            config(['panel.domain_roots' => [$base]]);
            $this->actingAs(User::factory()->create());

            $permissions = [
                'databases' => ['app_db'],
                'folders' => ['/var/www/app'],
                'share_env' => false,
            ];

            $this->makePeer([
                'status' => ConnectPeer::STATUS_CONNECTED,
                'connected_at' => now(),
                'local_approved_at' => now(),
                'peer_approved_at' => now(),
                'permissions' => $permissions,
                'peer_permissions' => $permissions,
                'sync_status' => ConnectSyncManager::STATUS_SYNCED,
                'sync_finished_at' => now(),
            ]);

            Livewire::test(Connect::class)
                ->assertSee('Only on Server 2 (this server)')
                ->assertSee('local-only-site')
                ->assertSee('create or copy them on Server 1 first');
        } finally {
            File::deleteDirectory($base);
        }
    }
}
