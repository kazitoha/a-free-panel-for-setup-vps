<?php

namespace App\Services\Domains;

use App\Models\Domain;
use App\Models\DomainDeploy;
use App\Services\Alerting\AlertService;
use App\Services\Support\ActivityLogger;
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

        $history = DomainDeploy::query()->create([
            'domain_id' => $domain->getKey(),
            'requested_by' => $requestedBy,
            'command' => $command !== '' ? $command : null,
            'status' => 'running',
            'started_at' => now(),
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
            $env = [
                // www-data usually does not own the git checkout; trust only this root.
                'GIT_CONFIG_COUNT' => '1',
                'GIT_CONFIG_KEY_0' => 'safe.directory',
                'GIT_CONFIG_VALUE_0' => $root,
            ];

            $process = Process::fromShellCommandline($command, $root, $env, null, self::TIMEOUT_SECONDS);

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

        $output = $this->appendPermissionHint($output);
        $status = $exitCode === 0 && $error === null ? 'success' : 'failed';
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $limitedOutput = Str::limit($output, self::OUTPUT_LIMIT);
        $finishedAt = now();

        $domain->update([
            'deploy_finished_at' => $finishedAt,
            'deploy_status' => $status,
            'deploy_exit_code' => $exitCode,
            'deploy_output' => $limitedOutput,
            'deploy_duration_ms' => $durationMs,
        ]);

        $history->update([
            'status' => $status,
            'exit_code' => $exitCode,
            'output' => $limitedOutput,
            'duration_ms' => $durationMs,
            'finished_at' => $finishedAt,
        ]);

        app(ActivityLogger::class)->log(
            'domain.deploy',
            "Deploy {$status} for {$domain->domain}",
            ['status' => $status, 'exit_code' => $exitCode, 'duration_ms' => $durationMs],
            subject: $domain,
            actor: $requestedBy,
        );

        $this->notify($domain, $status, $exitCode, $limitedOutput, $durationMs);
    }

    private function appendPermissionHint(string $output): string
    {
        if ($output === '') {
            return $output;
        }

        $hasPermissionProblem = str_contains($output, 'Permission denied')
            || str_contains($output, 'dubious ownership')
            || str_contains($output, 'not a git repository');

        if (! $hasPermissionProblem || str_contains($output, 'www-data')) {
            return $output;
        }

        return trim($output."\n\nHint: the deploy command runs as www-data inside the application root. "
            .'Fix ownership or permissions on the server (for example chown -R www-data:www-data <app_root>) '
            .'or run the deploy through a script that www-data can execute.');
    }

    private function notify(Domain $domain, string $status, ?int $exitCode, string $output, int $durationMs): void
    {
        $key = 'domain:deploy:'.$domain->getKey();
        $alerts = app(AlertService::class);

        if ($status === 'success') {
            $alerts->resolve(
                key: $key,
                title: 'Deploy succeeded: '.$domain->domain,
                body: sprintf('Deploy finished in %.1fs.', $durationMs / 1000),
            );

            return;
        }

        $alerts->raise(
            key: $key,
            type: 'deploy',
            severity: 'critical',
            title: 'Deploy failed: '.$domain->domain,
            body: sprintf(
                'Deploy failed with exit code %s after %.1fs at %s.%s',
                $exitCode === null ? 'unknown' : (string) $exitCode,
                $durationMs / 1000,
                now()->format('Y-m-d H:i:s'),
                $output !== '' ? ' Output: '.Str::limit($output, 1500) : '',
            ),
        );
    }
}
