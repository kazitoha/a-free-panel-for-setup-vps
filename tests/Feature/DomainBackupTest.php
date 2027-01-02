<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\DomainBackup;
use App\Services\Domains\DomainBackupManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class DomainBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-site-backup-'.bin2hex(random_bytes(5));
        mkdir($this->base.'/www/example.com/public', 0755, true);
        mkdir($this->base.'/backups', 0700, true);
        file_put_contents($this->base.'/www/example.com/public/index.php', 'original');

        config([
            'panel.domain_roots' => [$this->base.'/www'],
            'panel.domain_backup_path' => $this->base.'/backups',
            'panel.caddy_config_path' => $this->base.'/caddy',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_site_backup_archives_files_and_caddy_block(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'type' => Domain::TYPE_PHP,
            'document_root' => $this->base.'/www/example.com/public',
            'database_name' => null,
        ]);

        $manager = app(DomainBackupManager::class);
        $backup = $manager->request($domain, 'admin@example.com');

        $this->assertSame('requested', $backup->status);
        $this->assertFalse($backup->includes_database);

        $this->assertSame(1, $manager->runPending());
        $backup->refresh();

        $this->assertSame('success', $backup->status);
        $this->assertSame('success', $backup->status);
        $this->assertFileExists((string) $backup->file_path);
        $this->assertGreaterThan(0, $backup->size_bytes);
        $this->assertNotNull($manager->pathFor($backup));
    }

    public function test_site_backup_restores_overwritten_files(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'type' => Domain::TYPE_PHP,
            'document_root' => $this->base.'/www/example.com/public',
            'database_name' => null,
        ]);

        $manager = app(DomainBackupManager::class);
        $backup = $manager->request($domain, 'admin@example.com');
        $manager->runPending();
        $backup->refresh();

        file_put_contents($this->base.'/www/example.com/public/index.php', 'changed');
        file_put_contents($this->base.'/www/example.com/public/extra.php', 'new file');

        $manager->requestRestore($backup, 'admin@example.com');
        $backup->refresh();
        $this->assertSame('requested', $backup->restore_status);

        $manager->process($backup);
        $backup->refresh();

        $this->assertSame('success', $backup->restore_status, (string) $backup->restore_message);
        $this->assertSame('original', file_get_contents($this->base.'/www/example.com/public/index.php'));
    }

    public function test_site_backup_requires_existing_files_and_can_be_deleted(): void
    {
        $domain = Domain::factory()->create([
            'domain' => 'missing.example.com',
            'type' => Domain::TYPE_STATIC,
            'document_root' => $this->base.'/www/missing.example.com',
            'database_name' => null,
        ]);

        $manager = app(DomainBackupManager::class);

        try {
            $manager->request($domain, 'admin@example.com');
            $this->fail('Expected missing document root to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('do not exist', $exception->getMessage());
        }

        mkdir($this->base.'/www/missing.example.com', 0755, true);
        $backup = $manager->request($domain, 'admin@example.com');
        $manager->runPending();
        $backup->refresh();
        $path = (string) $backup->file_path;
        $this->assertFileExists($path);

        $manager->delete($backup);

        $this->assertFileDoesNotExist($path);
        $this->assertSame(0, DomainBackup::query()->count());
    }
}
