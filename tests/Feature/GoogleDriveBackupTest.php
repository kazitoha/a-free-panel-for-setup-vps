<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageBackups;
use App\Models\GoogleDriveBackup;
use App\Models\Setting;
use App\Models\User;
use App\Services\Backups\DatabaseDumper;
use App\Services\Backups\GoogleDriveBackupRunner;
use App\Services\Databases\DatabaseInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class GoogleDriveBackupTest extends TestCase
{
    use RefreshDatabase;

    public function test_backups_page_requires_authentication(): void
    {
        $this->get('/admin/backups')
            ->assertRedirect('/admin/login');
    }

    public function test_backups_page_loads_for_authenticated_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin/backups?tab=google')
            ->assertOk()
            ->assertSee('Database backups')
            ->assertSee('Google Drive is not configured yet')
            ->assertSee('vps_database_backup')
            ->assertSee('Only the last 30 days of backups are kept')
            ->assertSee('GOOGLE_DRIVE_CLIENT_ID');
    }

    public function test_google_connect_redirects_to_consent_and_stores_oauth_state(): void
    {
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('google-drive.connect'));

        $response->assertRedirect();
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $response->headers->get('Location'));
        $response->assertSessionHas('google_drive_oauth_state');
        $this->assertStringContainsString('https%3A%2F%2Fwww.googleapis.com%2Fauth%2Fdrive.file', $response->headers->get('Location'));
    }

    public function test_google_oauth_routes_are_admin_only(): void
    {
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)
            ->get(route('google-drive.connect'))
            ->assertForbidden();

        $this->actingAs($operator)
            ->withSession(['google_drive_oauth_state' => 'valid-state'])
            ->get(route('google-drive.callback', ['state' => 'valid-state', 'code' => 'authorization-code']))
            ->assertForbidden();
    }

    public function test_google_callback_rejects_a_mismatched_oauth_state(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['google_drive_oauth_state' => 'expected-state'])
            ->get(route('google-drive.callback', ['state' => 'different-state', 'code' => 'authorization-code']))
            ->assertForbidden();

        $this->assertDatabaseMissing('settings', ['key' => 'google_drive_refresh_token']);
    }

    public function test_google_callback_stores_encrypted_refresh_token(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'short-lived-access-token',
                'refresh_token' => 'long-lived-refresh-token',
            ]),
            'www.googleapis.com/oauth2/v2/userinfo' => Http::response([
                'email' => 'backup@example.test',
            ]),
        ]);
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['google_drive_oauth_state' => 'valid-state'])
            ->get(route('google-drive.callback', ['state' => 'valid-state', 'code' => 'authorization-code']))
            ->assertRedirect(route('filament.admin.pages.backups'));

        $refreshToken = Setting::query()->where('key', 'google_drive_refresh_token')->firstOrFail();
        $storedValue = DB::table('settings')->where('key', 'google_drive_refresh_token')->value('value');

        $this->assertSame('long-lived-refresh-token', $refreshToken->value);
        $this->assertNotSame('long-lived-refresh-token', $storedValue);
        $this->assertSame('backup@example.test', Setting::query()->where('key', 'google_drive_connected_email')->firstOrFail()->value);
    }

    public function test_manual_backup_is_queued_for_the_authenticated_user(): void
    {
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        $user = User::factory()->create(['email' => 'admin@example.test']);

        $this->actingAs($user);
        Livewire::test(ManageBackups::class)
            ->call('requestBackup')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('google_drive_backups', [
            'requested_by' => 'admin@example.test',
            'database_name' => 'database',
            'status' => 'requested',
        ]);
    }

    public function test_manual_backup_queues_one_row_per_database(): void
    {
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        $this->mock(DatabaseInspector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('databases')->once()->andReturn([
                ['name' => 'alpha', 'charset' => 'utf8mb4', 'tables' => 3, 'bytes' => 1024],
                ['name' => 'beta', 'charset' => 'utf8mb4', 'tables' => 5, 'bytes' => 2048],
                ['name' => 'my-site_db', 'charset' => 'utf8mb4', 'tables' => 7, 'bytes' => 512],
                ['name' => 'vps_panel', 'charset' => 'utf8mb4', 'tables' => 17, 'bytes' => 4096],
            ]);
        });
        $user = User::factory()->create(['email' => 'admin@example.test']);

        $this->actingAs($user);
        Livewire::test(ManageBackups::class)
            ->call('requestBackup')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('google_drive_backups', 4);
        $this->assertDatabaseHas('google_drive_backups', ['database_name' => 'alpha', 'status' => 'requested']);
        $this->assertDatabaseHas('google_drive_backups', ['database_name' => 'my-site_db', 'status' => 'requested']);
        $this->assertDatabaseHas('google_drive_backups', ['database_name' => 'vps_panel', 'status' => 'requested']);
    }

    public function test_manual_backup_is_not_queued_without_google_connection(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);
        Livewire::test(ManageBackups::class)
            ->call('requestBackup')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('google_drive_backups', 0);
    }

    public function test_backup_runner_uploads_the_dump_and_records_the_drive_file(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'short-lived-access-token',
            ]),
            'www.googleapis.com/upload/drive/v3/files*' => Http::sequence()
                ->push('', 200, [
                    'Location' => 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=test-upload',
                ])
                ->push([
                    'id' => 'drive-file-id',
                    'name' => 'database-backup.sql.gz',
                    'size' => '42',
                ]),
            'www.googleapis.com/drive/v3/files*' => Http::sequence()
                ->push(['files' => [['id' => 'backup-root-folder']]])
                ->push(['files' => [['id' => 'database-folder']]]),
        ]);
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        $temporaryPath = tempnam(sys_get_temp_dir(), 'google-drive-backup-test-');
        file_put_contents($temporaryPath, 'database dump');
        $this->instance(
            DatabaseDumper::class,
            $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($temporaryPath): void {
                $mock->shouldReceive('create')->once()->andReturn([
                    'path' => $temporaryPath,
                    'filename' => 'database-backup.sql.gz',
                    'mime_type' => 'application/gzip',
                    'size_bytes' => 42,
                    'database' => 'database',
                ]);
            }),
        );
        $backup = GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.test',
            'status' => 'requested',
        ]);

        $processed = app(GoogleDriveBackupRunner::class)->runPending();
        $backup->refresh();

        $this->assertSame(1, $processed);
        $this->assertSame('success', $backup->status);
        $this->assertSame('drive-file-id', $backup->drive_file_id);
        $this->assertSame('database-backup.sql.gz', $backup->file_name);
        $this->assertSame(42, $backup->size_bytes);
        $this->assertNotNull($backup->completed_at);
        $this->assertFileDoesNotExist($temporaryPath);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), 'upload/drive/v3/files')
            && (json_decode($request->body(), true)['parents'] ?? null) === ['database-folder']);
    }

    public function test_backup_runner_finishes_even_when_the_http_client_closes_the_upload_stream(): void
    {
        Http::preventStrayRequests();
        $folderLookups = 0;
        Http::fake(function ($request) use (&$folderLookups) {
            if (str_contains($request->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'short-lived-access-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'drive/v3/files')) {
                $folderLookups++;

                return Http::response([
                    'files' => [['id' => $folderLookups === 1 ? 'backup-root-folder' : 'database-folder']],
                ]);
            }

            if (str_contains($request->url(), 'upload/drive/v3/files') && $request->method() === 'POST') {
                return Http::response('', 200, [
                    'Location' => 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=test-upload',
                ]);
            }

            if (str_contains($request->url(), 'upload/drive/v3/files')) {
                $request->toPsrRequest()->getBody()->close();

                return Http::response([
                    'id' => 'drive-file-id',
                    'name' => 'database-backup.sql.gz',
                    'size' => '42',
                ]);
            }

            return Http::response('unexpected request', 500);
        });
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        $temporaryPath = tempnam(sys_get_temp_dir(), 'google-drive-backup-test-');
        file_put_contents($temporaryPath, 'database dump');
        $this->instance(
            DatabaseDumper::class,
            $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($temporaryPath): void {
                $mock->shouldReceive('create')->once()->andReturn([
                    'path' => $temporaryPath,
                    'filename' => 'database-backup.sql.gz',
                    'mime_type' => 'application/gzip',
                    'size_bytes' => 42,
                    'database' => 'database',
                ]);
            }),
        );
        $backup = GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.test',
            'status' => 'requested',
        ]);

        app(GoogleDriveBackupRunner::class)->runPending();
        $backup->refresh();

        $this->assertSame('success', $backup->status);
        $this->assertSame('drive-file-id', $backup->drive_file_id);
    }

    public function test_daily_schedule_setting_is_saved_for_a_connected_account(): void
    {
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        $user = User::factory()->create();

        $this->actingAs($user);
        Livewire::test(ManageBackups::class)
            ->set('dailyBackupsEnabled', true)
            ->call('saveSchedule')
            ->assertHasNoErrors();

        $this->assertSame(
            '1',
            Setting::query()->where('key', 'google_drive_daily_backups_enabled')->firstOrFail()->value,
        );
    }

    public function test_backups_page_shows_a_configured_service_account_as_connected(): void
    {
        config([
            'services.google_drive.service_account_json' => $this->serviceAccountKeyFile(),
            'services.google_drive.folder_id' => 'shared-folder-id',
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin/backups?tab=google')
            ->assertOk()
            ->assertSee('Connected as panel-backup@panel-test.iam.gserviceaccount.com')
            ->assertSee('does not expire')
            ->assertDontSee('Connect with Google');
    }

    public function test_manual_backup_is_not_queued_when_the_service_account_folder_is_missing(): void
    {
        config([
            'services.google_drive.service_account_json' => $this->serviceAccountKeyFile(),
            'services.google_drive.folder_id' => null,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user);
        Livewire::test(ManageBackups::class)
            ->call('requestBackup')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('google_drive_backups', 0);

        $this->actingAs($user)
            ->get('/admin/backups?tab=google')
            ->assertOk()
            ->assertSee('Service account folder is missing')
            ->assertSee('GOOGLE_DRIVE_FOLDER_ID');
    }

    public function test_backup_runner_uploads_into_the_service_account_folder(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'service-account-access-token',
            ]),
            'www.googleapis.com/upload/drive/v3/files*' => Http::sequence()
                ->push('', 200, [
                    'Location' => 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=service-account-upload',
                ])
                ->push([
                    'id' => 'drive-file-id',
                    'name' => 'database-backup.sql.gz',
                    'size' => '42',
                ]),
            'www.googleapis.com/drive/v3/files*' => Http::sequence()
                ->push(['files' => [['id' => 'shared-root-folder']]])
                ->push(['files' => [['id' => 'shared-database-folder']]]),
        ]);
        config([
            'services.google_drive.service_account_json' => $this->serviceAccountKeyFile(),
            'services.google_drive.folder_id' => 'shared-folder-id',
        ]);
        $temporaryPath = tempnam(sys_get_temp_dir(), 'google-drive-backup-test-');
        file_put_contents($temporaryPath, 'database dump');
        $this->instance(
            DatabaseDumper::class,
            $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($temporaryPath): void {
                $mock->shouldReceive('create')->once()->andReturn([
                    'path' => $temporaryPath,
                    'filename' => 'database-backup.sql.gz',
                    'mime_type' => 'application/gzip',
                    'size_bytes' => 42,
                    'database' => 'database',
                ]);
            }),
        );
        $backup = GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.test',
            'status' => 'requested',
        ]);

        $processed = app(GoogleDriveBackupRunner::class)->runPending();
        $backup->refresh();

        $this->assertSame(1, $processed);
        $this->assertSame('success', $backup->status);
        $this->assertSame('drive-file-id', $backup->drive_file_id);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && substr_count((string) $request['assertion'], '.') === 2);
        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && str_contains($request->url(), 'drive/v3/files')
            && str_contains((string) $request['q'], "'shared-folder-id' in parents")
            && str_contains((string) $request['q'], "name = 'vps_database_backup'"));
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), 'upload/drive/v3/files')
            && (json_decode($request->body(), true)['parents'] ?? null) === ['shared-database-folder']);
    }

    public function test_google_callback_rejects_a_token_without_drive_scope(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'short-lived-access-token',
                'refresh_token' => 'long-lived-refresh-token',
                'scope' => 'openid email https://www.googleapis.com/auth/userinfo.email',
            ]),
        ]);
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['google_drive_oauth_state' => 'valid-state'])
            ->get(route('google-drive.callback', ['state' => 'valid-state', 'code' => 'authorization-code']))
            ->assertRedirect(route('filament.admin.pages.backups'))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'Drive access'));

        $this->assertDatabaseMissing('settings', ['key' => 'google_drive_refresh_token']);
    }

    public function test_backup_runner_reports_missing_drive_permission_and_disconnects(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'short-lived-access-token',
            ]),
            'www.googleapis.com/upload/drive/v3/files*' => Http::response([
                'error' => [
                    'code' => 403,
                    'message' => 'Request had insufficient authentication scopes.',
                ],
            ], 403),
            'www.googleapis.com/drive/v3/files*' => Http::sequence()
                ->push(['files' => [['id' => 'backup-root-folder']]])
                ->push(['files' => [['id' => 'database-folder']]]),
        ]);
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        Setting::query()->create(['key' => 'google_drive_connected_email', 'value' => 'backup@example.test']);
        $temporaryPath = tempnam(sys_get_temp_dir(), 'google-drive-backup-test-');
        file_put_contents($temporaryPath, 'database dump');
        $this->instance(
            DatabaseDumper::class,
            $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($temporaryPath): void {
                $mock->shouldReceive('create')->once()->andReturn([
                    'path' => $temporaryPath,
                    'filename' => 'database-backup.sql.gz',
                    'mime_type' => 'application/gzip',
                    'size_bytes' => 42,
                    'database' => 'database',
                ]);
            }),
        );
        $backup = GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.test',
            'status' => 'requested',
        ]);

        app(GoogleDriveBackupRunner::class)->runPending();
        $backup->refresh();

        $this->assertSame('failed', $backup->status);
        $this->assertStringContainsString('Reconnect Google Drive', (string) $backup->message);
        $this->assertDatabaseMissing('settings', ['key' => 'google_drive_refresh_token']);
        $this->assertDatabaseMissing('settings', ['key' => 'google_drive_connected_email']);
    }

    public function test_backup_runner_creates_the_drive_folder_tree(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'short-lived-access-token',
            ]),
            'www.googleapis.com/drive/v3/files*' => Http::sequence()
                ->push(['files' => []])
                ->push(['id' => 'created-root-folder'])
                ->push(['files' => []])
                ->push(['id' => 'created-database-folder']),
            'www.googleapis.com/upload/drive/v3/files*' => Http::sequence()
                ->push('', 200, [
                    'Location' => 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=test-upload',
                ])
                ->push([
                    'id' => 'drive-file-id',
                    'name' => 'database-backup.sql.gz',
                    'size' => '42',
                ]),
        ]);
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        $temporaryPath = tempnam(sys_get_temp_dir(), 'google-drive-backup-test-');
        file_put_contents($temporaryPath, 'database dump');
        $this->instance(
            DatabaseDumper::class,
            $this->mock(DatabaseDumper::class, function (MockInterface $mock) use ($temporaryPath): void {
                $mock->shouldReceive('create')->once()->andReturn([
                    'path' => $temporaryPath,
                    'filename' => 'database-backup.sql.gz',
                    'mime_type' => 'application/gzip',
                    'size_bytes' => 42,
                    'database' => 'database',
                ]);
            }),
        );
        $backup = GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.test',
            'status' => 'requested',
        ]);

        app(GoogleDriveBackupRunner::class)->runPending();
        $backup->refresh();

        $this->assertSame('success', $backup->status);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), 'drive/v3/files')
            && ! str_contains($request->url(), 'upload/')
            && ($payload = json_decode($request->body(), true))['name'] === 'vps_database_backup'
            && $payload['mimeType'] === 'application/vnd.google-apps.folder'
            && ! isset($payload['parents']));
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), 'drive/v3/files')
            && ! str_contains($request->url(), 'upload/')
            && ($payload = json_decode($request->body(), true))['name'] === 'database'
            && ($payload['parents'] ?? null) === ['created-root-folder']);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), 'upload/drive/v3/files')
            && (json_decode($request->body(), true)['parents'] ?? null) === ['created-database-folder']);
    }

    public function test_prune_command_deletes_old_drive_files_and_history(): void
    {
        Http::preventStrayRequests();
        $deleted = [];
        Http::fake(function ($request) use (&$deleted) {
            if (str_contains($request->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'short-lived-access-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'drive/v3/files')) {
                $query = (string) $request['q'];

                if (str_contains($query, "name = 'vps_database_backup'")) {
                    return Http::response(['files' => [['id' => 'root-folder']]]);
                }

                if (str_contains($query, 'mimeType')) {
                    return Http::response(['files' => [['id' => 'database-folder']]]);
                }

                return Http::response(['files' => [
                    ['id' => str_contains($query, "'root-folder' in parents") ? 'root-old-file' : 'database-old-file'],
                ]]);
            }

            if ($request->method() === 'DELETE') {
                $deleted[] = $request->url();

                return Http::response('', 204);
            }

            return Http::response('unexpected request', 500);
        });
        config([
            'services.google_drive.client_id' => 'client-id',
            'services.google_drive.client_secret' => 'client-secret',
        ]);
        Setting::query()->create(['key' => 'google_drive_refresh_token', 'value' => 'refresh-token']);
        $oldBackup = GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.test',
            'status' => 'success',
        ]);
        $oldBackup->forceFill(['created_at' => now()->subDays(31)])->saveQuietly();
        GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.test',
            'status' => 'success',
        ]);

        $this->artisan('backups:prune')
            ->expectsOutputToContain('Deleted 2 Google Drive file(s)')
            ->assertSuccessful();

        $this->assertCount(2, $deleted);
        $this->assertStringContainsString('root-old-file', $deleted[0]);
        $this->assertStringContainsString('database-old-file', $deleted[1]);
        $this->assertDatabaseMissing('google_drive_backups', ['id' => $oldBackup->getKey()]);
        $this->assertDatabaseCount('google_drive_backups', 1);
    }

    private function serviceAccountKeyFile(): string
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        $this->assertNotFalse($key);
        openssl_pkey_export($key, $privateKey);

        $path = tempnam(sys_get_temp_dir(), 'google-service-account-');
        file_put_contents($path, json_encode([
            'type' => 'service_account',
            'project_id' => 'panel-test',
            'client_email' => 'panel-backup@panel-test.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ], JSON_THROW_ON_ERROR));

        return $path;
    }
}
