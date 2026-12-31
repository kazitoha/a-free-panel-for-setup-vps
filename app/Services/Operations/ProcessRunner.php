<?php

namespace App\Services\Operations;

use Symfony\Component\Process\Process;
use Throwable;

class ProcessRunner
{
    public const DEFAULT_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    /**
     * Run an external command as the current user (the CLI scheduler's
     * www-data), capturing merged stdout/stderr. Retries transient failures.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     * @return array{ok: bool, exit_code: int, output: string}
     */
    public function run(array $command, ?string $cwd = null, array $env = [], int $timeout = 600, int $attempts = 1): array
    {
        $attempts = max(1, $attempts);
        $last = ['ok' => false, 'exit_code' => -1, 'output' => ''];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $last = $this->runOnce($command, $cwd, $env, $timeout);

            if ($last['ok']) {
                return $last;
            }
        }

        return $last;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     * @return array{ok: bool, exit_code: int, output: string}
     */
    private function runOnce(array $command, ?string $cwd, array $env, int $timeout): array
    {
        $processEnv = array_merge([
            'PATH' => self::DEFAULT_PATH,
        ], $env);

        $process = new Process($command, $cwd ?? base_path(), $processEnv, null, $timeout);
        $process->setIdleTimeout(null);

        try {
            $process->run();
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'exit_code' => -1,
                'output' => $exception->getMessage(),
            ];
        }

        return [
            'ok' => $process->isSuccessful(),
            'exit_code' => (int) ($process->getExitCode() ?? -1),
            'output' => trim($process->getOutput()."\n".$process->getErrorOutput()),
        ];
    }
}
