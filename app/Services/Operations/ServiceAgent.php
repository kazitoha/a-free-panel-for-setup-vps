<?php

namespace App\Services\Operations;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class ServiceAgent
{
    private const AGENT = '/usr/local/bin/panel-service';

    public function agentPath(): string
    {
        return (string) config('panel.service_agent', self::AGENT);
    }

    public function available(): bool
    {
        return is_executable($this->agentPath());
    }

    /**
     * @return array<string, mixed>
     */
    public function reload(string $unit): array
    {
        return $this->invoke(['reload', $unit]);
    }

    /**
     * @return array<string, mixed>
     */
    public function restart(string $unit): array
    {
        return $this->invoke(['restart', $unit]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rootCrontab(): array
    {
        return $this->invoke(['schedules']);
    }

    /**
     * @return array<string, mixed>
     */
    public function mailQueue(): array
    {
        return $this->invoke(['mail-queue']);
    }

    /**
     * @return array<string, mixed>
     */
    public function flushMailQueue(): array
    {
        return $this->invoke(['mail-flush']);
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, mixed>
     */
    private function invoke(array $arguments): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The restricted panel-service helper is not installed.');
        }

        $process = new Process(
            ['sudo', '-n', $this->agentPath(), ...$arguments],
            base_path(),
            null,
            null,
            120,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not run the service helper.', previous: $exception);
        }

        try {
            $response = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $error = trim($process->getErrorOutput());

            throw new RuntimeException(
                $error !== '' ? $error : 'The service helper returned an invalid response.',
                previous: $exception,
            );
        }

        if (! $process->isSuccessful() || ! is_array($response) || ! ($response['ok'] ?? false)) {
            $message = is_array($response)
                ? (string) ($response['error'] ?? $response['message'] ?? 'The service helper failed.')
                : trim($process->getErrorOutput());

            $output = is_array($response) ? trim((string) ($response['output'] ?? '')) : '';

            throw new RuntimeException($message !== '' ? $message.($output !== '' ? ': '.$output : '') : 'The service helper failed.');
        }

        return $response;
    }
}
