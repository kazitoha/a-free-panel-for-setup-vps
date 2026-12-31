<?php

namespace App\Services\Security;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class FirewallAgent
{
    private const AGENT = '/usr/local/bin/panel-firewall';

    public function available(): bool
    {
        return is_executable(self::AGENT);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->invoke('status');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function apply(array $payload): array
    {
        return $this->invoke('apply', $payload);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function invoke(string $action, ?array $payload = null): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The restricted panel-firewall helper is not installed.');
        }

        $input = $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR);
        $process = new Process(
            ['sudo', '-n', self::AGENT, $action],
            base_path(),
            null,
            $input,
            60,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not run the firewall helper.', previous: $exception);
        }

        try {
            $response = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $error = trim($process->getErrorOutput());

            throw new RuntimeException(
                $error !== '' ? $error : 'The firewall helper returned an invalid response.',
                previous: $exception,
            );
        }

        if (! $process->isSuccessful() || ! is_array($response) || ! ($response['ok'] ?? false)) {
            $message = is_array($response)
                ? (string) ($response['error'] ?? 'The firewall helper failed.')
                : trim($process->getErrorOutput());

            throw new RuntimeException($message !== '' ? $message : 'The firewall helper failed.');
        }

        return $response;
    }
}
