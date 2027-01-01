<?php

namespace App\Services\Files;

use App\Models\TerminalCommand;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Queues commands typed in the File manager terminal and runs them as the web
 * server user (www-data) from the CLI worker, because PHP-FPM disables the
 * process functions. The worker and the panel share the terminal_commands
 * table; nothing typed in the browser is ever passed to a shell by PHP-FPM.
 */
class TerminalService
{
    public const TIMEOUT_SECONDS = 120;

    public const OUTPUT_LIMIT = 100000;

    public const MAX_COMMAND_LENGTH = 4000;

    public function __construct(
        private FileManager $files,
        private TerminalSettings $settings,
    ) {}

    public function queue(string $sessionId, string $root, string $cwd, string $command, ?string $requestedBy = null): TerminalCommand
    {
        $command = trim($command);

        if ($command === '') {
            throw new RuntimeException('Enter a command to run.');
        }

        if (mb_strlen($command) > self::MAX_COMMAND_LENGTH) {
            throw new RuntimeException('The command is too long (maximum '.self::MAX_COMMAND_LENGTH.' characters).');
        }

        $resolved = $this->files->resolve($root, $cwd);

        if (! is_dir($resolved)) {
            throw new RuntimeException('The terminal directory no longer exists.');
        }

        return TerminalCommand::query()->create([
            'session_id' => $sessionId,
            'requested_by' => $requestedBy,
            'root' => $root,
            'cwd' => $cwd,
            'command' => $command,
            'timeout_seconds' => $this->settings->timeoutSeconds(),
            'status' => TerminalCommand::STATUS_PENDING,
        ]);
    }

    /**
     * Resolve a directory inside the root, supporting relative paths, ".."
     * and absolute paths that start at the root. Returns a normalized path
     * relative to the root.
     */
    public function resolveDirectory(string $root, string $cwd, ?string $target = null): string
    {
        $realRoot = realpath($root);

        if ($realRoot === false) {
            throw new RuntimeException('The terminal root no longer exists.');
        }

        $target = trim((string) $target);

        if ($target === '' || $target === '~') {
            $relative = '';
        } elseif (str_starts_with($target, '/')) {
            $normalizedTarget = rtrim($target, '/');

            if ($normalizedTarget === $realRoot) {
                $relative = '';
            } elseif (str_starts_with($normalizedTarget, $realRoot.DIRECTORY_SEPARATOR)) {
                $relative = substr($normalizedTarget, strlen($realRoot) + 1);
            } else {
                throw new RuntimeException('That path is outside the allowed directory.');
            }
        } else {
            $joined = trim($cwd.'/'.$target, '/');
            $segments = [];

            foreach (explode('/', $joined) as $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }

                if ($segment === '..') {
                    if ($segments === []) {
                        throw new RuntimeException('That path is outside the allowed directory.');
                    }

                    array_pop($segments);

                    continue;
                }

                $segments[] = $segment;
            }

            $relative = implode('/', $segments);
        }

        $resolved = $this->files->resolve($realRoot, $relative);

        if (! is_dir($resolved)) {
            throw new RuntimeException('Not a directory: '.$target);
        }

        return $resolved === $realRoot ? '' : ltrim(substr($resolved, strlen($realRoot)), DIRECTORY_SEPARATOR);
    }

    /**
     * Claim and run the next pending command. Returns true when a row was
     * handled so the worker can loop without sleeping.
     */
    public function runOnce(): bool
    {
        $this->markStaleRunningCommands();

        $running = TerminalCommand::query()
            ->where('status', TerminalCommand::STATUS_RUNNING)
            ->count();

        if ($running >= $this->settings->maxConcurrency()) {
            return false;
        }

        $next = TerminalCommand::query()
            ->where('status', TerminalCommand::STATUS_PENDING)
            ->orderBy('id')
            ->first();

        if ($next === null) {
            return false;
        }

        $claimed = TerminalCommand::query()
            ->whereKey($next->getKey())
            ->where('status', TerminalCommand::STATUS_PENDING)
            ->update([
                'status' => TerminalCommand::STATUS_RUNNING,
                'started_at' => now(),
            ]);

        if ($claimed === 0) {
            return true;
        }

        $next->refresh();
        $this->execute($next);

        return true;
    }

    public function pruneOld(): int
    {
        return TerminalCommand::query()
            ->whereIn('status', [TerminalCommand::STATUS_COMPLETED, TerminalCommand::STATUS_FAILED])
            ->where('created_at', '<', now()->subDay())
            ->delete();
    }

    public function execute(TerminalCommand $terminalCommand): void
    {
        $timeout = $this->resolveTimeout($terminalCommand);

        try {
            $cwd = $this->files->resolve($terminalCommand->root, $terminalCommand->cwd);

            if (! is_dir($cwd)) {
                throw new RuntimeException('The terminal directory no longer exists.');
            }

            $process = Process::fromShellCommandline(
                $terminalCommand->command,
                $cwd,
                [
                    'TERM' => 'dumb',
                    'NO_COLOR' => '1',
                    'CLICOLOR' => '0',
                    'LANG' => 'C.UTF-8',
                    'LC_ALL' => 'C.UTF-8',
                ],
                '',
                $timeout,
            );

            try {
                $process->run();
                $exitCode = $process->getExitCode();
                $output = $process->getOutput().$process->getErrorOutput();
                $status = TerminalCommand::STATUS_COMPLETED;
            } catch (ProcessTimedOutException) {
                $exitCode = null;
                $output = trim($process->getOutput().$process->getErrorOutput());
                $output .= ($output === '' ? '' : "\n").'Command timed out after '.$timeout.' seconds.';
                $status = TerminalCommand::STATUS_FAILED;
            }

            $terminalCommand->update([
                'status' => $status,
                'exit_code' => $exitCode,
                'output' => $this->cleanOutput($output),
                'finished_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $terminalCommand->update([
                'status' => TerminalCommand::STATUS_FAILED,
                'exit_code' => null,
                'output' => $this->cleanOutput($exception->getMessage()),
                'finished_at' => now(),
            ]);
        }
    }

    /**
     * Return a human-readable warning when a command matches one of the
     * destructive patterns the UI asks the operator to confirm first.
     */
    public static function dangerousReason(string $command): ?string
    {
        $command = trim($command);

        if ($command === '') {
            return null;
        }

        $patterns = [
            '/(^|[;&|]\s*)rm\s+(-[a-zA-Z]*[rf][a-zA-Z]*\s+|--recursive|--force)/i' => 'This recursively deletes files and cannot be undone.',
            '/\bdd\s+/i' => 'dd writes raw data to disks and can destroy the filesystem.',
            '/\bmkfs(\.[a-z0-9]+)?\b/i' => 'mkfs formats a filesystem and destroys its data.',
            '/\bchmod\s+(-R\s+)?[0-7]*777\b/i' => 'World-writable 777 permissions are a security risk.',
            '/\bchown\s+-R\b[^;&|]*\s\/(\s|$|;|&|\|)/i' => 'Recursively changing ownership of / can break the whole server.',
            '/\b(shutdown|reboot|poweroff|halt)\b/i' => 'This restarts or powers off the server.',
            '/\b(mv|cp)\s+[^;&|]*\s\/(\s|$|;|&|\|)/i' => 'Writing directly to / can overwrite system files.',
            '/>\s*\/dev\/(sd|nvme|vd|hd)[a-z0-9]*/i' => 'Writing to a block device destroys its filesystem.',
            '/:\s*\(\s*\)\s*\{/' => 'This is a fork bomb pattern.',
            '/\btruncate\b[^;&|]*-s\s*0\b/i' => 'truncate -s 0 erases file contents.',
            '/\b(history\s+-c|passwd|visudo|userdel|groupdel)\b/i' => 'This changes system users or shell history.',
        ];

        foreach ($patterns as $pattern => $reason) {
            if (preg_match($pattern, $command) === 1) {
                return $reason;
            }
        }

        return null;
    }

    private function resolveTimeout(TerminalCommand $terminalCommand): int
    {
        $timeout = $terminalCommand->timeout_seconds ?? $this->settings->timeoutSeconds();

        return max(5, min(1800, (int) $timeout));
    }

    private function markStaleRunningCommands(): void
    {
        $running = TerminalCommand::query()
            ->where('status', TerminalCommand::STATUS_RUNNING)
            ->get();

        foreach ($running as $terminalCommand) {
            $timeout = max(5, min(1800, (int) ($terminalCommand->timeout_seconds ?? $this->settings->timeoutSeconds())));

            if ($terminalCommand->started_at !== null && $terminalCommand->started_at->lt(now()->subSeconds($timeout + 60))) {
                $terminalCommand->update([
                    'status' => TerminalCommand::STATUS_FAILED,
                    'output' => 'The worker stopped before this command finished (timeout).',
                    'finished_at' => now(),
                ]);
            }
        }
    }

    private function cleanOutput(string $output): string
    {
        $output = str_replace(["\r\n", "\r"], "\n", $output);
        $output = (string) preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $output);
        $output = str_replace("\0", '', $output);
        $output = rtrim($output);

        return Str::limit($output, self::OUTPUT_LIMIT, "\n… output truncated …");
    }
}
