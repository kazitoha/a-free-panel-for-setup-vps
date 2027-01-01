<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\LocalBackup;
use App\Models\User;
use App\Services\Backups\BackupEncryptor;
use App\Services\Backups\DatabaseDumper;
use App\Services\Backups\LocalBackupManager;
use App\Services\Backups\OffsiteBackupManager;
use App\Services\Backups\S3ObjectStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class OffsiteBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-offsite-'.bin2hex(random_bytes(5));
        mkdir($this->base, 0755, true);

        config([
            'panel.backup_path' => $this->base,
            'panel.backup_encryption_key' => base64_encode(str_repeat('k', 32)),
            'panel.offsite_backup' => [
                'enabled' => true,
                'endpoint' => 'https://s3.us-east-1.amazonaws.com',
                'region' => 'us-east-1',
                'bucket' => 'test-backups',
                'access_key' => 'AKIATESTKEY',
                'secret_key' => 'test-secret-key',
                'prefix' => 'vps-panel-backups',
                'path_style' => true,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_encryption_round_trip_and_tamper_detection(): void
    {
        $source = $this->base.'/backup.sql.gz';
        $destination = $this->base.'/backup.enc';
        $decrypted = $this->base.'/backup.dec';
        file_put_contents($source, random_bytes(140000));

        $encryptor = app(BackupEncryptor::class);
        $encryptor->encryptFile($source, $destination);

        $this->assertFileExists($destination);
        $this->assertNotSame(file_get_contents($source), file_get_contents($destination));

        $encryptor->decryptFile($destination, $decrypted);
        $this->assertSame(file_get_contents($source), file_get_contents($decrypted));

        $tampered = $this->base.'/tampered.enc';
        $bytes = file_get_contents($destination);
        $bytes[40] = chr(ord($bytes[40]) ^ 0xFF);
        file_put_contents($tampered, $bytes);

        $this->expectException(RuntimeException::class);
        $encryptor->decryptFile($tampered, $this->base.'/tampered.dec');
    }

    public function test_s3_client_signs_requests_and_targets_bucket_and_prefix(): void
    {
        $requests = [];
        Http::fake([
            's3.us-east-1.amazonaws.com/*' => function (ClientRequest $request) use (&$requests) {
                $requests[] = $request;

                return Http::response('', 200);
            },
        ]);

        $payload = 'encrypted-bytes';
        $source = $this->base.'/file.enc';
        file_put_contents($source, $payload);

        $store = S3ObjectStore::fromConfig();
        $key = $store->upload('2027/01/site.sql.gz.enc', $source);

        $this->assertSame('vps-panel-backups/2027/01/site.sql.gz.enc', $key);
        $this->assertCount(1, $requests);

        $request = $requests[0];
        $this->assertSame('PUT', $request->method());
        $this->assertSame('https://s3.us-east-1.amazonaws.com/test-backups/vps-panel-backups/2027/01/site.sql.gz.enc', $request->url());
        $this->assertSame(hash('sha256', $payload), $request->header('x-amz-content-sha256')[0] ?? null);
        $this->assertSame($payload, $request->body());
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIATESTKEY/', $request->header('Authorization')[0] ?? '');
        $this->assertStringContainsString('/us-east-1/s3/aws4_request', $request->header('Authorization')[0] ?? '');
        $this->assertStringContainsString('SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=', $request->header('Authorization')[0] ?? '');
        $this->assertMatchesRegularExpression('/Signature=[0-9a-f]{64}$/', $request->header('Authorization')[0] ?? '');
    }

    public function test_finished_local_backup_is_encrypted_and_uploaded_offsite(): void
    {
        $source = $this->base.'/dump.sql.gz';
        file_put_contents($source, 'dump');

        $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($source): void {
            $mock->shouldReceive('create')->once()->with('site_db')->andReturn([
                'path' => $source,
                'filename' => 'site_db.sql.gz',
                'mime_type' => 'application/gzip',
                'size_bytes' => 4,
                'database' => 'site_db',
            ]);
        });

        Http::fake([
            's3.us-east-1.amazonaws.com/*' => Http::response('', 200),
        ]);

        $manager = app(LocalBackupManager::class);
        $backup = $manager->requestDatabase('site_db', 'admin@example.test');
        $manager->runPending();

        $backup->refresh();
        $this->assertSame('success', $backup->status);
        $this->assertSame('success', $backup->offsite_status);
        $this->assertTrue($backup->encrypted);
        $this->assertNotNull($backup->offsite_key);
        $this->assertStringEndsWith('.enc', $backup->offsite_key);
        $this->assertNotNull($backup->offsite_uploaded_at);

        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/test-backups/vps-panel-backups/')
            && ! str_contains($request->body(), 'dump'));
    }

    public function test_failed_upload_is_recorded_and_retry_succeeds(): void
    {
        $file = $this->base.'/retry.sql.gz';
        file_put_contents($file, gzencode('SELECT 1;'));

        $backup = LocalBackup::query()->create([
            'requested_by' => 'Admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'retry.sql.gz',
            'file_path' => $file,
            'size_bytes' => filesize($file),
            'offsite_status' => 'failed',
            'completed_at' => now(),
        ]);

        Http::fake([
            's3.us-east-1.amazonaws.com/*' => Http::sequence()
                ->push('<Error><Message>Access denied</Message></Error>', 403)
                ->push('', 200),
        ]);

        $offsite = app(OffsiteBackupManager::class);

        try {
            $offsite->upload($backup);
            $this->fail('Upload should have thrown');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Access denied', $exception->getMessage());
        }

        $backup->refresh();
        $this->assertSame('failed', $backup->offsite_status);
        $this->assertStringContainsString('Access denied', (string) $backup->offsite_error);

        $this->assertSame(1, $offsite->retryPending());
        $backup->refresh();
        $this->assertSame('success', $backup->offsite_status);
        $this->assertNull($backup->offsite_error);
    }

    public function test_restore_drill_downloads_decrypts_and_verifies_latest_offsite_backup(): void
    {
        $plain = gzencode('CREATE TABLE users (id int);');
        $file = $this->base.'/drill.sql.gz';
        file_put_contents($file, $plain);

        $backup = LocalBackup::query()->create([
            'requested_by' => 'Admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'drill.sql.gz',
            'file_path' => $file,
            'size_bytes' => filesize($file),
            'completed_at' => now(),
        ]);

        $stored = null;

        Http::fake([
            's3.us-east-1.amazonaws.com/*' => function (ClientRequest $request) use (&$stored) {
                if ($request->method() === 'PUT') {
                    $stored = $request->body();

                    return Http::response('', 200);
                }

                return Http::response($stored ?? 'missing', 200);
            },
        ]);

        $offsite = app(OffsiteBackupManager::class);
        $offsite->upload($backup);

        $result = $offsite->runDrill($backup->fresh());

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertStringContainsString('decompressed', $result['message']);

        $backup->refresh();
        $this->assertSame('passed', $backup->verify_status);
        $this->assertNotNull($backup->verified_at);
        $this->assertFalse(Incident::query()->where('key', 'backup:offsite:drill')->whereNull('resolved_at')->exists());
    }

    public function test_restore_drill_failure_raises_incident(): void
    {
        $file = $this->base.'/broken.sql.gz';
        file_put_contents($file, gzencode('SELECT 1;'));

        $backup = LocalBackup::query()->create([
            'requested_by' => 'Admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'broken.sql.gz',
            'file_path' => $file,
            'offsite_status' => 'success',
            'offsite_key' => '2027/01/broken.sql.gz.enc',
            'encrypted' => true,
            'offsite_uploaded_at' => now(),
            'completed_at' => now(),
        ]);

        Http::fake([
            's3.us-east-1.amazonaws.com/*' => Http::response('not an encrypted backup', 200),
        ]);

        $result = app(OffsiteBackupManager::class)->runDrill($backup);

        $this->assertFalse($result['ok']);
        $this->assertSame('failed', $backup->fresh()->verify_status);

        $incident = Incident::query()->where('key', 'backup:offsite:drill')->sole();
        $this->assertTrue($incident->isOpen());
        $this->assertSame('critical', $incident->severity);
    }

    public function test_watchdog_alerts_when_backup_is_stale_and_resolves_when_fresh(): void
    {
        $this->actingAs(User::factory()->create());

        LocalBackup::query()->create([
            'requested_by' => 'Admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'old.sql.gz',
            'size_bytes' => 10,
            'completed_at' => now()->subHours(72),
        ]);

        $offsite = app(OffsiteBackupManager::class);

        $result = $offsite->checkAge();
        $this->assertFalse($result['ok']);

        $incident = Incident::query()->where('key', 'backup:watchdog')->sole();
        $this->assertTrue($incident->isOpen());

        LocalBackup::query()->create([
            'requested_by' => 'Admin',
            'type' => 'database',
            'target' => 'site_db',
            'status' => 'success',
            'file_name' => 'fresh.sql.gz',
            'size_bytes' => 10,
            'offsite_status' => 'success',
            'offsite_key' => '2027/01/fresh.sql.gz.enc',
            'offsite_uploaded_at' => now(),
            'completed_at' => now(),
        ]);

        $this->assertTrue($offsite->checkAge()['ok']);
        $this->assertFalse($incident->refresh()->isOpen());
    }

    public function test_backups_page_shows_offsite_status(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/backups')
            ->assertOk()
            ->assertSee('Encrypted offsite copies')
            ->assertSee('test-backups')
            ->assertSee('Run restore drill');
    }
}
