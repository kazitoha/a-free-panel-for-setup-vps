<?php

namespace App\Services\Connect;

use JsonException;
use Symfony\Component\Process\Process;
use Throwable;

class ConnectAgent
{
    private const AGENT = '/usr/local/bin/panel-connect';

    public function agentPath(): string
    {
        return (string) config('panel.connect_agent', self::AGENT);
    }

    public function available(): bool
    {
        return is_executable($this->agentPath());
    }

    /**
     * @param  array<string, string|int|bool>  $params
     * @return array<string, mixed>
     */
    public function mysqlMaster(array $params): array
    {
        return $this->invoke('mysql-master', $params, 300);
    }

    /**
     * @param  array<string, string|int|bool>  $params
     * @return array<string, mixed>
     */
    public function mysqlReplica(array $params): array
    {
        return $this->invoke('mysql-replica', $params, 1500);
    }

    /**
     * @param  array<string, string|int|bool>  $params
     * @return array<string, mixed>
     */
    public function syncthingEnsure(array $params): array
    {
        return $this->invoke('syncthing-ensure', $params, 600);
    }

    /**
     * @param  array<string, string|int|bool>  $params
     * @return array<string, mixed>
     */
    private function invoke(string $action, array $params, int $timeout): array
    {
        if (! $this->available()) {
            throw new ConnectException('The restricted panel-connect helper is not installed. Re-run the installer or update helper script.');
        }

        $input = '';

        foreach ($params as $key => $value) {
            if (preg_match('/^[a-z_]+$/', $key) !== 1) {
                throw new ConnectException("Invalid helper parameter: {$key}.");
            }

            $string = is_bool($value) ? ($value ? '1' : '0') : (string) $value;

            if (str_contains($string, "\n") || str_contains($string, "\r")) {
                throw new ConnectException("Invalid helper value for {$key}.");
            }

            $input .= $key.'='.$string."\n";
        }

        $process = new Process(
            ['sudo', '-n', $this->agentPath(), $action],
            base_path(),
            null,
            $input,
            $timeout,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new ConnectException('Could not run the panel-connect helper: '.$exception->getMessage(), 500, $exception);
        }

        $raw = trim($process->getOutput());

        try {
            $response = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $error = trim($process->getErrorOutput());

            throw new ConnectException(
                $error !== '' ? $error : 'The panel-connect helper returned an invalid response.',
                500,
                $exception,
            );
        }

        if (! $process->isSuccessful() || ! is_array($response) || ($response['ok'] ?? false) !== true) {
            $message = is_array($response)
                ? (string) ($response['error'] ?? 'The panel-connect helper failed.')
                : trim($process->getErrorOutput());

            throw new ConnectException($message !== '' ? $message : 'The panel-connect helper failed.');
        }

        return $response;
    }
}
