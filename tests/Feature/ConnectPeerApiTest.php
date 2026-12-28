<?php

namespace Tests\Feature;

use App\Models\ConnectInvite;
use App\Models\ConnectPeer;
use App\Services\Connect\ConnectInviteManager;
use App\Services\Connect\PanelIdentity;
use App\Services\Connect\PeerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ConnectPeerApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://panel-one.test']);
    }

    private function inviteKey(): string
    {
        return app(ConnectInviteManager::class)->generate('admin@example.com')['key'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function nodePayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'installation_id' => '22222222-2222-4222-8222-222222222222',
            'label' => 'panel-two',
            'url' => 'https://panel-two.test',
            'inventory' => [
                'databases' => ['app_db'],
                'folders' => ['/var/www/app'],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePeer(array $attributes = []): ConnectPeer
    {
        return ConnectPeer::query()->create(array_merge([
            'installation_id' => '22222222-2222-4222-8222-222222222222',
            'label' => 'panel-two',
            'url' => 'https://panel-two.test',
            'role' => ConnectPeer::ROLE_SLAVE,
            'status' => ConnectPeer::STATUS_AWAITING_PERMISSION,
            'peer_secret' => str_repeat('b', 64),
            'remote_inventory' => [
                'databases' => ['app_db'],
                'folders' => ['/var/www/app'],
            ],
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signedPost(ConnectPeer $peer, string $path, array $payload = [], ?string $secret = null, ?string $timestamp = null): TestResponse
    {
        $body = $payload === [] ? '{}' : (string) json_encode($payload);
        $timestamp ??= (string) time();
        $signature = PeerClient::sign($secret ?? $peer->peer_secret, $timestamp, 'POST', $path, $body);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PEER_NODE' => $peer->installation_id,
            'HTTP_X_PEER_TIMESTAMP' => $timestamp,
            'HTTP_X_PEER_SIGNATURE' => $signature,
        ], $body);
    }

    public function test_a_valid_invite_key_pairs_the_joining_server_as_server_two(): void
    {
        $key = $this->inviteKey();
        $secret = str_repeat('c', 64);

        $response = $this->withHeaders([
            'Accept' => 'application/json',
            PeerClient::HEADER_CONNECT_KEY => $key,
        ])->postJson('/api/connect/handshake', [
            'node' => $this->nodePayload(),
            'secret' => $secret,
        ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('role', 'master')
            ->assertJsonPath('node.installation_id', app(PanelIdentity::class)->id())
            ->assertJsonPath('node.url', 'https://panel-one.test');

        $peer = ConnectPeer::query()->firstOrFail();

        $this->assertSame('22222222-2222-4222-8222-222222222222', $peer->installation_id);
        $this->assertSame('panel-two', $peer->label);
        $this->assertSame('https://panel-two.test', $peer->url);
        $this->assertSame(ConnectPeer::ROLE_SLAVE, $peer->role);
        $this->assertSame(ConnectPeer::ROLE_MASTER, $peer->localRole());
        $this->assertSame($secret, $peer->peer_secret);
        $this->assertSame($this->nodePayload()['inventory'], $peer->remote_inventory);

        $invite = ConnectInvite::query()->firstOrFail();
        $this->assertNotNull($invite->used_at);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $invite->used_by_node_id);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.handshake']);
    }

    public function test_a_used_invite_key_cannot_be_replayed(): void
    {
        $key = $this->inviteKey();
        $payload = [
            'node' => $this->nodePayload(),
            'secret' => str_repeat('c', 64),
        ];

        $this->withHeaders(['Accept' => 'application/json', PeerClient::HEADER_CONNECT_KEY => $key])
            ->postJson('/api/connect/handshake', $payload)
            ->assertOk();

        $this->withHeaders(['Accept' => 'application/json', PeerClient::HEADER_CONNECT_KEY => $key])
            ->postJson('/api/connect/handshake', $payload)
            ->assertForbidden()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'This connect key is invalid, expired, or already used.');
    }

    public function test_an_expired_invite_key_is_rejected(): void
    {
        $key = $this->inviteKey();
        ConnectInvite::query()->update(['expires_at' => now()->subMinute()]);

        $this->withHeaders(['Accept' => 'application/json', PeerClient::HEADER_CONNECT_KEY => $key])
            ->postJson('/api/connect/handshake', [
                'node' => $this->nodePayload(),
                'secret' => str_repeat('c', 64),
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('connect_peers', 0);
    }

    public function test_a_handshake_claiming_this_servers_own_identity_is_rejected(): void
    {
        $key = $this->inviteKey();
        $ownId = app(PanelIdentity::class)->id();

        $this->withHeaders(['Accept' => 'application/json', PeerClient::HEADER_CONNECT_KEY => $key])
            ->postJson('/api/connect/handshake', [
                'node' => $this->nodePayload(['installation_id' => $ownId]),
                'secret' => str_repeat('c', 64),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This is your own server. Enter the other server\'s URL and key.');

        $this->assertDatabaseCount('connect_peers', 0);
        $this->assertNull(ConnectInvite::query()->firstOrFail()->used_at);
    }

    public function test_a_second_handshake_is_rejected_when_a_peer_is_already_connected(): void
    {
        $key = $this->inviteKey();
        $this->makePeer();

        $this->withHeaders(['Accept' => 'application/json', PeerClient::HEADER_CONNECT_KEY => $key])
            ->postJson('/api/connect/handshake', [
                'node' => $this->nodePayload(),
                'secret' => str_repeat('c', 64),
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This server is already connected to another server. Disconnect it first.');

        $this->assertDatabaseCount('connect_peers', 1);
    }

    public function test_handshake_validation_rejects_missing_fields(): void
    {
        $this->withHeaders(['Accept' => 'application/json', PeerClient::HEADER_CONNECT_KEY => $this->inviteKey()])
            ->postJson('/api/connect/handshake', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['node', 'secret']);
    }

    public function test_signed_approval_stores_the_peers_permissions_and_reports_its_state(): void
    {
        $peer = $this->makePeer();
        $permissions = [
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ];

        $response = $this->signedPost($peer, '/api/connect/approve', ['permissions' => $permissions]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('approved', false)
            ->assertJsonPath('permissions', null)
            ->assertJsonPath('connected', false);

        $peer->refresh();

        $this->assertSame($permissions, $peer->peer_permissions);
        $this->assertNotNull($peer->peer_approved_at);
        $this->assertSame(ConnectPeer::STATUS_AWAITING_PERMISSION, $peer->status);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.approve']);
    }

    public function test_signed_approval_connects_when_this_server_already_approved_the_same_set(): void
    {
        $permissions = [
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ];

        $peer = $this->makePeer([
            'permissions' => $permissions,
            'local_approved_at' => now(),
            'status' => ConnectPeer::STATUS_AWAITING_PEER,
            'role' => ConnectPeer::ROLE_SLAVE,
        ]);

        $this->signedPost($peer, '/api/connect/approve', ['permissions' => $permissions])
            ->assertOk()
            ->assertJsonPath('approved', true)
            ->assertJsonPath('permissions', $permissions)
            ->assertJsonPath('connected', true);

        $peer->refresh();

        $this->assertSame(ConnectPeer::STATUS_CONNECTED, $peer->status);
        $this->assertNotNull($peer->connected_at);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.connected']);
    }

    public function test_signed_approval_does_not_connect_when_the_selections_differ(): void
    {
        $permissions = [
            'databases' => ['app_db'],
            'folders' => [],
            'share_env' => false,
        ];

        $peer = $this->makePeer([
            'permissions' => [
                'databases' => ['other_db'],
                'folders' => [],
                'share_env' => false,
            ],
            'local_approved_at' => now(),
            'status' => ConnectPeer::STATUS_AWAITING_PEER,
        ]);

        $this->signedPost($peer, '/api/connect/approve', ['permissions' => $permissions])
            ->assertOk()
            ->assertJsonPath('connected', false);

        $peer->refresh();

        $this->assertSame(ConnectPeer::STATUS_AWAITING_PEER, $peer->status);
        $this->assertTrue($peer->permissionsConflict());
    }

    public function test_a_request_with_an_invalid_signature_is_rejected(): void
    {
        $peer = $this->makePeer();

        $this->signedPost($peer, '/api/connect/approve', [
            'permissions' => ['databases' => [], 'folders' => [], 'share_env' => false],
        ], secret: str_repeat('f', 64))
            ->assertUnauthorized();
    }

    public function test_a_request_with_a_stale_timestamp_is_rejected(): void
    {
        $peer = $this->makePeer();

        $this->signedPost($peer, '/api/connect/state', [], timestamp: (string) (time() - 600))
            ->assertUnauthorized();
    }

    public function test_state_returns_the_node_inventory_and_local_approval(): void
    {
        $permissions = [
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'share_env' => false,
        ];

        $peer = $this->makePeer([
            'permissions' => $permissions,
            'local_approved_at' => now(),
            'role' => ConnectPeer::ROLE_SLAVE,
        ]);

        $this->signedPost($peer, '/api/connect/state')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('role', 'master')
            ->assertJsonPath('approved', true)
            ->assertJsonPath('permissions', $permissions)
            ->assertJsonPath('connected', false)
            ->assertJsonPath('node.installation_id', app(PanelIdentity::class)->id())
            ->assertJsonPath('node.url', 'https://panel-one.test');

        $this->assertNotNull($peer->fresh()->last_seen_at);
    }

    public function test_signed_disconnect_removes_the_peer(): void
    {
        $peer = $this->makePeer();

        $this->signedPost($peer, '/api/connect/disconnect')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseCount('connect_peers', 0);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.disconnected']);
    }

    public function test_signed_sync_merges_public_plan_keys_and_returns_state(): void
    {
        $peer = $this->makePeer();
        $plan = [
            'replication_user' => 'panel_repl',
            'replication_password' => str_repeat('x', 32),
            'slave_device_id' => 'SLAVE-DEVICE-ID-5678',
            'slave_ready' => true,
            'permissions_hash' => str_repeat('a', 64),
            '_local_syncthing_api_key' => 'must-not-be-shared',
            'evil' => 'ignored',
        ];

        $response = $this->signedPost($peer, '/api/connect/sync', ['plan' => $plan]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('plan.replication_user', 'panel_repl')
            ->assertJsonPath('plan.slave_device_id', 'SLAVE-DEVICE-ID-5678')
            ->assertJsonPath('plan.slave_ready', true);

        $this->assertArrayNotHasKey('_local_syncthing_api_key', $response->json('plan'));
        $this->assertArrayNotHasKey('evil', $response->json('plan'));

        $stored = $peer->fresh()->sync_plan;

        $this->assertSame('panel_repl', $stored['replication_user']);
        $this->assertSame('SLAVE-DEVICE-ID-5678', $stored['slave_device_id']);
        $this->assertTrue($stored['slave_ready']);
        $this->assertArrayNotHasKey('_local_syncthing_api_key', $stored);
        $this->assertArrayNotHasKey('evil', $stored);
    }

    public function test_signed_retry_resets_a_failed_sync_to_pending(): void
    {
        $peer = $this->makePeer([
            'status' => ConnectPeer::STATUS_CONNECTED,
            'connected_at' => now(),
            'sync_status' => 'failed',
            'sync_error' => 'MySQL replica setup timed out.',
            'sync_plan' => [
                'replication_user' => 'panel_repl',
                'replication_password' => str_repeat('x', 32),
                'master_ready' => true,
            ],
            'sync_steps' => [
                'syncthing' => ['status' => 'done', 'message' => null],
                'mysql' => ['status' => 'failed', 'message' => 'MySQL replica setup timed out.'],
                'folders' => ['status' => 'running', 'message' => 'Joining folders…'],
            ],
        ]);

        $this->signedPost($peer, '/api/connect/retry')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sync_status', 'pending')
            ->assertJsonPath('sync_error', null);

        $peer->refresh();

        $this->assertSame('pending', $peer->sync_status);
        $this->assertNull($peer->sync_error);
        $this->assertSame('pending', $peer->sync_steps['mysql']['status']);
        $this->assertNull($peer->sync_steps['mysql']['message']);
        $this->assertSame('pending', $peer->sync_steps['folders']['status']);
        $this->assertSame('done', $peer->sync_steps['syncthing']['status']);
        $this->assertArrayNotHasKey('master_ready', $peer->sync_plan);
        $this->assertSame('panel_repl', $peer->sync_plan['replication_user']);
    }

    public function test_signed_sync_rejects_invalid_plan_values(): void
    {
        $peer = $this->makePeer();

        $this->signedPost($peer, '/api/connect/sync', [
            'plan' => ['slave_device_id' => 'not a valid id!'],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);

        $this->assertNull($peer->fresh()->sync_plan);
    }

    public function test_signed_sync_requires_a_signed_request(): void
    {
        $this->postJson('/api/connect/sync', ['plan' => ['slave_ready' => true]])
            ->assertUnauthorized();
    }

    public function test_signed_endpoints_reject_an_unknown_peer_node(): void
    {
        $peer = $this->makePeer();
        $body = '{}';
        $timestamp = (string) time();
        $signature = PeerClient::sign($peer->peer_secret, $timestamp, 'POST', '/api/connect/state', $body);

        $this->call('POST', '/api/connect/state', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PEER_NODE' => 'unknown-node',
            'HTTP_X_PEER_TIMESTAMP' => $timestamp,
            'HTTP_X_PEER_SIGNATURE' => $signature,
        ], $body)->assertUnauthorized();
    }
}
