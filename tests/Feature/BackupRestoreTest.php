<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageBackups;
use App\Filament\Pages\ManageDatabases;
use App\Models\BackupRestore;
use App\Models\Incident;
use App\Models\LocalBackup;
use App\Models\User;
use App\Services\Backups\BackupRestoreManager;
use App\Services\Backups\LocalBackupManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-restore-'.bin2hex(random_bytes(5));
        mkdir($this->base.'/backups', 0755, true);
        mkdir($this->base.'/site', 0755, true);
        file_put_contents($this->base.'/site/index.php', 'original content');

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

    private function createFileBackup(): LocalBackup
    {
        $manager = app(LocalBackupManager::class);
        $backup = $manager->requestFiles($this->base.'/site', 'admin@example.test');
        $manager->runPending();

        return $backup->fresh();
    }

    public function test_file_backup_is_restored_and_a_safety_backup_is_created(): void
    {
        $backup = $this->createFileBackup();
        $this->assertSame('success', $backup->status);

        file_put_contents($this->base.'/site/index.php', 'changed after backup');

        $restore = app(BackupRestoreManager::class)->request($backup, 'admin@example.test');
        $this->assertSame(BackupRestore::STATUS_REQUESTED, $restore->status);

        $this->artisan('backups:restore')->assertSuccessful();

        $restore->refresh();
        $this->assertSame(BackupRestore::STATUS_SUCCESS, $restore->status);
        $this->assertNotNull($restore->completed_at);
        $this->assertSame('original content', file_get_contents($this->base.'/site/index.php'));
        $this->assertStringContainsString('Safety backup:', (string) $restore->output);

        $safety = glob($this->base.'/backups/pre-restore-site-*.tar.gz') ?: [];
        $this->assertNotEmpty($safety, 'Expected a pre-restore safety archive.');
        $this->assertFileExists($safety[0]);
        $this->assertDatabaseHas('activity_logs', ['event' => 'backup.restore.request']);
        $this->assertDatabaseHas('activity_logs', ['event' => 'backup.restore']);
    }

    public function test_only_successful_finished_backups_can_be_restored_and_not_while_pending(): void
    {
        $backup = LocalBackup::query()->create([
            'type' => 'files',
            'target' => $this->base.'/site',
            'status' => 'running',
            'requested_by' => 'admin@example.test',
        ]);

        try {
            app(BackupRestoreManager::class)->request($backup, 'admin@example.test');
            $this->fail('Expected running backing to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('finished', $exception->getMessage());
        }

        $done = $this->createFileBackup();
        app(BackupRestoreManager::class)->request($done, 'admin@example.test');

        $this->expectException(RuntimeException::class);
        app(BackupRestoreManager::class)->request($done, 'admin@example.test');
    }

    public function test_failed_restore_is_recorded_and_raises_an_incident(): void
    {
        $file = $this->base.'/backups/broken.tar.gz';
        file_put_contents($file, 'not a tar archive');

        $backup = LocalBackup::query()->create([
            'type' => 'files',
            'target' => $this->base.'/site',
            'status' => 'success',
            'file_name' => 'broken.tar.gz',
            'file_path' => $file,
            'requested_by' => 'admin@example.test',
        ]);

        $restore = app(BackupRestoreManager::class)->request($backup, 'admin@example.test');
        $this->artisan('backups:restore')->assertSuccessful();

        $restore->refresh();
        $this->assertSame(BackupRestore::STATUS_FAILED, $restore->status);
        $this->assertNotEmpty($restore->message);

        $incident = Incident::query()->where('key', 'backup:restore:'.$this->base.'/site')->sole();
        $this->assertTrue($incident->isOpen());
        $this->assertSame('critical', $incident->severity);
    }

    public function test_databases_page_queues_a_backup_export(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageDatabases::class)
            ->call('backupDatabase', 'site_db')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('local_backups', [
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'requested',
        ]);
    }

    public function test_backups_page_queues_a_restore(): void
    {
        $backup = $this->createFileBackup();
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageBackups::class)
            ->call('restoreLocalBackup', $backup->getKey())
            ->assertHasNoErrors();

        $this->assertDatabaseHas('backup_restores', [
            'local_backup_id' => $backup->getKey(),
            'status' => BackupRestore::STATUS_REQUESTED,
        ]);
    }
}
