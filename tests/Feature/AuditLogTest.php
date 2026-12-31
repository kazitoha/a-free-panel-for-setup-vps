<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Pages\FileManager;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Security\FirewallManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-audit-'.bin2hex(random_bytes(6));
        $this->root = $this->base.'/root';
        mkdir($this->root, 0755, true);

        config([
            'panel.file_manager_roots' => [$this->root],
            'panel.file_manager_trash_path' => $this->base.'/trash',
            'panel.file_manager_protected' => ['.env'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_activity_page_requires_authentication(): void
    {
        $this->get(ActivityLogResource::getUrl())
            ->assertRedirect('/admin/login');
    }

    public function test_activity_page_lists_entries_for_operators(): void
    {
        $operator = User::factory()->operator()->create();

        ActivityLog::query()->create([
            'actor' => 'admin@example.test',
            'event' => 'firewall.request',
            'description' => 'Allow rule queued for port 8080/tcp',
            'ip_address' => '203.0.113.9',
        ]);

        $this->actingAs($operator)
            ->get(ActivityLogResource::getUrl())
            ->assertOk()
            ->assertSee('Allow rule queued for port 8080/tcp')
            ->assertSee('admin@example.test');
    }

    public function test_file_edits_are_audited_with_the_actor_and_ip(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->actingAs($admin);

        $component = Livewire::test(FileManager::class)
            ->set('newName', 'notes.txt')
            ->call('createFile')
            ->set('editorContents', 'hello')
            ->call('saveFile');

        $component->call('closeEditor');

        $entry = ActivityLog::query()->where('event', 'file.update')->sole();

        $this->assertSame('admin@example.test', $entry->actor);
        $this->assertSame('127.0.0.1', $entry->ip_address);
        $this->assertSame('notes.txt', $entry->properties['path']);
        $this->assertStringContainsString('notes.txt', $entry->description);
    }

    public function test_queued_firewall_changes_are_audited(): void
    {
        Cache::put('firewall.snapshot', [
            'available' => true,
            'active' => true,
            'ssh_ports' => [],
            'rules' => [],
        ], now()->addMinutes(2));

        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->actingAs($admin);

        app(FirewallManager::class)->requestRule('allow', 8080, 'tcp', null, 'admin@example.test');

        $entry = ActivityLog::query()->where('event', 'firewall.request')->sole();

        $this->assertSame('admin@example.test', $entry->actor);
        $this->assertSame(8080, $entry->properties['port']);
        $this->assertSame('tcp', $entry->properties['protocol']);
    }

    public function test_successful_and_failed_sign_ins_are_audited(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.test',
            'password' => 'secret-password',
        ]);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@example.test', 'password' => 'wrong-password'])
            ->call('authenticate')
            ->assertHasErrors();

        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@example.test', 'password' => 'secret-password'])
            ->call('authenticate')
            ->assertHasNoErrors();

        $failed = ActivityLog::query()->where('event', 'auth.login_failed')->sole();
        $login = ActivityLog::query()->where('event', 'auth.login')->sole();

        $this->assertSame('admin@example.test', $failed->properties['email']);
        $this->assertSame($user->getKey(), $login->user_id);
        $this->assertSame('admin@example.test', $login->actor);
    }

    public function test_prune_command_deletes_only_old_entries(): void
    {
        $old = ActivityLog::query()->create([
            'actor' => 'admin@example.test',
            'event' => 'settings.update',
            'description' => 'old entry',
        ]);

        $old->forceFill(['created_at' => now()->subDays(120)])->save();

        ActivityLog::query()->create([
            'actor' => 'admin@example.test',
            'event' => 'settings.update',
            'description' => 'fresh entry',
        ]);

        $this->artisan('activity:prune', ['--days' => 90])
            ->assertSuccessful();

        $this->assertDatabaseMissing('activity_logs', ['description' => 'old entry']);
        $this->assertDatabaseHas('activity_logs', ['description' => 'fresh entry']);
    }
}
