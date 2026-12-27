<?php

namespace App\Services;

use App\Models\Domain;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs the per-domain deploy command queued from the panel. The command runs
 * as the web server user (www-data) through the CLI scheduler, inside the
 * domain's own application root, never inside the panel directory.
 */
class DomainDeployer
{
    private const TIMEOUT_SECONDS = 600;

    private const OUTPUT_LIMIT = 20000;

    public function request(Domain $domain, ?string $requestedBy, ActivityLogger $activity): void
    {
        $domain->update([
            'deploy_requested_at' => now(),
            'deploy_requested_by' => $requestedBy,
            'deploy_status' => 'queued',
        ]);

        $activity->log(
            'domain.deploy.request',
            "Queued deploy for {$domain->domain}",
            ['command' => $domain->deploy_command],
            subject: $domain,
            actor: $requestedBy,
        );
    }

    public function runRequested(): int
    {
        $domains = Domain::query()
            ->whereNotNull('deploy_requested_at')
            ->oldest('id')
            ->get();

        foreach ($domains as $domain) {
            $this->run($domain);
        }

        return $domains->count();
    }

    public function run(Domain $domain): void
    {
        $requestedBy = $domain->deploy_requested_by;
        $command = trim((string) $domain->deploy_command);

        $domain->update([
            'deploy_requested_at' => null,
            'deploy_requested_by' => null,
            'deploy_started_at' => now(),
            'deploy_finished_at' => null,
            'deploy_status' => 'running',
            'deploy_output' => null,
            'deploy_exit_code' => null,
            'deploy_duration_ms' => null,
        ]);

        $started = microtime(true);
        $error = null;
        $exitCode = null;
        $output = '';

        if ($command === '') {
            $error = 'No deploy command is configured for this domain.';
        } elseif (($root = $domain->resolvedAppRoot()) === null) {
            $error = 'The application root is not set or is outside the allowed directories.';
        } elseif (! is_dir($root)) {
            $error = "The application root does not exist: {$root}";
        } else {
            $process = Process::fromShellCommandline($command, $root, null, null, self::TIMEOUT_SECONDS);

            try {
                $process->run();
                $exitCode = $process->getExitCode();
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
            }

            $output = trim($process->getOutput()."\n".$process->getErrorOutput());
        }

        if ($error !== null) {
            $output = trim($error."\n".$output);
        }

        $status = $exitCode === 0 && $error === null ? 'success' : 'failed';

        $domain->update([
            'deploy_finished_at' => now(),
            'deploy_status' => $status,
            'deploy_exit_code' => $exitCode,
            'deploy_output' => Str::limit($output, self::OUTPUT_LIMIT),
            'deploy_duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        app(ActivityLogger::class)->log(
            'domain.deploy',
            "Deploy {$status} for {$domain->domain}",
            ['status' => $status, 'exit_code' => $exitCode],
            subject: $domain,
            actor: $requestedBy,
        );
    }
}
