<?php

namespace App\Services\Monitoring;

use App\Models\Incident;
use App\Models\Site;
use App\Services\Alerting\AlertService;
use App\Services\Alerting\AlertSettings;
use App\Services\Operations\PackageUpdates;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class Heartbeat
{
    public const LAST_SEEN_KEY = 'heartbeat_last_seen_at';

    public const LAST_SENT_KEY = 'heartbeat_last_sent_at';

    public function __construct(private AlertService $alerts) {}

    public function staleAfterMinutes(): int
    {
        return max(5, (int) config('panel.heartbeat_stale_after_minutes', 15));
    }

    /**
     * @return array{
     *     enabled: bool,
     *     time: string,
     *     last_seen_at: CarbonInterface|null,
     *     last_sent_at: CarbonInterface|null,
     *     gap_minutes: int|null,
     *     stale: bool,
     *     stale_after_minutes: int,
     *     next_due_at: CarbonInterface|null
     * }
     */
    public function snapshot(): array
    {
        $lastSeen = $this->parse(AlertSettings::get(self::LAST_SEEN_KEY));
        $lastSent = $this->parse(AlertSettings::get(self::LAST_SENT_KEY));
        $gap = $lastSeen === null ? null : (int) $lastSeen->diffInMinutes(now());
        $staleAfter = $this->staleAfterMinutes();

        return [
            'enabled' => AlertSettings::heartbeatEnabled(),
            'time' => AlertSettings::heartbeatTime(),
            'last_seen_at' => $lastSeen,
            'last_sent_at' => $lastSent,
            'gap_minutes' => $gap,
            'stale' => $gap !== null && $gap > $staleAfter,
            'stale_after_minutes' => $staleAfter,
            'next_due_at' => $this->nextDueAt($lastSent),
        ];
    }

    /**
     * Record the scheduler tick, report a gap in monitoring, and send the
     * daily "panel is alive" summary when it is due.
     *
     * @return array{stale_alerted: bool, heartbeat_sent: bool}
     */
    public function run(bool $forceHeartbeat = false, ?CarbonInterface $at = null): array
    {
        $at ??= now();
        $lastSeen = $this->parse(AlertSettings::get(self::LAST_SEEN_KEY));
        $staleAfter = $this->staleAfterMinutes();
        $wasStale = $lastSeen !== null && $lastSeen->diffInMinutes($at) > $staleAfter;

        AlertSettings::put(self::LAST_SEEN_KEY, $at->toIso8601String());

        if ($wasStale) {
            $this->alerts->raise(
                key: 'panel:scheduler',
                type: 'service',
                severity: 'critical',
                title: 'Monitoring was offline',
                body: sprintf(
                    'The panel scheduler did not run between %s and %s (%d minutes). Site checks and alerts were paused.',
                    $lastSeen?->format('Y-m-d H:i'),
                    $at->format('Y-m-d H:i'),
                    $lastSeen?->diffInMinutes($at) ?? 0,
                ),
            );
        } else {
            $this->alerts->resolve(
                key: 'panel:scheduler',
                title: 'Monitoring resumed',
                body: 'The panel scheduler is running again.',
            );
        }

        $heartbeatSent = false;

        if ($forceHeartbeat || $this->dailyHeartbeatDue($at)) {
            $this->alerts->dispatch('info', 'Panel is alive', $this->summary(), force: true);
            AlertSettings::put(self::LAST_SENT_KEY, $at->toIso8601String());
            $heartbeatSent = true;
        }

        return [
            'stale_alerted' => $wasStale,
            'heartbeat_sent' => $heartbeatSent,
        ];
    }

    public function summary(): string
    {
        $sites = Site::query()->where('is_active', true)->get();
        $down = $sites->reject(fn (Site $site): bool => $site->isUp())->pluck('name')->all();
        $open = Incident::query()->open()->count();
        $disk = (float) data_get(app(ServerStats::class)->snapshot(), 'disk.percent', 0);
        $pending = (int) app(PackageUpdates::class)->pendingCount();

        $snapshot = $this->snapshot();

        return implode("\n", [
            'Scheduler is running. Last check '.($snapshot['last_seen_at']?->format('Y-m-d H:i') ?? 'just now').'.',
            'Sites: '.($sites->count() - count($down)).' up, '.count($down).' down'
                .($down !== [] ? ' ('.implode(', ', array_slice($down, 0, 5)).')' : '').'.',
            'Open incidents: '.$open.'.',
            'Disk /: '.number_format($disk, 1).'%.',
            'Package updates available: '.$pending.'.',
            'Site checks run every minute; this message is sent once a day so you know the panel is alive.',
        ]);
    }

    public function nextDueAt(?CarbonInterface $lastSent = null): ?CarbonInterface
    {
        if (! AlertSettings::heartbeatEnabled()) {
            return null;
        }

        $timezone = (string) AlertSettings::get('timezone');
        [$hour, $minute] = array_map('intval', explode(':', AlertSettings::heartbeatTime()));
        $now = now($timezone);
        $scheduled = $now->copy()->setTime($hour, $minute);

        if ($lastSent !== null && $lastSent->copy()->timezone($timezone)->isSameDay($scheduled)) {
            return $scheduled->addDay();
        }

        return $now->lt($scheduled) ? $scheduled : $scheduled->addDay();
    }

    private function dailyHeartbeatDue(CarbonInterface $at): bool
    {
        if (! AlertSettings::heartbeatEnabled()) {
            return false;
        }

        $timezone = (string) AlertSettings::get('timezone');
        [$hour, $minute] = array_map('intval', explode(':', AlertSettings::heartbeatTime()));
        $scheduled = $at->copy()->timezone($timezone)->setTime($hour, $minute);

        if ($at->copy()->timezone($timezone)->lt($scheduled)) {
            return false;
        }

        $lastSent = $this->parse(AlertSettings::get(self::LAST_SENT_KEY));

        return $lastSent === null
            || $lastSent->copy()->timezone($timezone)->lt($scheduled);
    }

    private function parse(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, (string) AlertSettings::get('timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
