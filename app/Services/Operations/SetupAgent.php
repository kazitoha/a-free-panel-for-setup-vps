<?php

namespace App\Services\Operations;

use Symfony\Component\Process\Process;
use Throwable;

class SetupAgent
{
    private const AGENT = '/usr/local/bin/panel-setup';

    private const INSTALLER = '/usr/local/lib/panel/panel-install.sh';

    public function agentPath(): string
    {
        return (string) config('panel.setup_agent', self::AGENT);
    }

    public function installerPath(): string
    {
        return (string) config('panel.setup_installer', self::INSTALLER);
    }

    public function available(): bool
    {
        return is_executable($this->agentPath()) && is_file($this->installerPath());
    }

    /**
     * Run the root-owned component installer through sudo. Must be called from
     * the CLI scheduler; PHP-FPM has command execution disabled.
     *
     * @param  array<string, string>  $options
     * @return array{ok: bool, exit_code: ?int, output: string}
     */
    public function install(string $component, array $options = []): array
    {
        if (! $this->available()) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => 'The restricted panel-setup helpers are not installed. Run sudo panel-deploy (or deploy/install.sh) once on the server to restore them.',
            ];
        }

        $arguments = ['install', $component];

        if ($component === 'mailu') {
            $arguments[] = (string) ($options['mail_hostname'] ?? '');

            if (($options['mail_domain'] ?? '') !== '') {
                $arguments[] = (string) $options['mail_domain'];
            }
        }

        $process = new Process(
            ['sudo', '-n', $this->agentPath(), ...$arguments],
            base_path(),
            null,
            null,
            1800,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => 'Could not run the component helper: '.$exception->getMessage(),
            ];
        }

        $output = trim($process->getOutput());

        if (trim($process->getErrorOutput()) !== '') {
            $output = trim($output."\n".$process->getErrorOutput());
        }

        if (strlen($output) > 20000) {
            $output = "... (truncated)\n".substr($output, -20000);
        }

        $exitCode = $process->getExitCode();

        return [
            'ok' => $process->isSuccessful(),
            'exit_code' => is_int($exitCode) ? $exitCode : null,
            'output' => $output,
        ];
    }
}
