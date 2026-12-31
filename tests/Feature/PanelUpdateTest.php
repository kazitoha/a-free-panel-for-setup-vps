<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageUpdates;
use App\Models\PanelUpdateRun;
use App\Models\User;
use App\Services\Backups\BackupRestoreManager;
use App\Services\Backups\DatabaseDumper;
use App\Services\Operations\PackageUpdates;
use App\Services\Operations\PanelUpdateAgent;
use App\Services\Operations\PanelUpdater;
use App\Services\Operations\ProcessRunner;
use App\Services\Operations\ServiceAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class PanelUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        foreach (glob(storage_path('app/panel-updates/backups/pre-update-*')) ?: [] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * @return MockInterface
     */
    private function mockAgent(bool $available = true, ?array $pull = null, ?RuntimeException $pullError = null)
    {
        return $this->mock(PanelUpdateAgent::class, function (MockInterface $mock) use ($available, $pull, $pullError): void {
            $mock->shouldReceive('available')->andReturn($available);

            if ($pullError !== null) {
                $mock->shouldReceive('pull')->once()->andThrow($pullError);
            } elseif ($pull !== null) {
                $mock->shouldReceive('pull')->once()->with($pull['branch'] ?? 'main')->andReturn($pull['response']);
            }
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function fakeDumpFile(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'panel-update-dump-');
        file_put_contents($path, 'dump');

        return [$path, 'database-backup-test.sqlite'];
    }

    public function test_check_for_update_reads_github_and_caches_the_remote_commit(): void
    {
        config(['panel.update_repo' => 'owner/repo', 'panel.update_branch' => 'main']);

        $updater = app(PanelUpdater::class);
        $local = $updater->currentCommit();
        $this->assertNotNull($local);

        $remoteSha = $local === str_repeat('1', 40) ? str_repeat('2', 40) : str_repeat('1', 40);

        Http::fake([
            'https://api.github.com/repos/owner/repo/commits/main' => Http::response([
                'sha' => $remoteSha,
                'html_url' => 'https://github.com/owner/repo/commit/'.$remoteSha,
                'commit' => [
                    'message' => "Fix the updater\n\nMore details",
                    'author' => ['date' => '2026-12-28T00:00:00Z'],
                ],
            ]),
        ]);

        $result = $updater->checkForUpdate();

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['available']);
        $this->assertSame(substr($remoteSha, 0, 12), $result['remote']['short']);
        $this->assertSame('Fix the updater', $updater->cachedRemote()['message']);
        $this->assertTrue($updater->updateAvailable());
        $this->assertNull($updater->checkError());

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/owner/repo/commits/main'
            && $request->hasHeader('User-Agent', 'VPS-Panel'));
    }

    public function test_check_for_update_reports_github_errors_and_keeps_them_cached(): void
    {
        config(['panel.update_repo' => 'owner/repo', 'panel.update_branch' => 'main']);

        Http::fake([
            'https://api.github.com/repos/owner/repo/commits/main' => Http::response(['message' => 'rate limited'], 403),
        ]);

        $updater = app(PanelUpdater::class);
        $result = $updater->checkForUpdate();

        $this->assertFalse($result['ok']);
        $this->assertNull($updater->cachedRemote());
        $this->assertStringContainsString('GitHub returned HTTP 403', (string) $updater->checkError());
        $this->assertFalse($updater->updateAvailable());
    }

    public function test_requesting_an_update_creates_a_run_and_blocks_duplicates(): void
    {
        $this->mockAgent(available: true);

        $updater = app(PanelUpdater::class);
        $run = $updater->request('admin@example.com');

        $this->assertSame(PanelUpdateRun::STATUS_REQUESTED, $run->status);
        $this->assertSame('admin@example.com', $run->requested_by);
        $this->assertDatabaseHas('activity_logs', ['event' => 'panel.update.request']);

        try {
            $updater->request('admin@example.com');
            $this->fail('Expected a duplicate update request to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already queued or running', $exception->getMessage());
        }

        $this->assertSame(1, PanelUpdateRun::query()->count());
    }

    public function test_requesting_an_update_requires_the_helper(): void
    {
        $this->mockAgent(available: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('panel-update helper is not installed');

        app(PanelUpdater::class)->request('admin@example.com');
    }

    public function test_a_successful_update_pulls_installs_builds_migrates_and_reloads(): void
    {
        $before = str_repeat('a', 40);
        $after = str_repeat('b', 40);

        $this->mockAgent(available: true, pull: [
            'branch' => 'main',
            'response' => [
                'ok' => true,
                'changed' => true,
                'before' => $before,
                'after' => $after,
                'subject' => 'Test update',
            ],
        ]);

        [$dumpPath, $dumpFilename] = $this->fakeDumpFile();

        $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($dumpPath, $dumpFilename): void {
            $mock->shouldReceive('create')->once()->andReturn([
                'path' => $dumpPath,
                'filename' => $dumpFilename,
                'mime_type' => 'application/x-sqlite3',
                'size_bytes' => 4,
                'database' => 'database',
            ]);
        });

        $this->mock(BackupRestoreManager::class);

        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reload')->andReturn(['ok' => true]);
        });

        $commands = [];
        $this->mock(ProcessRunner::class, function (MockInterface $mock) use (&$commands): void {
            $mock->shouldReceive('run')->andReturnUsing(function (array $command) use (&$commands): array {
                $commands[] = $command;

                return ['ok' => true, 'exit_code' => 0, 'output' => 'done'];
            });
        });

        config([
            'panel.update_composer_binary' => PHP_BINARY,
            'panel.update_npm_binary' => PHP_BINARY,
        ]);

        $run = PanelUpdateRun::query()->create([
            'requested_by' => 'admin@example.com',
            'status' => PanelUpdateRun::STATUS_REQUESTED,
        ]);

        app(PanelUpdater::class)->run($run);
        $run->refresh();

        $this->assertSame(PanelUpdateRun::STATUS_SUCCESS, $run->status);
        $this->assertSame($before, $run->from_commit);
        $this->assertSame($after, $run->to_commit);
        $this->assertSame('Updated to '.substr($after, 0, 12), $run->message);
        $this->assertNotNull($run->finished_at);
        $this->assertStringContainsString('[pull] Updated files', (string) $run->output);
        $this->assertStringContainsString('[migrate]', (string) $run->output);
        $this->assertStringContainsString('[reload] Reloaded', (string) $run->output);
        $this->assertDatabaseHas('activity_logs', ['event' => 'panel.update']);

        $flat = array_map(fn (array $command): string => implode(' ', $command), $commands);

        $this->assertTrue(collect($flat)->contains(fn (string $cmd): bool => str_contains($cmd, 'install --no-dev') && str_contains($cmd, '--optimize-autoloader')));
        $this->assertTrue(collect($flat)->contains(fn (string $cmd): bool => str_contains($cmd, ' ci ')));
        $this->assertTrue(collect($flat)->contains(fn (string $cmd): bool => str_contains($cmd, 'run build')));
        $this->assertTrue(collect($flat)->contains(fn (string $cmd): bool => str_contains($cmd, 'artisan migrate --force')));
        $this->assertTrue(collect($flat)->contains(fn (string $cmd): bool => str_contains($cmd, 'artisan filament:assets')));
        $this->assertTrue(collect($flat)->contains(fn (string $cmd): bool => str_contains($cmd, 'artisan optimize:clear')));
        $this->assertTrue(collect($flat)->contains(fn (string $cmd): bool => str_ends_with($cmd, 'artisan optimize')));

        $backups = glob(storage_path('app/panel-updates/backups/pre-update-*')) ?: [];
        $this->assertNotEmpty($backups);
        $this->assertFileExists($backups[0]);
    }

    public function test_already_up_to_date_still_rebuilds_and_reports_success(): void
    {
        $sha = str_repeat('c', 40);

        $this->mockAgent(available: true, pull: [
            'response' => [
                'ok' => true,
                'changed' => false,
                'before' => $sha,
                'after' => $sha,
                'subject' => '',
            ],
        ]);

        [$dumpPath, $dumpFilename] = $this->fakeDumpFile();

        $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($dumpPath, $dumpFilename): void {
            $mock->shouldReceive('create')->once()->andReturn([
                'path' => $dumpPath,
                'filename' => $dumpFilename,
                'mime_type' => 'application/x-sqlite3',
                'size_bytes' => 4,
                'database' => 'database',
            ]);
        });
        $this->mock(BackupRestoreManager::class);
        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reload')->andReturn(['ok' => true]);
        });
        $this->mock(ProcessRunner::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->andReturn(['ok' => true, 'exit_code' => 0, 'output' => 'done']);
        });

        config([
            'panel.update_composer_binary' => PHP_BINARY,
            'panel.update_npm_binary' => PHP_BINARY,
        ]);

        $run = PanelUpdateRun::query()->create([
            'requested_by' => 'admin@example.com',
            'status' => PanelUpdateRun::STATUS_REQUESTED,
        ]);

        app(PanelUpdater::class)->run($run);
        $run->refresh();

        $this->assertSame(PanelUpdateRun::STATUS_SUCCESS, $run->status);
        $this->assertSame('Already up to date at '.substr($sha, 0, 12), $run->message);
        $this->assertSame($sha, $run->to_commit);
    }

    public function test_a_failed_migration_rolls_back_files_and_restores_the_database_backup(): void
    {
        $before = str_repeat('d', 40);
        $after = str_repeat('e', 40);

        $this->mock(PanelUpdateAgent::class, function (MockInterface $mock) use ($before, $after): void {
            $mock->shouldReceive('available')->andReturnTrue();
            $mock->shouldReceive('pull')->once()->andReturn([
                'ok' => true,
                'changed' => true,
                'before' => $before,
                'after' => $after,
                'subject' => 'Broken migration',
            ]);
            $mock->shouldReceive('rollback')->once()->with($before)->andReturn(['ok' => true, 'after' => $before]);
        });

        [$dumpPath, $dumpFilename] = $this->fakeDumpFile();

        $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($dumpPath, $dumpFilename): void {
            $mock->shouldReceive('create')->once()->andReturn([
                'path' => $dumpPath,
                'filename' => $dumpFilename,
                'mime_type' => 'application/x-sqlite3',
                'size_bytes' => 4,
                'database' => 'database',
            ]);
        });

        $this->mock(BackupRestoreManager::class, function (MockInterface $mock): void {
            $mock->shouldReceive('restorePanelDatabase')
                ->once()
                ->with(Mockery::on(fn (string $path): bool => str_contains($path, 'pre-update-')))
                ->andReturnNull();
        });

        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reload')->andReturn(['ok' => true]);
        });

        $this->mock(ProcessRunner::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->andReturnUsing(function (array $command): array {
                if (in_array('migrate', $command, true)) {
                    return ['ok' => false, 'exit_code' => 1, 'output' => 'SQLSTATE[HY000]: migration failed'];
                }

                return ['ok' => true, 'exit_code' => 0, 'output' => 'done'];
            });
        });

        config([
            'panel.update_composer_binary' => PHP_BINARY,
            'panel.update_npm_binary' => PHP_BINARY,
        ]);

        $run = PanelUpdateRun::query()->create([
            'requested_by' => 'admin@example.com',
            'status' => PanelUpdateRun::STATUS_REQUESTED,
        ]);

        app(PanelUpdater::class)->run($run);
        $run->refresh();

        $this->assertSame(PanelUpdateRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('migrate failed', (string) $run->message);
        $this->assertStringContainsString('SQLSTATE[HY000]', (string) $run->message);
        $this->assertStringContainsString('Rolled back files to '.substr($before, 0, 12), (string) $run->output);
        $this->assertStringContainsString('restored the panel database from the pre-update backup', (string) $run->output);
        $this->assertStringContainsString('Rollback: restored Composer dependencies.', (string) $run->output);
        $this->assertDatabaseHas('activity_logs', ['event' => 'panel.update.failed']);
    }

    public function test_a_failed_pull_marks_the_update_failed_without_touching_the_database(): void
    {
        $this->mockAgent(available: true, pullError: new RuntimeException('git fetch failed: network is down'));

        [$dumpPath, $dumpFilename] = $this->fakeDumpFile();

        $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($dumpPath, $dumpFilename): void {
            $mock->shouldReceive('create')->once()->andReturn([
                'path' => $dumpPath,
                'filename' => $dumpFilename,
                'mime_type' => 'application/x-sqlite3',
                'size_bytes' => 4,
                'database' => 'database',
            ]);
        });

        $this->mock(BackupRestoreManager::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('restorePanelDatabase');
        });

        $this->mock(ProcessRunner::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('reload');
        });

        $run = PanelUpdateRun::query()->create([
            'requested_by' => 'admin@example.com',
            'status' => PanelUpdateRun::STATUS_REQUESTED,
        ]);

        app(PanelUpdater::class)->run($run);
        $run->refresh();

        $this->assertSame(PanelUpdateRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('git fetch failed: network is down', (string) $run->message);
        $this->assertStringContainsString('[error] git fetch failed: network is down', (string) $run->output);
        $this->assertNull($run->to_commit);
        $this->assertDatabaseHas('activity_logs', ['event' => 'panel.update.failed']);
    }

    public function test_updates_page_shows_panel_update_controls_and_checks_github(): void
    {
        $this->actingAs(User::factory()->create());

        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function upgradable(): array
            {
                return [];
            }

            public function phpMyAdminUpdate(): array
            {
                return [];
            }
        });

        Http::fake([
            'https://api.github.com/repos/kazitoha/a-free-panel-for-setup-vps/commits/main' => Http::response([
                'sha' => str_repeat('f', 40),
                'html_url' => 'https://github.com/kazitoha/a-free-panel-for-setup-vps/commit/'.str_repeat('f', 40),
                'commit' => [
                    'message' => 'New panel release',
                    'author' => ['date' => '2026-12-28T00:00:00Z'],
                ],
            ]),
        ]);

        Livewire::test(ManageUpdates::class)
            ->assertOk()
            ->assertSee('Panel update')
            ->assertSee('Update panel now')
            ->assertSee('Check for updates')
            ->call('checkPanelUpdate')
            ->assertNotified('Panel update available')
            ->assertSee('New panel release');
    }

    public function test_updates_page_queues_a_panel_update_and_reports_helper_problem(): void
    {
        $this->actingAs(User::factory()->create());

        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function upgradable(): array
            {
                return [];
            }

            public function phpMyAdminUpdate(): array
            {
                return [];
            }
        });

        $this->mockAgent(available: true);

        Livewire::test(ManageUpdates::class)
            ->call('requestPanelUpdate')
            ->assertNotified('Panel update queued');

        $this->assertSame(1, PanelUpdateRun::query()->where('status', 'requested')->count());
    }

    public function test_updates_page_disables_update_when_helper_is_missing(): void
    {
        $this->actingAs(User::factory()->create());

        $this->instance(PackageUpdates::class, new class extends PackageUpdates
        {
            public function upgradable(): array
            {
                return [];
            }

            public function phpMyAdminUpdate(): array
            {
                return [];
            }
        });

        $this->mockAgent(available: false);

        Livewire::test(ManageUpdates::class)
            ->assertSee('panel-update helper is not installed')
            ->call('requestPanelUpdate')
            ->assertNotified('Could not queue the panel update');
    }
}
