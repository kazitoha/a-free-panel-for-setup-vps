<?php

namespace App\Services\Files;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class FilePermissionAgent
{
    public function available(): bool
    {
        return is_executable((string) config('panel.files_agent', '/usr/local/bin/panel-files'));
    }

    /**
     * @param  array{path: string, mode: ?string, owner: ?string, group: ?string, recursive: bool}  $payload
     * @return array<string, mixed>
     */
    public function apply(array $payload): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The restricted panel-files helper is not installed.');
        }

        $agent = (string) config('panel.files_agent', '/usr/local/bin/panel-files');

        $process = new Process(
            ['sudo', '-n', $agent, 'apply'],
            base_path(),
            null,
            json_encode($payload, JSON_THROW_ON_ERROR),
            120,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not run the file permissions helper.', previous: $exception);
        }

        try {
            $response = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $error = trim($process->getErrorOutput());

            throw new RuntimeException(
                $error !== '' ? $error : 'The file permissions helper returned an invalid response.',
                previous: $exception,
            );
        }

        if (! $process->isSuccessful() || ! is_array($response) || ! ($response['ok'] ?? false)) {
            $message = is_array($response)
                ? (string) ($response['error'] ?? 'The file permissions helper failed.')
                : trim($process->getErrorOutput());

            throw new RuntimeException($message !== '' ? $message : 'The file permissions helper failed.');
        }

        return $response;
    }
}
