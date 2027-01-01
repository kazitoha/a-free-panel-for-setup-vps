<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageBackups;
use App\Models\LocalBackup;
use App\Models\User;
use App\Services\Backups\DatabaseBackupTargets;
use App\Services\Backups\DatabaseDumper;
use App\Services\Backups\LocalBackupManager;
use App\Services\Security\PanelSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class LocalBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-local-backup-'.bin2hex(random_bytes(5));
        mkdir($this->base.'/backups', 0755, true);
        mkdir($this->base.'/site', 0755, true);
        file_put_contents($this->base.'/site/index.php', '<?php echo "hi";');

        config([
            'panel.backup_path' => $this->base.'/backups',
            'panel.domain_roots' => [$this->base],
            'panel.backup_retention_days' => 14,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_it_queues_and_processes_a_database_backup(): void
    {
        $source = $this->base.'/dump.sql.gz';
        file_put_contents($source, 'dumped');

        $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($source): void {
            $mock->shouldReceive('create')->once()->with('site_db')->andReturn([
                'path' => $source,
                'filename' => 'site_db.sql.gz',
                'mime_type' => 'application/gzip',
                'size_bytes' => 6,
                'database' => 'site_db',
            ]);
        });

        $user = User::factory()->create(['email' => 'admin@example.test']);
        $this->actingAs($user);

        $manager = app(LocalBackupManager::class);
        $backup = $manager->requestDatabase('site_db', 'admin@example.test');

        $this->assertSame('requested', $backup->fresh()->status);

        $this->assertSame(1, $manager->runPending());

        $backup->refresh();
        $this->assertSame('success', $backup->status);
        $this->assertNotNull($backup->file_path);
        $this->assertFileExists($backup->file_path);
        $this->assertSame(6, $backup->size_bytes);

        $this->get(route('admin.local-backups.download', $backup))
            ->assertOk()
            ->assertDownload($backup->file_name);
    }

    public function test_it_processes_a_file_backup_and_deletes_it(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $manager = app(LocalBackupManager::class);
        $backup = $manager->requestFiles($this->base.'/site', $user->email);

        $this->assertSame(1, $manager->runPending());

        $backup->refresh();
        $this->assertSame('success', $backup->status);
        $this->assertFileExists($backup->file_path);
        $path = $backup->file_path;

        $manager->delete($backup);

        $this->assertFileDoesNotExist($path);
        $this->assertDatabaseMissing('local_backups', ['id' => $backup->id]);
    }

    public function test_it_rejects_directories_outside_allowed_roots(): void
    {
        $this->expectException(\RuntimeException::class);
        app(LocalBackupManager::class)->requestFiles('/etc', 'admin');
    }

    public function test_backups_page_shows_local_backup_section(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/backups')
            ->assertOk()
            ->assertSee('Local backups (server disk)')
            ->assertSee('Back up database')
            ->assertSee('Back up files');
    }

    public function test_download_requires_authentication_and_admin_role(): void
    {
        $backup = LocalBackup::query()->create([
            'requested_by' => 'Admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'site_db.sql.gz',
            'file_path' => $this->base.'/backups/site_db.sql.gz',
        ]);
        file_put_contents($backup->file_path, 'data');

        $this->get(route('admin.local-backups.download', $backup))->assertRedirect('/admin/login');

        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);
        $this->actingAs($operator)->get(route('admin.local-backups.download', $backup))->assertForbidden();
    }

    public function test_download_respects_the_panel_ip_allowlist(): void
    {
        $backup = LocalBackup::query()->create([
            'requested_by' => 'Admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'site_db.sql.gz',
            'file_path' => $this->base.'/backups/site_db.sql.gz',
        ]);
        file_put_contents($backup->file_path, 'data');

        app(PanelSecurity::class)->saveAllowedIps('203.0.113.5');

        $this->actingAs(User::factory()->create())
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->get(route('admin.local-backups.download', $backup))
            ->assertForbidden();
    }

    public function test_scheduled_local_backup_queues_only_uncovered_databases(): void
    {
        $this->mock(DatabaseBackupTargets::class, function (MockInterface $mock): void {
            $mock->shouldReceive('names')->andReturn(['site_db']);
        });

        $manager = app(LocalBackupManager::class);

        $this->assertSame(1, $manager->requestScheduled());

        $backup = LocalBackup::query()->sole();
        $this->assertSame('requested', $backup->status);
        $this->assertSame('Scheduled', $backup->requested_by);

        $this->assertSame(0, $manager->requestScheduled());

        $backup->update(['status' => 'success', 'completed_at' => now()->subHour()]);
        $this->assertSame(0, $manager->requestScheduled());

        $backup->update(['completed_at' => now()->subHours(21)]);
        $this->assertSame(1, $manager->requestScheduled());
        $this->assertSame(2, LocalBackup::query()->count());
    }

    public function test_scheduled_command_queues_and_runs_local_database_backups(): void
    {
        $source = $this->base.'/dump.sql.gz';
        file_put_contents($source, 'dumped');

        $this->mock(DatabaseBackupTargets::class, function (MockInterface $mock): void {
            $mock->shouldReceive('names')->andReturn(['site_db']);
        });

        $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($source): void {
            $mock->shouldReceive('create')->once()->with('site_db')->andReturn([
                'path' => $source,
                'filename' => 'site_db.sql.gz',
                'mime_type' => 'application/gzip',
                'size_bytes' => 6,
                'database' => 'site_db',
            ]);
        });

        $this->artisan('backups:run-local --scheduled')
            ->expectsOutput('Queued 1 scheduled local backup(s).')
            ->expectsOutput('Processed 1 local backup(s).')
            ->assertSuccessful();

        $backup = LocalBackup::query()->sole();
        $this->assertSame('success', $backup->status);
        $this->assertSame('Scheduled', $backup->requested_by);
        $this->assertFileExists((string) $backup->file_path);
    }

    public function test_manage_backups_queues_local_database_backup(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'admin@example.test']));
        config(['database.connections.mysql_admin.username' => null]);

        $this->mock(LocalBackupManager::class, function (MockInterface $mock): void {
            $mock->shouldReceive('requestDatabase')->once()->with('app_db', 'admin@example.test')->andReturn(new LocalBackup);
        });

        Livewire::test(ManageBackups::class)
            ->set('localDatabase', 'app_db')
            ->call('requestLocalDatabaseBackup')
            ->assertHasNoErrors();
    }
}
