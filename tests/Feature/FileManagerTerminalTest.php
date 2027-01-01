<?php

namespace Tests\Feature;

use App\Filament\Pages\FileManager;
use App\Models\TerminalCommand;
use App\Models\User;
use App\Services\Files\TerminalService;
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

    private function indexOf($component, string $name): int
    {
        $index = collect($component->get('entries'))
            ->search(fn (array $entry): bool => $entry['name'] === $name);

        $this->assertIsInt($index);

        return $index;
    }
}
