<?php

namespace App\Services\Hosting;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class CaddyAgent
{
    private const AGENT = '/usr/local/bin/panel-caddy';

    public function agentPath(): string
    {
        return (string) config('panel.caddy_agent', self::AGENT);
    }

    public function available(): bool
    {
        return is_executable($this->agentPath());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $path): array
    {
        return $this->invoke(['show', $path]);
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(string $draftPath, string $targetPath): array
    {
        return $this->invoke(['apply', $draftPath, $targetPath]);
    }

    /**
     * @return array<string, mixed>
     */
    public function reissueCertificate(string $domain): array
    {
        return $this->invoke(['reissue-cert', $domain]);
    }

    /**
     * @return array<string, mixed>
     */
    public function installCertificate(string $domain, string $certDraft, string $keyDraft): array
    {
        return $this->invoke(['install-cert', $domain, $certDraft, $keyDraft]);
    }

    /**
     * @return array<string, mixed>
     */
    public function removeCertificate(string $domain): array
    {
        return $this->invoke(['remove-cert', $domain]);
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, mixed>
     */
    private function invoke(array $arguments): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The restricted panel-caddy helper is not installed.');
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
            throw new RuntimeException('Could not run the Caddy helper.', previous: $exception);
        }

        try {
            $response = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $error = trim($process->getErrorOutput());

            throw new RuntimeException(
                $error !== '' ? $error : 'The Caddy helper returned an invalid response.',
                previous: $exception,
            );
        }

        if (! $process->isSuccessful() || ! is_array($response) || ! ($response['ok'] ?? false)) {
            $message = is_array($response)
                ? (string) ($response['error'] ?? 'The Caddy helper failed.')
                : trim($process->getErrorOutput());

            throw new RuntimeException($message !== '' ? $message : 'The Caddy helper failed.');
        }

        return $response;
    }
}
