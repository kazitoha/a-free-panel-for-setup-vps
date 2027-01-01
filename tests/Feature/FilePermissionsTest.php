<?php

namespace Tests\Feature;

use App\Filament\Pages\FileManager as FileManagerPage;
use App\Models\ActivityLog;
use App\Models\FilePermissionChange;
use App\Models\User;
use App\Services\Files\FileManager as FileManagerService;
use App\Services\Files\FilePermissionAgent;
use App\Services\Files\FilePermissionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class FilePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-permissions-'.bin2hex(random_bytes(6));
        $this->root = $this->base.'/root';
        mkdir($this->root.'/site', 0755, true);
        file_put_contents($this->root.'/site/index.php', '<?php');
        file_put_contents($this->root.'/.env', 'APP_KEY=secret');

        config([
            'panel.file_manager_roots' => [$this->root],
            'panel.file_manager_trash_path' => $this->base.'/trash',
            'panel.file_manager_protected' => ['.env', 'vendor', 'vendor/*'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_request_normalizes_mode_and_records_an_audit_event(): void
    {
        $manager = app(FilePermissionManager::class);

        $change = $manager->request(
            app(FileManagerService::class),
            $this->root,
            'site',
            '755',
            'www-data',
            'www-data',
            true,
            'admin@example.com',
        );

        $this->assertSame(FilePermissionChange::STATUS_REQUESTED, $change->status);
        $this->assertSame('0755', $change->mode);
        $this->assertSame('www-data', $change->owner);
        $this->assertSame('www-data', $change->group);
        $this->assertTrue($change->recursive);
        $this->assertSame('admin@example.com', $change->requested_by);

        $log = ActivityLog::query()->where('event', 'file.permission.request')->sole();
        $this->assertSame('admin@example.com', $log->actor);
        $this->assertSame($this->root.'/site', $log->properties['path']);
        $this->assertSame('0755', $log->properties['mode']);
    }

    public function test_request_rejects_empty_invalid_and_protected_inputs(): void
    {
        $manager = app(FilePermissionManager::class);
        $files = app(FileManagerService::class);

        try {
            $manager->request($files, $this->root, 'site', null, null, null, false, 'admin');
            $this->fail('Expected empty permission change to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Enter a mode', $exception->getMessage());
        }

        try {
            $manager->request($files, $this->root, 'site', '999', null, null, false, 'admin');
            $this->fail('Expected invalid mode to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('octal', $exception->getMessage());
        }

        try {
            $manager->request($files, $this->root, 'site', null, '../root', null, false, 'admin');
            $this->fail('Expected invalid owner to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('owner', $exception->getMessage());
        }

        try {
            $manager->request($files, $this->root, '.env', '644', null, null, false, 'admin');
            $this->fail('Expected protected path to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('protected', $exception->getMessage());
        }

        $this->assertDatabaseCount('file_permission_changes', 0);
    }

    public function test_queued_change_is_applied_through_the_restricted_helper(): void
    {
        $manager = app(FilePermissionManager::class);
        $files = app(FileManagerService::class);

        $change = $manager->request($files, $this->root, 'site', '750', 'www-data', 'www-data', false, 'admin');

        $this->mock(FilePermissionAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('apply')
                ->once()
                ->with(Mockery::on(fn (array $payload): bool => $payload['path'] === realpath($this->root.'/site')
                    && $payload['mode'] === '0750'
                    && $payload['owner'] === 'www-data'
                    && $payload['group'] === 'www-data'
                    && $payload['recursive'] === false))
                ->andReturn(['ok' => true, 'message' => 'Applied chmod 0750 and chown www-data:www-data.', 'output' => 'chmod 0750']);
        });

        $processed = app(FilePermissionManager::class)->processRequested();

        $this->assertSame(1, $processed);
        $change->refresh();
        $this->assertSame(FilePermissionChange::STATUS_SUCCESS, $change->status);
        $this->assertSame('Applied chmod 0750 and chown www-data:www-data.', $change->message);
        $this->assertSame('chmod 0750', $change->output);
        $this->assertNotNull($change->completed_at);

        $log = ActivityLog::query()->where('event', 'file.permission.apply')->sole();
        $this->assertStringContainsString('Applied permission change', $log->description);
        $this->assertSame(realpath($this->root.'/site'), $log->properties['path']);
        $this->assertArrayNotHasKey('error', $log->properties);
    }

    public function test_helper_failure_marks_the_change_failed_and_logs_the_error(): void
    {
        $change = FilePermissionChange::query()->create([
            'root' => $this->root,
            'path' => 'site',
            'mode' => '0777',
            'owner' => null,
            'group' => null,
            'recursive' => false,
            'requested_by' => 'admin',
            'status' => FilePermissionChange::STATUS_REQUESTED,
        ]);

        $this->mock(FilePermissionAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('apply')->once()->andThrow(new RuntimeException('sudo: a password is required'));
        });

        $processed = app(FilePermissionManager::class)->processRequested();

        $this->assertSame(1, $processed);
        $change->refresh();
        $this->assertSame(FilePermissionChange::STATUS_FAILED, $change->status);
        $this->assertStringContainsString('sudo: a password is required', $change->message);

        $log = ActivityLog::query()->where('event', 'file.permission.apply')->sole();
        $this->assertStringContainsString('Failed to apply permission change', $log->description);
        $this->assertSame('sudo: a password is required', $log->properties['error']);
    }

    public function test_missing_path_fails_without_calling_the_helper(): void
    {
        $change = FilePermissionChange::query()->create([
            'root' => $this->root,
            'path' => 'gone',
            'mode' => '0644',
            'owner' => null,
            'group' => null,
            'recursive' => false,
            'requested_by' => 'admin',
            'status' => FilePermissionChange::STATUS_REQUESTED,
        ]);

        $this->mock(FilePermissionAgent::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('apply');
        });

        $this->assertSame(1, app(FilePermissionManager::class)->processRequested());

        $change->refresh();
        $this->assertSame(FilePermissionChange::STATUS_FAILED, $change->status);
        $this->assertStringContainsString('no longer exists', $change->message);
    }

    public function test_files_permissions_command_processes_pending_changes(): void
    {
        FilePermissionChange::query()->create([
            'root' => $this->root,
            'path' => 'site',
            'mode' => '0755',
            'owner' => null,
            'group' => null,
            'recursive' => false,
            'requested_by' => 'admin',
            'status' => FilePermissionChange::STATUS_REQUESTED,
        ]);

        $this->mock(FilePermissionAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('apply')->once()->andReturn(['ok' => true, 'message' => 'Done.', 'output' => '']);
        });

        $this->artisan('files:permissions')
            ->expectsOutput('Processed 1 permission change(s).')
            ->assertSuccessful();

        $this->assertSame(FilePermissionChange::STATUS_SUCCESS, FilePermissionChange::query()->sole()->status);
    }

    public function test_file_manager_permission_dialog_queues_a_change_and_blocks_protected_entries(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManagerPage::class)
            ->call('openPermissionCurrent')
            ->assertSet('permissionOpen', true)
            ->set('permissionMode', '640')
            ->set('permissionOwner', 'www-data')
            ->set('permissionGroup', 'www-data')
            ->call('submitPermissionChange')
            ->assertHasNoErrors()
            ->assertSet('permissionOpen', false);

        $this->assertDatabaseHas('file_permission_changes', [
            'root' => $this->root,
            'path' => '',
            'mode' => '0640',
            'owner' => 'www-data',
            'group' => 'www-data',
            'status' => FilePermissionChange::STATUS_REQUESTED,
        ]);

        $component->set('showHidden', true);
        $index = collect($component->get('entries'))
            ->search(fn (array $entry): bool => $entry['name'] === '.env');

        $this->assertIsInt($index);

        $component
            ->call('openPermissionEntry', $index)
            ->assertSet('permissionOpen', false)
            ->assertNotified('Protected path');

        $this->assertDatabaseCount('file_permission_changes', 1);
    }
}
