<?php

namespace App\Services\Domains;

use App\Models\Domain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs the per-domain Laravel runtime (scheduler and queue worker) from the
 * CLI scheduler. PHP-FPM disables process execution, so these commands only
 * ever run as the web server user via cron, never from the web request.
 */
class DomainRuntime
{
    private const OUTPUT_LIMIT = 5000;

    public function runScheduler(Domain $domain): array
    {
        return $this->run($domain, 'scheduler', 'schedule:run', 120);
    }

    public function runWorker(Domain $domain): array
    {
        return $this->run($domain, 'worker', 'queue:work --stop-when-empty --max-time=25 --tries=3', 90);
    }

    /**
     * @return array{status: string, exit_code: ?int, output: string}
     */
    private function run(Domain $domain, string $task, string $artisanCommand, int $timeout): array
    {
        $lock = Cache::lock("domain-runtime:{$domain->getKey()}:{$task}", $timeout + 30);

        if (! $lock->get()) {
            return ['status' => 'skipped', 'exit_code' => null, 'output' => 'Another run is still in progress.'];
        }

        try {
            $result = $this->execute($domain, $artisanCommand, $timeout);
        } finally {
            $lock->release();
        }

        $state = $domain->runtime_state ?? [];
        $state[$task] = [
            'status' => $result['status'],
            'exit_code' => $result['exit_code'],
            'output' => $result['output'],
            'at' => now()->toIso8601String(),
        ];

        $domain->forceFill(['runtime_state' => $state])->saveQuietly();

        return $result;
    }

    /**
     * @return array{status: string, exit_code: ?int, output: string}
     */
    private function execute(Domain $domain, string $artisanCommand, int $timeout): array
    {
        $root = $domain->resolvedAppRoot();

        if ($root === null) {
            return $this->failure('The application root is not set or is outside the allowed directories.');
        }

        $artisan = $root.'/artisan';

        if (! is_file($artisan)) {
            return $this->failure("No artisan file found at {$artisan}.");
        }

        $process = new Process(
            [$this->phpBinary($domain), 'artisan', ...explode(' ', $artisanCommand)],
            $root,
            null,
            null,
            $timeout,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            return $this->failure($exception->getMessage());
        }

        $exitCode = $process->getExitCode();
        $output = Str::limit(trim($process->getOutput()."\n".$process->getErrorOutput()), self::OUTPUT_LIMIT);

        return [
            'status' => $exitCode === 0 ? 'success' : 'failed',
            'exit_code' => $exitCode,
            'output' => $output,
        ];
    }

    private function phpBinary(Domain $domain): string
    {
        $version = $domain->php_version;

        if (is_string($version) && preg_match('/^\d+\.\d+$/', $version) === 1) {
            $candidate = '/usr/bin/php'.$version;

            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return is_executable(PHP_BINARY) ? PHP_BINARY : 'php';
    }

    /**
     * @return array{status: string, exit_code: ?int, output: string}
     */
    private function failure(string $message): array
    {
        return ['status' => 'failed', 'exit_code' => null, 'output' => Str::limit($message, self::OUTPUT_LIMIT)];
    }
}
