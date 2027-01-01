<?php

namespace Tests\Feature;

use App\Filament\Pages\FileManager;
use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\TerminalCommand;
use App\Models\User;
use App\Services\Files\TerminalService;
use App\Services\Files\TerminalSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class FileManagerTerminalTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-terminal-'.bin2hex(random_bytes(6));
        $this->root = $this->base.'/root';
        mkdir($this->root.'/site', 0755, true);
        file_put_contents($this->root.'/site/index.php', '<?php');
        file_put_contents($this->root.'/readme.txt', 'hello');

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

    public function test_opening_terminal_on_a_folder_uses_that_folder_and_on_a_file_uses_its_parent(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManager::class);

        $component
            ->call('openTerminalEntry', $this->indexOf($component, 'site'))
            ->assertSet('terminalOpen', true)
            ->assertSet('terminalCwd', 'site')
            ->assertSee($this->root.'/site');

        $component->call('closeTerminal')->assertSet('terminalOpen', false);

        $component
            ->call('openTerminalEntry', $this->indexOf($component, 'readme.txt'))
            ->assertSet('terminalOpen', true)
            ->assertSet('terminalCwd', '');
    }

    public function test_toolbar_terminal_opens_in_the_current_directory(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManager::class)
            ->call('openDirectory', 'site')
            ->call('openCurrentDirectoryTerminal')
            ->assertSet('terminalOpen', true)
            ->assertSet('terminalCwd', 'site');
    }

    public function test_command_is_queued_and_worker_returns_output_from_the_directory(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManager::class);

        $component
            ->call('openTerminalEntry', $this->indexOf($component, 'site'))
            ->set('terminalCommand', 'pwd && echo terminal-ok')
            ->call('runTerminalCommand')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('terminal_commands', [
            'session_id' => $component->get('terminalSession'),
            'cwd' => 'site',
            'command' => 'pwd && echo terminal-ok',
            'status' => TerminalCommand::STATUS_PENDING,
        ]);

        Artisan::call('terminal:work', ['--once' => true]);

        $command = TerminalCommand::query()->firstOrFail();

        $this->assertSame(TerminalCommand::STATUS_COMPLETED, $command->status);
        $this->assertSame(0, $command->exit_code);
        $this->assertStringContainsString(realpath($this->root.'/site'), (string) $command->output);
        $this->assertStringContainsString('terminal-ok', (string) $command->output);

        $component->call('pollTerminal');

        $items = $component->get('terminalCommands');
        $this->assertCount(1, $items);
        $this->assertSame(TerminalCommand::STATUS_COMPLETED, $items[0]['status']);
        $this->assertStringContainsString('terminal-ok', $items[0]['output']);
    }

    public function test_failed_command_records_exit_code_and_output(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(FileManager::class)
            ->call('openCurrentDirectoryTerminal')
            ->set('terminalCommand', 'echo boom; exit 3')
            ->call('runTerminalCommand');

        app(TerminalService::class)->runOnce();

        $command = TerminalCommand::query()->firstOrFail();

        $this->assertSame(TerminalCommand::STATUS_COMPLETED, $command->status);
        $this->assertSame(3, $command->exit_code);
        $this->assertStringContainsString('boom', (string) $command->output);
    }

    public function test_cd_changes_directory_and_never_escapes_the_root(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManager::class)
            ->call('openCurrentDirectoryTerminal')
            ->set('terminalCommand', 'cd site')
            ->call('runTerminalCommand')
            ->assertSet('terminalCwd', 'site');

        $component
            ->set('terminalCommand', 'cd ../..')
            ->call('runTerminalCommand')
            ->assertSet('terminalCwd', 'site');

        $items = $component->get('terminalCommands');
        $this->assertSame('cd ../..', $items[1]['command']);
        $this->assertSame(TerminalCommand::STATUS_FAILED, $items[1]['status']);
        $this->assertStringContainsString('outside the allowed directory', $items[1]['output']);

        $component
            ->set('terminalCommand', 'cd ..')
            ->call('runTerminalCommand')
            ->assertSet('terminalCwd', '');
    }

    public function test_clear_resets_the_visible_history(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManager::class)
            ->call('openCurrentDirectoryTerminal')
            ->set('terminalCommand', 'cd site')
            ->call('runTerminalCommand')
            ->assertCount('terminalCommands', 1)
            ->set('terminalCommand', 'clear')
            ->call('runTerminalCommand')
            ->assertCount('terminalCommands', 0);
    }

    public function test_terminal_is_visible_from_the_file_manager_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/files')
            ->assertOk()
            ->assertSee('Terminal');
    }

    public function test_destructive_command_requires_explicit_confirmation_before_queueing(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManager::class)
            ->call('openCurrentDirectoryTerminal');

        $component
            ->set('terminalCommand', 'rm -rf site')
            ->call('runTerminalCommand')
            ->assertSet('terminalConfirmCommand', 'rm -rf site');

        $this->assertNotSame('', $component->get('terminalConfirmReason'));
        $this->assertDatabaseCount('terminal_commands', 0);

        $component->call('cancelTerminalCommand')->assertSet('terminalConfirmCommand', '');
        $this->assertDatabaseCount('terminal_commands', 0);

        $component
            ->set('terminalCommand', 'rm -rf site')
            ->call('runTerminalCommand')
            ->call('confirmTerminalCommand')
            ->assertSet('terminalConfirmCommand', '');

        $this->assertDatabaseHas('terminal_commands', [
            'session_id' => $component->get('terminalSession'),
            'command' => 'rm -rf site',
            'status' => TerminalCommand::STATUS_PENDING,
        ]);

        $log = ActivityLog::query()->where('event', 'terminal.run')->latest('id')->firstOrFail();
        $this->assertTrue($log->properties['confirmed_dangerous'] ?? false);
    }

    public function test_confirming_without_a_warning_does_not_queue_a_command(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(FileManager::class)
            ->call('openCurrentDirectoryTerminal')
            ->set('terminalConfirmCommand', 'echo bypass')
            ->call('confirmTerminalCommand');

        $this->assertDatabaseCount('terminal_commands', 0);
    }

    public function test_command_history_navigates_with_arrows_and_persists_between_sessions(): void
    {
        $this->actingAs(User::factory()->create());

        $component = Livewire::test(FileManager::class)
            ->call('openCurrentDirectoryTerminal')
            ->set('terminalCommand', 'cd site')
            ->call('runTerminalCommand')
            ->set('terminalCommand', 'echo history-one')
            ->call('runTerminalCommand');

        $this->assertSame(['cd site', 'echo history-one'], $component->get('terminalHistory'));

        $component
            ->set('terminalCommand', 'draft')
            ->call('historyUp')
            ->assertSet('terminalCommand', 'echo history-one')
            ->call('historyUp')
            ->assertSet('terminalCommand', 'cd site')
            ->call('historyUp')
            ->assertSet('terminalCommand', 'cd site')
            ->call('historyDown')
            ->assertSet('terminalCommand', 'echo history-one')
            ->call('historyDown')
            ->assertSet('terminalCommand', 'draft')
            ->call('closeTerminal')
            ->call('openCurrentDirectoryTerminal');

        $this->assertSame(['cd site', 'echo history-one'], $component->get('terminalHistory'));
    }

    public function test_terminal_settings_control_command_timeout_and_concurrency(): void
    {
        $this->actingAs(User::factory()->create());

        Setting::query()->updateOrCreate(['key' => TerminalSettings::KEY_TIMEOUT_SECONDS], ['value' => '45']);
        Setting::query()->updateOrCreate(['key' => TerminalSettings::KEY_MAX_CONCURRENCY], ['value' => '1']);

        $component = Livewire::test(FileManager::class)
            ->call('openCurrentDirectoryTerminal')
            ->set('terminalCommand', 'echo queued')
            ->call('runTerminalCommand');

        $pending = TerminalCommand::query()->firstOrFail();
        $this->assertSame(45, $pending->timeout_seconds);

        $running = TerminalCommand::query()->create([
            'session_id' => 'other-worker',
            'root' => $this->root,
            'cwd' => '',
            'command' => 'sleep 30',
            'timeout_seconds' => 45,
            'status' => TerminalCommand::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        $service = app(TerminalService::class);
        $this->assertFalse($service->runOnce());
        $this->assertSame(TerminalCommand::STATUS_PENDING, $pending->fresh()->status);

        $running->update(['status' => TerminalCommand::STATUS_COMPLETED, 'finished_at' => now()]);

        $this->assertTrue($service->runOnce());
        $this->assertSame(TerminalCommand::STATUS_COMPLETED, $pending->fresh()->status);
        $this->assertStringContainsString('queued', (string) $pending->fresh()->output);
    }

    public function test_a_command_is_stopped_when_it_exceeds_the_timeout(): void
    {
        $command = TerminalCommand::query()->create([
            'session_id' => 'timeout-session',
            'root' => $this->root,
            'cwd' => '',
            'command' => 'echo starting; sleep 20',
            'timeout_seconds' => 5,
            'status' => TerminalCommand::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        app(TerminalService::class)->execute($command);

        $command->refresh();
        $this->assertSame(TerminalCommand::STATUS_FAILED, $command->status);
        $this->assertStringContainsString('Command timed out after 5 seconds.', (string) $command->output);
    }

    public function test_terminal_output_can_be_downloaded_by_admins_only(): void
    {
        $command = TerminalCommand::query()->create([
            'session_id' => 'download-session',
            'root' => $this->root,
            'cwd' => '',
            'command' => 'echo download-ok',
            'output' => 'download-ok',
            'exit_code' => 0,
            'status' => TerminalCommand::STATUS_COMPLETED,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($admin)->get(route('admin.terminal-output', $command));
        $response->assertOk()->assertDownload('terminal-command-'.$command->getKey().'.txt');
        $this->assertStringContainsString('download-ok', $response->streamedContent());
        $this->assertStringContainsString('[exit 0]', $response->streamedContent());

        $operator = User::factory()->operator()->create();
        $this->actingAs($operator)
            ->get(route('admin.terminal-output', $command))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('admin.terminal-output', $command))
            ->assertRedirect(route('filament.admin.auth.login'));
    }

    private function indexOf($component, string $name): int
    {
        $index = collect($component->get('entries'))
            ->search(fn (array $entry): bool => $entry['name'] === $name);

        $this->assertIsInt($index);

        return $index;
    }
}
