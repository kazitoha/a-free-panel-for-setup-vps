<?php

namespace App\Services\Security;

use App\Models\FirewallRuleChange;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class FirewallManager
{
    private const CACHE_KEY = 'firewall.snapshot';

    public function __construct(private FirewallAgent $agent) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $snapshot = Cache::get(self::CACHE_KEY);

        return is_array($snapshot) ? $snapshot : $this->emptySnapshot();
    }

    /**
     * @return array<string, mixed>
     */
    public function refreshSnapshot(): array
    {
        if (! $this->agent->available()) {
            return $this->cacheSnapshot([
                ...$this->emptySnapshot(),
                'error' => 'The restricted panel-firewall helper is not installed.',
            ]);
        }

        try {
            $snapshot = $this->agent->status();
            unset($snapshot['ok']);

            return $this->cacheSnapshot([
                ...$snapshot,
                'available' => true,
                'error' => null,
                'updated_at' => now()->toIso8601String(),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return $this->cacheSnapshot([
                ...$this->emptySnapshot(),
                'available' => false,
                'error' => Str::limit($exception->getMessage(), 300),
                'updated_at' => now()->toIso8601String(),
            ]);
        }
    }

    public function requestRule(
        string $operation,
        int $port,
        string $protocol,
        ?string $source,
        string $requestedBy,
    ): FirewallRuleChange {
        if (! in_array($operation, ['allow', 'deny'], true)) {
            throw new InvalidArgumentException('Choose allow or deny.');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Port must be between 1 and 65535.');
        }

        if (! in_array($protocol, ['tcp', 'udp'], true)) {
            throw new InvalidArgumentException('Choose TCP or UDP.');
        }

        if ($source !== null && filter_var($source, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Source must be a single valid IP address.');
        }

        $snapshot = $this->snapshot();

        $this->ensureFirewallReady($snapshot);

        if (in_array($port, $snapshot['ssh_ports'] ?? [], true)) {
            throw new InvalidArgumentException('The active SSH port is protected from changes here.');
        }

        $change = FirewallRuleChange::query()->create([
            'operation' => $operation,
            'port' => $port,
            'protocol' => $protocol,
            'source' => $source,
            'requested_by' => $requestedBy,
            'status' => 'requested',
        ]);

        app(ActivityLogger::class)->log(
            'firewall.request',
            ucfirst($change->operation).' rule queued for port '.$change->port.'/'.$change->protocol.($change->source ? ' from '.$change->source : ''),
            ['port' => $change->port, 'protocol' => $change->protocol, 'source' => $change->source],
            subject: $change,
            actor: $requestedBy,
        );

        return $change;
    }

    public function requestDeletion(string $ruleKey, string $requestedBy): FirewallRuleChange
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $ruleKey)) {
            throw new InvalidArgumentException('Invalid firewall rule selection.');
        }

        $snapshot = $this->snapshot();
        $this->ensureFirewallReady($snapshot);

        $rule = collect($snapshot['rules'] ?? [])->firstWhere('rule_key', $ruleKey);

        if (! is_array($rule)) {
            throw new InvalidArgumentException('That firewall rule is no longer available. Refresh the page.');
        }

        if (! $rule['manageable'] || $rule['protected']) {
            throw new InvalidArgumentException($rule['protected_reason'] ?? 'This rule cannot be changed here.');
        }

        $change = FirewallRuleChange::query()->create([
            'operation' => 'delete',
            'port' => $rule['port'],
            'protocol' => $rule['protocol'],
            'source' => $rule['source'] === 'Anywhere' ? null : $rule['source'],
            'rule_key' => $ruleKey,
            'requested_by' => $requestedBy,
            'status' => 'requested',
        ]);

        app(ActivityLogger::class)->log(
            'firewall.delete_request',
            'Removal queued for the port '.$change->port.'/'.$change->protocol.' rule',
            ['port' => $change->port, 'protocol' => $change->protocol, 'rule_key' => $change->rule_key],
            subject: $change,
            actor: $requestedBy,
        );

        return $change;
    }

    public function processRequested(): int
    {
        $lock = Cache::lock('firewall-rule-changes-runner', 600);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $pending = FirewallRuleChange::query()
                ->where('status', 'requested')
                ->oldest('id')
                ->get();

            foreach ($pending as $change) {
                $change->update(['status' => 'running']);

                try {
                    $this->agent->apply($this->payload($change));

                    $change->update([
                        'status' => 'success',
                        'message' => 'Firewall rule updated.',
                        'completed_at' => now(),
                    ]);

                    app(ActivityLogger::class)->log(
                        'firewall.apply',
                        'Applied the firewall change for port '.$change->port.'/'.$change->protocol,
                        ['port' => $change->port, 'protocol' => $change->protocol, 'operation' => $change->operation],
                        subject: $change,
                    );
                } catch (Throwable $exception) {
                    report($exception);

                    $change->update([
                        'status' => 'failed',
                        'message' => Str::limit($exception->getMessage(), 500),
                        'completed_at' => now(),
                    ]);

                    app(ActivityLogger::class)->log(
                        'firewall.apply',
                        'Failed to apply the firewall change for port '.$change->port.'/'.$change->protocol,
                        ['port' => $change->port, 'protocol' => $change->protocol, 'error' => $exception->getMessage()],
                        subject: $change,
                    );
                }
            }

            return $pending->count();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(FirewallRuleChange $change): array
    {
        if ($change->operation === 'delete') {
            return [
                'operation' => 'delete',
                'rule_key' => $change->rule_key,
            ];
        }

        return [
            'operation' => $change->operation,
            'port' => $change->port,
            'protocol' => $change->protocol,
            'source' => $change->source,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function ensureFirewallReady(array $snapshot): void
    {
        if (! ($snapshot['available'] ?? false)) {
            throw new InvalidArgumentException(
                $snapshot['error'] ?? 'Firewall status is not available yet. Try again after the next scheduler check.',
            );
        }

        if (! ($snapshot['active'] ?? false)) {
            throw new InvalidArgumentException('UFW is inactive. No changes were queued.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySnapshot(): array
    {
        return [
            'available' => false,
            'active' => false,
            'default_incoming' => null,
            'default_outgoing' => null,
            'ssh_ports' => [],
            'rules' => [],
            'fail2ban_rules' => 0,
            'unmanaged_rules' => 0,
            'listeners' => [],
            'error' => 'Waiting for the first scheduled firewall check.',
            'updated_at' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function cacheSnapshot(array $snapshot): array
    {
        Cache::put(self::CACHE_KEY, $snapshot, now()->addMinutes(2));

        return $snapshot;
    }
}
