<?php

namespace App\Services\Operations;

use App\Models\ServiceAction;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class ServiceActionRunner
{
    /**
     * @var list<string>
     */
    public const SERVICES = [
        'caddy', 'php8.4-fpm', 'mysql', 'mariadb', 'postgresql', 'redis-server',
        'pdns', 'docker', 'fail2ban', 'nginx', 'supervisor',
    ];

    /**
     * @var list<string>
     */
    public const ACTIONS = ['reload', 'restart'];

    public function __construct(
        private ServiceAgent $agent,
        private ActivityLogger $activity,
    ) {}

    public static function isAllowedUnit(string $unit): bool
    {
        if (in_array($unit, self::SERVICES, true)) {
            return true;
        }

        return preg_match('/^php\d+\.\d+-fpm$/', $unit) === 1;
    }

    public function request(string $unit, string $action, string $requestedBy): ServiceAction
    {
        if (! self::isAllowedUnit($unit)) {
            throw new RuntimeException('That service is not in the control allowlist.');
        }

        if (! in_array($action, self::ACTIONS, true)) {
            throw new RuntimeException('Unsupported service action.');
        }

        $pending = ServiceAction::query()
            ->where('service', $unit)
            ->whereIn('status', [ServiceAction::STATUS_REQUESTED, ServiceAction::STATUS_RUNNING])
            ->exists();

        if ($pending) {
            throw new RuntimeException('An action for '.$unit.' is already queued or running.');
        }

        $row = ServiceAction::query()->create([
            'service' => $unit,
            'action' => $action,
            'status' => ServiceAction::STATUS_REQUESTED,
            'requested_by' => $requestedBy,
        ]);

        $this->activity->log(
            'service.request',
            ucfirst($action).' queued for '.$unit,
            ['service' => $unit, 'action' => $action],
            subject: $row,
            actor: $requestedBy,
        );

        return $row;
    }

    /**
     * Execute queued service actions. Only the CLI scheduler may call this.
     *
     * @return array{processed: int, failed: int}
     */
    public function runPending(): array
    {
        $processed = 0;
        $failed = 0;

        $pending = ServiceAction::query()
            ->where('status', ServiceAction::STATUS_REQUESTED)
            ->oldest('id')
            ->limit(10)
            ->get();

        foreach ($pending as $row) {
            $row->update(['status' => ServiceAction::STATUS_RUNNING]);
            $processed++;

            try {
                $result = $row->action === 'reload'
                    ? $this->agent->reload($row->service)
                    : $this->agent->restart($row->service);

                $message = trim((string) ($result['message'] ?? 'Done'))
                    .(trim((string) ($result['output'] ?? '')) !== '' ? ': '.trim((string) $result['output']) : '');

                $row->update([
                    'status' => ServiceAction::STATUS_SUCCESS,
                    'message' => $message,
                    'completed_at' => now(),
                ]);

                Cache::forget('server.services');

                $this->activity->log(
                    'service.run',
                    ucfirst($row->action).' '.$row->service.' succeeded',
                    ['service' => $row->service, 'action' => $row->action, 'status' => 'success'],
                    subject: $row,
                    actor: $row->requested_by,
                );
            } catch (Throwable $exception) {
                $failed++;

                $row->update([
                    'status' => ServiceAction::STATUS_FAILED,
                    'message' => $exception->getMessage(),
                    'completed_at' => now(),
                ]);

                $this->activity->log(
                    'service.run',
                    ucfirst($row->action).' '.$row->service.' failed',
                    ['service' => $row->service, 'action' => $row->action, 'status' => 'failed', 'error' => $exception->getMessage()],
                    subject: $row,
                    actor: $row->requested_by,
                );
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }
}
