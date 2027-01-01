<?php

namespace App\Filament\Pages\Concerns;

use App\Models\TerminalCommand;
use App\Services\Files\FileManager as FileManagerService;
use App\Services\Files\TerminalService;
use Illuminate\Support\Str;
use Throwable;

/**
 * A small terminal dialog for the File manager. Commands are queued in the
 * database and executed by the CLI worker as www-data.
 */
trait ManagesFileTerminal
{
    public bool $terminalOpen = false;

    public string $terminalSession = '';

    public string $terminalCwd = '';

    public string $terminalCommand = '';

    /**
     * @var list<array{id: int, command: string, output: string, status: string, exit_code: int|null, cwd: string, cwd_path: string}>
     */
    public array $terminalCommands = [];

    public function openCurrentDirectoryTerminal(): void
    {
        $this->openTerminalAt($this->path);
    }

    public function openTerminalEntry(int $index): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null) {
            return;
        }

        $directory = $entry['is_directory']
            ? $entry['path']
            : app(FileManagerService::class)->parentDirectory($entry['path']);

        $this->openTerminalAt($directory);
    }

    public function closeTerminal(): void
    {
        $this->terminalOpen = false;
        $this->terminalSession = '';
        $this->terminalCommand = '';
        $this->terminalCommands = [];
        $this->terminalCwd = '';
    }

    public function pollTerminal(): void
    {
        if (! $this->terminalOpen || $this->terminalSession === '') {
            return;
        }

        $wasBusy = $this->terminalBusy();
        $this->refreshTerminalCommands();

        if ($wasBusy !== $this->terminalBusy()) {
            $this->dispatch('terminal-updated');
        }
    }

    public function runTerminalCommand(TerminalService $terminal): void
    {
        $command = trim($this->terminalCommand);

        if ($command === '' || $this->terminalSession === '') {
            return;
        }

        $this->terminalCommand = '';

        if (strtolower($command) === 'clear') {
            $this->terminalSession = (string) Str::uuid();
            $this->terminalCommands = [];

            return;
        }

        $this->audit('terminal.run', 'Ran terminal command in '.$this->terminalPath(), [
            'root' => $this->root,
            'directory' => $this->terminalCwd,
            'command' => Str::limit($command, 500),
        ]);

        if (preg_match('/^cd(?:\s+(.*))?$/i', $command, $matches) === 1) {
            $this->changeTerminalDirectory($terminal, $command, trim($matches[1] ?? ''));

            return;
        }

        try {
            $terminal->queue(
                $this->terminalSession,
                $this->root,
                $this->terminalCwd,
                $command,
                auth()->user()?->email,
            );
        } catch (Throwable $exception) {
            $this->recordTerminalResult($command, $this->terminalCwd, $exception->getMessage(), 1, TerminalCommand::STATUS_FAILED);
        }

        $this->refreshTerminalCommands();
        $this->dispatch('terminal-updated');
    }

    public function terminalPath(): string
    {
        return $this->terminalPathFor($this->terminalCwd);
    }

    public function terminalBusy(): bool
    {
        foreach ($this->terminalCommands as $item) {
            if (in_array($item['status'], [TerminalCommand::STATUS_PENDING, TerminalCommand::STATUS_RUNNING], true)) {
                return true;
            }
        }

        return false;
    }

    private function openTerminalAt(string $directory): void
    {
        try {
            $cwd = app(TerminalService::class)->resolveDirectory($this->root, '', $directory);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->closeEditor();
        $this->cancelRename();
        $this->cancelTransfer();
        $this->closePanels();

        $this->terminalOpen = true;
        $this->terminalSession = (string) Str::uuid();
        $this->terminalCwd = $cwd;
        $this->terminalCommand = '';
        $this->terminalCommands = [];
    }

    private function changeTerminalDirectory(TerminalService $terminal, string $command, string $target): void
    {
        $previousCwd = $this->terminalCwd;
        $target = trim($target, "\"'");

        try {
            $newCwd = $terminal->resolveDirectory($this->root, $this->terminalCwd, $target);
            $this->terminalCwd = $newCwd;
            $this->recordTerminalResult($command, $previousCwd, '', 0, TerminalCommand::STATUS_COMPLETED);
        } catch (Throwable $exception) {
            $this->recordTerminalResult($command, $previousCwd, $exception->getMessage(), 1, TerminalCommand::STATUS_FAILED);
        }

        $this->refreshTerminalCommands();
    }

    private function recordTerminalResult(string $command, string $cwd, string $output, ?int $exitCode, string $status): void
    {
        TerminalCommand::query()->create([
            'session_id' => $this->terminalSession,
            'requested_by' => auth()->user()?->email,
            'root' => $this->root,
            'cwd' => $cwd,
            'command' => $command,
            'output' => $output,
            'exit_code' => $exitCode,
            'status' => $status,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }

    private function refreshTerminalCommands(): void
    {
        $this->terminalCommands = TerminalCommand::query()
            ->where('session_id', $this->terminalSession)
            ->orderBy('id')
            ->get()
            ->map(fn (TerminalCommand $item): array => [
                'id' => $item->id,
                'command' => $item->command,
                'output' => (string) $item->output,
                'status' => $item->status,
                'exit_code' => $item->exit_code,
                'cwd' => $item->cwd,
                'cwd_path' => $this->terminalPathFor($item->cwd),
            ])
            ->all();
    }

    private function terminalPathFor(string $cwd): string
    {
        $root = rtrim($this->root, DIRECTORY_SEPARATOR);

        return $cwd === '' ? $root : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $cwd);
    }
}
