<?php

namespace App\Services\Operations;

use App\Models\ScheduledTask;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

class ScheduledTaskRunner
{
    private const TIMEOUT_SECONDS = 300;

    private const OUTPUT_LIMIT = 20000;

    public function run(ScheduledTask $task): void
    {
        $lock = Cache::lock("scheduled-task:{$task->getKey()}", self::TIMEOUT_SECONDS + 60);

        if (! $lock->get()) {
            return;
        }

        $started = microtime(true);
        $error = null;
        $exitCode = null;

        $task->update([
            'last_run_at' => now(),
            'last_status' => 'running',
            'last_output' => null,
            'last_exit_code' => null,
        ]);

        try {
            $process = Process::fromShellCommandline(
                $task->command,
                base_path(),
                null,
                null,
                self::TIMEOUT_SECONDS,
            );

            try {
                $process->run();
                $exitCode = $process->getExitCode();
            } catch (Throwable $exception) {
                $error = $exception->getMessage();
            }

            $output = trim($process->getOutput()."\n".$process->getErrorOutput());

            if ($error !== null) {
                $output = trim($error."\n".$output);
            }

            $task->update([
                'last_finished_at' => now(),
                'last_status' => $exitCode === 0 ? 'success' : 'failed',
                'last_exit_code' => $exitCode,
                'last_output' => Str::limit($output, self::OUTPUT_LIMIT),
                'last_duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'run_count' => $task->run_count + 1,
            ]);
        } finally {
            $lock->release();
        }
    }

    public function runRequested(): int
    {
        $tasks = ScheduledTask::query()
            ->whereNotNull('requested_at')
            ->oldest('id')
            ->get();

        foreach ($tasks as $task) {
            $requestedBy = $task->requested_by;

            $task->update(['requested_at' => null, 'requested_by' => null]);

            $this->run($task);

            $task->refresh();

            app(ActivityLogger::class)->log(
                'task.run',
                'Ran scheduled task '.$task->name,
                ['status' => $task->last_status, 'exit_code' => $task->last_exit_code],
                subject: $task,
                actor: $requestedBy,
            );
        }

        return $tasks->count();
    }
}
