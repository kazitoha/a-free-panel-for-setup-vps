<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageBackups;
use App\Models\GoogleDriveBackup;
use App\Models\Incident;
use App\Models\User;
use App\Services\Backups\BackupVerifier;
use App\Services\Backups\GoogleDrive;
use App\Services\Databases\DatabaseInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class BackupVerificationTest extends TestCase
{
    use RefreshDatabase;

    private string $sqlitePath;

    private string $gzipPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sqlitePath = tempnam(sys_get_temp_dir(), 'verify-sqlite-');
        $pdo = new \PDO('sqlite:'.$this->sqlitePath);
        $pdo->exec('CREATE TABLE users (id integer primary key, email text)');
        $pdo->exec('CREATE TABLE sites (id integer primary key, name text)');
        $pdo->exec("INSERT INTO users (email) VALUES ('a@example.test')");
        $pdo = null;

        $this->gzipPath = tempnam(sys_get_temp_dir(), 'verify-gzip-');
        $sql = "CREATE TABLE users (id int);\nCREATE TABLE sites (id int);\n";
        file_put_contents($this->gzipPath, gzencode($sql));
    }

    protected function tearDown(): void
    {
        @unlink($this->sqlitePath);
        @unlink($this->gzipPath);

        parent::tearDown();
    }

    private function fakeDownload(string $source): void
    {
        $this->mock(GoogleDrive::class, function (MockInterface $mock) use ($source): void {
            $mock->shouldReceive('downloadFile')
                ->once()
                ->andReturnUsing(function (string $fileId, string $target) use ($source): void {
                    copy($source, $target);
                });
        });
    }

    private function backup(string $database, string $fileName, ?string $fileId = 'drive-file-id'): GoogleDriveBackup
    {
        return GoogleDriveBackup::query()->create([
            'requested_by' => 'Scheduler',
            'database_name' => $database,
            'status' => 'success',
            'file_name' => $fileName,
            'drive_file_id' => $fileId,
            'completed_at' => now(),
        ]);
    }

    public function test_a_sqlite_backup_is_opened_and_counted(): void
    {
        $this->fakeDownload($this->sqlitePath);

        $backup = $this->backup('shop', 'shop-backup.sqlite');

        $this->artisan('backups:verify', ['--id' => $backup->getKey()])->assertSuccessful();

        $backup->refresh();

        $this->assertSame('verified', $backup->verify_status);
        $this->assertSame(2, $backup->verify_tables);
        $this->assertNotNull($backup->verified_at);
        $this->assertStringContainsString('integrity ok', (string) $backup->verify_message);
        $this->assertSame(0, Incident::query()->count());
    }

    public function test_a_corrupt_backup_fails_verification_and_raises_an_incident(): void
    {
        $corrupt = tempnam(sys_get_temp_dir(), 'verify-corrupt-');
        file_put_contents($corrupt, 'this is not a sqlite database');

        $this->fakeDownload($corrupt);

        $backup = $this->backup('shop', 'shop-backup.sqlite');

        $this->artisan('backups:verify', ['--id' => $backup->getKey()])->assertFailed();

        $backup->refresh();

        $this->assertSame('failed', $backup->verify_status);
        $this->assertStringContainsString('Verification failed', (string) $backup->verify_message);

        $incident = Incident::query()->where('key', 'backup:verify:shop')->sole();
        $this->assertSame('critical', $incident->severity);
        $this->assertTrue($incident->isOpen());

        @unlink($corrupt);
    }

    public function test_a_mysql_gzip_dump_is_checked_against_the_source_table_count(): void
    {
        $this->fakeDownload($this->gzipPath);

        $this->mock(DatabaseInspector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('tables')->with('shop')->andReturn([
                ['name' => 'users'],
                ['name' => 'sites'],
            ]);
        });

        $backup = $this->backup('shop', 'shop-backup.sql.gz');

        $this->artisan('backups:verify', ['--id' => $backup->getKey()])->assertSuccessful();

        $backup->refresh();

        $this->assertSame('verified', $backup->verify_status);
        $this->assertSame(2, $backup->verify_tables);
        $this->assertStringContainsString('defines 2 tables', (string) $backup->verify_message);
    }

    public function test_table_count_mismatch_fails_the_verification(): void
    {
        $this->fakeDownload($this->gzipPath);

        $this->mock(DatabaseInspector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('tables')->with('shop')->andReturn([
                ['name' => 'users'],
                ['name' => 'sites'],
                ['name' => 'orders'],
            ]);
        });

        $backup = $this->backup('shop', 'shop-backup.sql.gz');

        $this->artisan('backups:verify', ['--id' => $backup->getKey()])->assertFailed();

        $this->assertSame('failed', $backup->refresh()->verify_status);
    }

    public function test_the_default_run_verifies_the_latest_backup_per_database(): void
    {
        $this->fakeDownload($this->sqlitePath);

        $this->backup('alpha', 'old.sqlite', 'old-file');
        $latest = $this->backup('alpha', 'new.sqlite', 'new-file');

        $this->artisan('backups:verify')->assertSuccessful();

        $this->assertSame('verified', $latest->refresh()->verify_status);
        $this->assertNull(GoogleDriveBackup::query()->where('drive_file_id', 'old-file')->sole()->verify_status);
    }

    public function test_the_backups_page_offers_a_verify_action_for_uploaded_backups(): void
    {
        $user = User::factory()->create();
        $backup = $this->backup('shop', 'shop-backup.sqlite');

        $this->mock(BackupVerifier::class, function (MockInterface $mock): void {
            $mock->shouldReceive('verify')
                ->once()
                ->andReturn(['ok' => true, 'tables' => 2, 'message' => 'Opened the SQLite backup with 2 tables.']);
        });

        $this->actingAs($user);

        Livewire::test(ManageBackups::class)
            ->call('setTab', 'google')
            ->assertSee('Verify restore')
            ->call('verifyBackup', $backup->getKey())
            ->assertHasNoErrors();

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'backup.verify',
            'subject_id' => $backup->getKey(),
        ]);
    }
}
