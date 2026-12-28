<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ConnectPeer;
use App\Services\Connect\ConnectAgent;
use App\Services\Connect\ConnectException;
use App\Services\Connect\ConnectSyncManager;
use App\Services\Connect\PeerClient;
use App\Services\Connect\SyncthingClient;
use App\Services\Connect\SyncthingClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ConnectSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://panel-one.test']);

        $this->base = sys_get_temp_dir().'/panel-connect-sync-'.bin2hex(random_bytes(6));
        $this->folder = $this->base.'/app';
        mkdir($this->folder, 0755, true);

        config(['panel.domain_roots' => [$this->base]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePeer(array $attributes = []): ConnectPeer
    {
        return ConnectPeer::query()->create(array_merge([
            'installation_id' => '11111111-1111-4111-8111-111111111111',
            'label' => 'panel-two',
            'url' => 'https://203.0.113.20',
            'role' => ConnectPeer::ROLE_SLAVE,
            'status' => ConnectPeer::STATUS_CONNECTED,
            'peer_secret' => str_repeat('a', 64),
            'permissions' => [
                'databases' => ['app_db'],
                'folders' => [$this->folder],
                'share_env' => false,
            ],
            'connected_at' => now(),
            'sync_status' => ConnectSyncManager::STATUS_PENDING,
        ], $attributes));
    }

    public function test_master_applies_mysql_master_and_shares_the_selected_folders(): void
    {
        $peer = $this->makePeer();

        $this->mock(ConnectAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('syncthingEnsure')
                ->once()
                ->with(['peer_host' => '203.0.113.20'])
                ->andReturn([
                    'ok' => true,
                    'api_key' => 'master-api-key',
                    'device_id' => 'MASTER-DEVICE-ID-1234',
                ]);

            $mock->shouldReceive('mysqlMaster')
                ->once()
                ->with(Mockery::on(fn (array $params): bool => $params['replica_host'] === '203.0.113.20'
                    && $params['replica_user'] === 'panel_repl'
                    && is_string($params['replica_password'])
                    && strlen($params['replica_password']) >= 32
                    && $params['server_id'] === '101'))
                ->andReturn(['ok' => true]);
        });

        $syncthing = Mockery::mock(SyncthingClient::class);
        $syncthing->shouldReceive('ensureDevice')
            ->once()
            ->with('SLAVE-DEVICE-ID-5678', 'panel-two', 'tcp://203.0.113.20:22000');
        $syncthing->shouldReceive('ensureFolder')
            ->once()
            ->with(
                Mockery::on(fn (string $id): bool => preg_match('/^panel-[a-f0-9]{12}$/', $id) === 1),
                'app',
                $this->folder,
                'MASTER-DEVICE-ID-1234',
                'SLAVE-DEVICE-ID-5678',
            );

        $this->mock(SyncthingClientFactory::class, function (MockInterface $mock) use ($syncthing): void {
            $mock->shouldReceive('make')->once()->with('master-api-key')->andReturn($syncthing);
        });

        $pushedPlans = [];
        $this->mock(PeerClient::class, function (MockInterface $mock) use (&$pushedPlans): void {
            $mock->shouldReceive('sync')
                ->twice()
                ->andReturnUsing(function (ConnectPeer $peer, array $plan) use (&$pushedPlans): array {
                    $pushedPlans[] = $plan;

                    return [
                        'ok' => true,
                        'plan' => [
                            'slave_device_id' => 'SLAVE-DEVICE-ID-5678',
                            'slave_ready' => true,
                        ],
                    ];
                });
        });

        app(ConnectSyncManager::class)->apply($peer);
        $peer->refresh();

        $this->assertSame(ConnectSyncManager::STATUS_SYNCED, $peer->sync_status);
        $this->assertNull($peer->sync_error);
        $this->assertNotNull($peer->sync_finished_at);

        $steps = $peer->sync_steps;
        $this->assertSame('done', $steps['syncthing']['status']);
        $this->assertSame('done', $steps['mysql']['status']);
        $this->assertSame('done', $steps['folders']['status']);

        $plan = $peer->sync_plan;
        $this->assertSame('panel_repl', $plan['replication_user']);
        $this->assertNotEmpty($plan['replication_password']);
        $this->assertLessThanOrEqual(32, strlen($plan['replication_password']));
        $this->assertSame('MASTER-DEVICE-ID-1234', $plan['master_device_id']);
        $this->assertSame('SLAVE-DEVICE-ID-5678', $plan['slave_device_id']);
        $this->assertTrue($plan['master_ready']);
        $this->assertTrue($plan['slave_ready']);
        $this->assertSame('master-api-key', $plan['_local_syncthing_api_key']);

        $this->assertCount(2, $pushedPlans);
        foreach ($pushedPlans as $pushed) {
            $this->assertArrayNotHasKey('_local_syncthing_api_key', $pushed);
            $this->assertSame('MASTER-DEVICE-ID-1234', $pushed['master_device_id']);
        }
        $this->assertTrue($pushedPlans[1]['master_ready']);

        $stignore = (string) file_get_contents($this->folder.'/.stignore');
        $this->assertStringContainsString('vendor', $stignore);
        $this->assertStringContainsString('bootstrap/cache', $stignore);
        $this->assertStringContainsString('storage/app/backups', $stignore);
        $this->assertStringContainsString('.env', $stignore);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.sync_started']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.synced']);
    }

    public function test_slave_creates_the_mysql_replica_and_joins_the_folders(): void
    {
        $peer = $this->makePeer([
            'label' => 'panel-one',
            'url' => 'https://203.0.113.10',
            'role' => ConnectPeer::ROLE_MASTER,
        ]);

        $this->mock(ConnectAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('syncthingEnsure')
                ->once()
                ->with(['peer_host' => '203.0.113.10'])
                ->andReturn([
                    'ok' => true,
                    'api_key' => 'slave-api-key',
                    'device_id' => 'SLAVE-DEVICE-ID-5678',
                ]);

            $mock->shouldReceive('mysqlReplica')
                ->once()
                ->with(Mockery::on(fn (array $params): bool => $params['master_host'] === '203.0.113.10'
                    && $params['master_port'] === '3306'
                    && $params['master_user'] === 'panel_repl'
                    && $params['master_password'] === 'replication-secret-123456'
                    && $params['server_id'] === '202'
                    && $params['databases'] === 'app_db'))
                ->andReturn(['ok' => true]);
        });

        $syncthing = Mockery::mock(SyncthingClient::class);
        $syncthing->shouldReceive('ensureDevice')
            ->once()
            ->with('MASTER-DEVICE-ID-1234', 'panel-one', 'tcp://203.0.113.10:22000');
        $syncthing->shouldReceive('ensureFolder')
            ->once()
            ->with(
                Mockery::on(fn (string $id): bool => preg_match('/^panel-[a-f0-9]{12}$/', $id) === 1),
                'app',
                $this->folder,
                'SLAVE-DEVICE-ID-5678',
                'MASTER-DEVICE-ID-1234',
            );

        $this->mock(SyncthingClientFactory::class, function (MockInterface $mock) use ($syncthing): void {
            $mock->shouldReceive('make')->once()->with('slave-api-key')->andReturn($syncthing);
        });

        $masterPlan = [
            'replication_user' => 'panel_repl',
            'replication_password' => 'replication-secret-123456',
            'master_device_id' => 'MASTER-DEVICE-ID-1234',
            'master_ready' => true,
        ];

        $pushedPlans = [];
        $this->mock(PeerClient::class, function (MockInterface $mock) use ($masterPlan, &$pushedPlans): void {
            $mock->shouldReceive('sync')
                ->twice()
                ->andReturnUsing(function (ConnectPeer $peer, array $plan) use ($masterPlan, &$pushedPlans): array {
                    $pushedPlans[] = $plan;

                    return ['ok' => true, 'plan' => $masterPlan];
                });
        });

        app(ConnectSyncManager::class)->apply($peer);
        $peer->refresh();

        $this->assertSame(ConnectSyncManager::STATUS_SYNCED, $peer->sync_status);
        $this->assertNull($peer->sync_error);
        $this->assertSame('done', $peer->sync_steps['syncthing']['status']);
        $this->assertSame('done', $peer->sync_steps['mysql']['status']);
        $this->assertSame('done', $peer->sync_steps['folders']['status']);

        $plan = $peer->sync_plan;
        $this->assertSame('SLAVE-DEVICE-ID-5678', $plan['slave_device_id']);
        $this->assertTrue($plan['slave_ready']);
        $this->assertTrue($plan['master_ready']);
        $this->assertSame('replication-secret-123456', $plan['replication_password']);

        $this->assertNotEmpty($pushedPlans);
        foreach ($pushedPlans as $pushed) {
            $this->assertArrayNotHasKey('_local_syncthing_api_key', $pushed);
        }
        $this->assertSame('SLAVE-DEVICE-ID-5678', $pushedPlans[0]['slave_device_id']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.synced']);
    }

    public function test_slave_waits_for_the_master_plan_and_completes_on_the_next_cycle(): void
    {
        $peer = $this->makePeer([
            'label' => 'panel-one',
            'url' => 'https://203.0.113.10',
            'role' => ConnectPeer::ROLE_MASTER,
            'permissions' => [
                'databases' => ['app_db'],
                'folders' => [],
                'share_env' => false,
            ],
        ]);

        $this->mock(ConnectAgent::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('syncthingEnsure');
            $mock->shouldReceive('mysqlReplica')
                ->once()
                ->andReturn(['ok' => true]);
        });

        $this->mock(SyncthingClientFactory::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('make');
        });

        $masterPlan = [
            'replication_user' => 'panel_repl',
            'replication_password' => 'replication-secret-123456',
            'master_ready' => true,
        ];

        $responses = [
            [
                'ok' => true,
                'plan' => [],
                'sync_status' => 'failed',
                'sync_error' => 'MySQL replica failed on Server 1.',
                'sync_steps' => ['mysql' => ['status' => 'failed', 'message' => 'MySQL replica failed on Server 1.']],
            ],
            ['ok' => true, 'plan' => $masterPlan, 'sync_status' => 'synced', 'sync_error' => null],
            ['ok' => true, 'plan' => $masterPlan, 'sync_status' => 'synced', 'sync_error' => null],
        ];
        $calls = 0;

        $this->mock(PeerClient::class, function (MockInterface $mock) use ($responses, &$calls): void {
            $mock->shouldReceive('sync')
                ->times(3)
                ->andReturnUsing(function () use ($responses, &$calls): array {
                    return $responses[$calls++];
                });
        });

        $manager = app(ConnectSyncManager::class);

        $manager->apply($peer);
        $peer->refresh();

        $this->assertSame(ConnectSyncManager::STATUS_WAITING, $peer->sync_status);
        $this->assertStringContainsString('Waiting for Server 1', (string) $peer->sync_error);
        $this->assertSame('skipped', $peer->sync_steps['syncthing']['status']);
        $this->assertSame('pending', $peer->sync_steps['mysql']['status']);
        $this->assertSame('skipped', $peer->sync_steps['folders']['status']);
        $this->assertSame('failed', $peer->peer_sync_status);
        $this->assertSame('MySQL replica failed on Server 1.', $peer->peer_sync_error);
        $this->assertSame('failed', $peer->peer_sync_steps['mysql']['status']);
        $this->assertNotNull($peer->peer_sync_at);

        $manager->apply($peer);
        $peer->refresh();

        $this->assertSame(ConnectSyncManager::STATUS_SYNCED, $peer->sync_status);
        $this->assertNull($peer->sync_error);
        $this->assertSame('synced', $peer->peer_sync_status);
        $this->assertNull($peer->peer_sync_error);
        $this->assertSame('done', $peer->sync_steps['mysql']['status']);
        $this->assertTrue($peer->sync_plan['slave_ready']);
    }

    public function test_a_failed_step_marks_the_sync_failed_and_retry_requeues_it(): void
    {
        $peer = $this->makePeer([
            'permissions' => [
                'databases' => ['app_db'],
                'folders' => [],
                'share_env' => false,
            ],
        ]);

        $this->mock(ConnectAgent::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('syncthingEnsure');
            $mock->shouldReceive('mysqlMaster')
                ->once()
                ->andThrow(new ConnectException('UFW must be active before MySQL can listen for replication.'));
        });

        $this->mock(PeerClient::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('sync');
        });

        $manager = app(ConnectSyncManager::class);
        $manager->apply($peer);
        $peer->refresh();

        $this->assertSame(ConnectSyncManager::STATUS_FAILED, $peer->sync_status);
        $this->assertSame('UFW must be active before MySQL can listen for replication.', $peer->sync_error);
        $this->assertSame('failed', $peer->sync_steps['mysql']['status']);
        $this->assertSame('UFW must be active before MySQL can listen for replication.', $peer->sync_steps['mysql']['message']);
        $this->assertSame('skipped', $peer->sync_steps['syncthing']['status']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'connect.sync_failed']);

        $manager->requestRetry($peer);
        $peer->refresh();

        $this->assertSame(ConnectSyncManager::STATUS_PENDING, $peer->sync_status);
        $this->assertNull($peer->sync_error);
        $this->assertSame('pending', $peer->sync_steps['mysql']['status']);
        $this->assertNull($peer->sync_steps['mysql']['message']);
        $this->assertArrayNotHasKey('master_ready', $peer->sync_plan);
        $this->assertSame(1, ActivityLog::query()->where('event', 'connect.sync_failed')->count());
    }

    public function test_connect_apply_reconciles_a_pending_approval_before_running_the_sync(): void
    {
        $peer = $this->makePeer([
            'status' => ConnectPeer::STATUS_AWAITING_PEER,
            'local_approved_at' => now(),
            'permissions' => ['databases' => [], 'folders' => [], 'share_env' => false],
            'sync_status' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://203.0.113.20/api/connect/state' => Http::response([
                'ok' => true,
                'role' => ConnectPeer::ROLE_SLAVE,
                'node' => [
                    'installation_id' => $peer->installation_id,
                    'label' => $peer->label,
                    'url' => $peer->url,
                    'inventory' => ['databases' => [], 'folders' => []],
                ],
                'approved' => true,
                'approved_at' => now()->toIso8601String(),
                'permissions' => ['databases' => [], 'folders' => [], 'share_env' => false],
                'connected' => true,
            ]),
            'https://203.0.113.20/api/connect/sync' => Http::response([
                'ok' => true,
                'plan' => ['slave_ready' => true],
                'sync_status' => 'synced',
                'sync_error' => null,
                'sync_steps' => [],
            ]),
        ]);

        $this->artisan('connect:apply')
            ->expectsOutputToContain('connect sync: synced')
            ->assertSuccessful();

        $peer->refresh();

        $this->assertSame(ConnectPeer::STATUS_CONNECTED, $peer->status);
        $this->assertSame(ConnectSyncManager::STATUS_SYNCED, $peer->sync_status);
        $this->assertTrue($peer->sync_plan['master_ready']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://203.0.113.20/api/connect/state');
    }

    public function test_connect_apply_refreshes_a_synced_peer_without_rerunning_the_sync(): void
    {
        $permissions = ['databases' => ['app_db'], 'folders' => [$this->folder], 'share_env' => false];

        $peer = $this->makePeer([
            'status' => ConnectPeer::STATUS_CONNECTED,
            'sync_status' => ConnectSyncManager::STATUS_SYNCED,
            'last_seen_at' => now()->subHours(6),
            'permissions' => $permissions,
            'peer_permissions' => $permissions,
            'local_approved_at' => now()->subDay(),
            'peer_approved_at' => now()->subDay(),
            'connected_at' => now()->subDay(),
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://203.0.113.20/api/connect/state' => Http::response([
                'ok' => true,
                'role' => ConnectPeer::ROLE_SLAVE,
                'node' => [
                    'installation_id' => $peer->installation_id,
                    'label' => $peer->label,
                    'url' => $peer->url,
                    'inventory' => ['databases' => ['app_db'], 'folders' => [$this->folder]],
                ],
                'approved' => true,
                'approved_at' => now()->subDay()->toIso8601String(),
                'permissions' => $permissions,
                'connected' => true,
            ]),
        ]);

        $this->artisan('connect:apply')->assertSuccessful();

        $peer->refresh();

        $this->assertTrue($peer->last_seen_at->greaterThan(now()->subMinute()));
        $this->assertSame(ConnectPeer::STATUS_CONNECTED, $peer->status);
        $this->assertSame(ConnectSyncManager::STATUS_SYNCED, $peer->sync_status);
        $this->assertNull($peer->last_error);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://203.0.113.20/api/connect/state');
        Http::assertNotSent(fn ($request): bool => $request->url() === 'https://203.0.113.20/api/connect/sync');
    }

    public function test_stignore_keeps_server_local_phpmyadmin_config_out_of_sync(): void
    {
        $manager = app(ConnectSyncManager::class);
        $write = new \ReflectionMethod($manager, 'writeStignore');

        $phpMyAdmin = $this->base.'/phpmyadmin';
        mkdir($phpMyAdmin, 0755, true);
        $write->invoke($manager, $phpMyAdmin, false);

        $contents = (string) file_get_contents($phpMyAdmin.'/.stignore');
        $this->assertStringContainsString("config.inc.php\n", $contents);
        $this->assertStringContainsString('bootstrap/cache', $contents);

        $other = $this->base.'/app-with-config';
        mkdir($other, 0755, true);
        $write->invoke($manager, $other, false);

        $this->assertStringNotContainsString('config.inc.php', (string) file_get_contents($other.'/.stignore'));
    }
}
