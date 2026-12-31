<?php

namespace App\Services\Operations;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class PanelUpdateAgent
{
    private const AGENT = '/usr/local/bin/panel-update';

    public function agentPath(): string
    {
        return (string) config('panel.update_agent', self::AGENT);
    }

    public function available(): bool
    {
        return is_executable($this->agentPath());
    }

    /**
     * Fast-forward the panel checkout to the latest commit on the branch as
     * root (the .git directory is root-owned) and hand files back to www-data.
     *
     * @return array<string, mixed>
     */
    public function pull(string $branch): array
    {
        return $this->invoke(['pull', $branch], 300);
    }

    /**
     * Reset the panel checkout to a previous commit (used on update failure).
     *
     * @return array<string, mixed>
     */
    public function rollback(string $commit): array
    {
        return $this->invoke(['rollback', $commit], 300);
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, mixed>
     */
    private function invoke(array $arguments, int $timeout): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The restricted panel-update helper is not installed. Re-run the installer or deploy/panel-update.');
        }

        $process = new Process(
            ['sudo', '-n', $this->agentPath(), ...$arguments],
            base_path(),
            null,
            null,
            $timeout,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not run the panel-update helper: '.$exception->getMessage(), previous: $exception);
        }

        try {
            $response = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $error = trim($process->getErrorOutput());

            throw new RuntimeException(
                $error !== '' ? $error : 'The panel-update helper returned an invalid response.',
                previous: $exception,
            );
        }

        if (! $process->isSuccessful() || ! is_array($response) || ($response['ok'] ?? false) !== true) {
            $message = is_array($response)
                ? (string) ($response['error'] ?? $response['message'] ?? 'The panel-update helper failed.')
                : trim($process->getErrorOutput());

            throw new RuntimeException($message !== '' ? $message : 'The panel-update helper failed.');
        }

        return $response;
    }
}
