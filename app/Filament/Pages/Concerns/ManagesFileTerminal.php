<?php

namespace App\Filament\Pages\Concerns;

use App\Models\TerminalCommand;
use App\Services\Files\FileManager as FileManagerService;
use App\Services\Files\TerminalService;
use Illuminate\Support\Str;
use Throwable;

/**
 * A small terminal dialog for the File manager. Commands are queued in the
 * database and executed by the CLI worker as www-data. Destructive commands
 * ask for confirmation first and command history can be browsed with the
 * arrow keys.
 */
trait ManagesFileTerminal
{
    public bool $terminalOpen = false;

    public string $terminalSession = '';

    public string $terminalCwd = '';

    public string $terminalCommand = '';

    public string $terminalConfirmCommand = '';

    public string $terminalConfirmReason = '';

    /**
     * @var list<string>
     */
    public array $terminalHistory = [];

    public ?int $terminalHistoryIndex = null;

    public string $terminalDraft = '';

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
        $this->terminalConfirmCommand = '';
        $this->terminalConfirmReason = '';
        $this->terminalHistoryIndex = null;
        $this->terminalDraft = '';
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

    public function historyUp(): void
    {
        if ($this->terminalHistory === []) {
            return;
        }

        if ($this->terminalHistoryIndex === null) {
            $this->terminalDraft = $this->terminalCommand;
            $this->terminalHistoryIndex = count($this->terminalHistory) - 1;
        } else {
            $this->terminalHistoryIndex = max(0, $this->terminalHistoryIndex - 1);
        }

        $this->terminalCommand = $this->terminalHistory[$this->terminalHistoryIndex];
    }

    public function historyDown(): void
    {
        if ($this->terminalHistoryIndex === null) {
            return;
        }

        if ($this->terminalHistoryIndex >= count($this->terminalHistory) - 1) {
            $this->terminalHistoryIndex = null;
            $this->terminalCommand = $this->terminalDraft;

            return;
        }

        $this->terminalHistoryIndex++;
        $this->terminalCommand = $this->terminalHistory[$this->terminalHistoryIndex];
    }

    public function runTerminalCommand(TerminalService $terminal): void
    {
        $command = trim($this->terminalCommand);

        if ($command === '' || $this->terminalSession === '') {
            return;
        }

        if ($command === $this->terminalConfirmCommand && $this->terminalConfirmCommand !== '') {
            $this->confirmTerminalCommand($terminal);

            return;
        }

        if (strtolower($command) === 'clear') {
            $this->terminalCommand = '';
            $this->terminalSession = (string) Str::uuid();
            $this->terminalCommands = [];
            $this->terminalConfirmCommand = '';
            $this->terminalConfirmReason = '';
            $this->terminalHistoryIndex = null;

            return;
        }

        $reason = TerminalService::dangerousReason($command);

        if ($reason !== null) {
            $this->terminalConfirmCommand = $command;
            $this->terminalConfirmReason = $reason;

            return;
        }

        $this->queueTerminalCommand($terminal, $command);
    }

    public function confirmTerminalCommand(TerminalService $terminal): void
    {
        $command = trim($this->terminalConfirmCommand);
        $reason = $this->terminalConfirmReason;

        $this->terminalConfirmCommand = '';
        $this->terminalConfirmReason = '';

        if ($command === '' || $reason === '' || TerminalService::dangerousReason($command) === null) {
            return;
        }

        $this->queueTerminalCommand($terminal, $command, confirmedDanger: true);
    }

    public function cancelTerminalCommand(): void
    {
        $this->terminalConfirmCommand = '';
        $this->terminalConfirmReason = '';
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

    private function queueTerminalCommand(TerminalService $terminal, string $command, bool $confirmedDanger = false): void
    {
        $this->terminalCommand = '';
        $this->terminalHistoryIndex = null;

        $this->audit('terminal.run', 'Ran terminal command in '.$this->terminalPath(), [
            'root' => $this->root,
            'directory' => $this->terminalCwd,
            'command' => Str::limit($command, 500),
            'confirmed_dangerous' => $confirmedDanger,
        ]);

        if (preg_match('/^cd(?:\s+(.*))?$/i', $command, $matches) === 1) {
            $this->changeTerminalDirectory($terminal, $command, trim($matches[1] ?? ''));
            $this->rememberCommand($command);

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
            $this->rememberCommand($command);
        } catch (Throwable $exception) {
            $this->recordTerminalResult($command, $this->terminalCwd, $exception->getMessage(), 1, TerminalCommand::STATUS_FAILED);
        }

        $this->refreshTerminalCommands();
        $this->dispatch('terminal-updated');
    }

    private function rememberCommand(string $command): void
    {
        if ($this->terminalHistory === [] || end($this->terminalHistory) !== $command) {
            $this->terminalHistory[] = $command;
            $this->terminalHistory = array_slice($this->terminalHistory, -100);
        }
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
        $this->terminalConfirmCommand = '';
        $this->terminalConfirmReason = '';
        $this->terminalHistoryIndex = null;
        $this->terminalDraft = '';
        $this->terminalHistory = $this->loadTerminalHistory();
    }

    /**
     * @return list<string>
     */
    private function loadTerminalHistory(): array
    {
        $email = auth()->user()?->email;

        if ($email === null) {
            return [];
        }

        return TerminalCommand::query()
            ->where('requested_by', $email)
            ->orderByDesc('id')
            ->limit(100)
            ->pluck('command')
            ->filter(fn ($command): bool => is_string($command) && trim($command) !== '' && strtolower(trim($command)) !== 'clear')
            ->map(fn (string $command): string => trim($command))
            ->reverse()
            ->values()
            ->all();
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
