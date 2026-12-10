<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use App\Models\Incident;
use App\Models\Site;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class AlertService
{
    public function __construct(
        private TelegramSender $telegram,
        private EmailSender $email,
    ) {}

    /**
     * Evaluate the result of a single site check and raise/resolve incidents.
     *
     * @param  array{code:int, ms:int, error:?string, ssl:?Carbon}  $result
     */
    public function siteChecked(Site $site, ?bool $wasUp, array $result): void
    {
        $isUp = $result['code'] >= 200 && $result['code'] < 400;
        $key = "site:{$site->getKey()}:down";

        if (! $isUp) {
            $this->raise(
                key: $key,
                type: 'site_down',
                severity: 'critical',
                title: "Site down: {$site->name}",
                body: sprintf(
                    '%s returned %s at %s (%d ms).%s',
                    $site->url,
                    $result['code'] ?: 'no response',
                    now()->format('Y-m-d H:i:s'),
                    $result['ms'],
                    $result['error'] ? ' Error: '.$result['error'] : '',
                ),
                site: $site,
            );
        } elseif ($wasUp !== true || Incident::query()->open()->where('key', $key)->exists()) {
            $this->resolve(
                key: $key,
                title: "Site recovered: {$site->name}",
                body: sprintf(
                    '%s is responding again (HTTP %d, %d ms) at %s.',
                    $site->url,
                    $result['code'],
                    $result['ms'],
                    now()->format('Y-m-d H:i:s'),
                ),
            );
        }

        if ($result['ssl'] instanceof Carbon) {
            $this->sslChecked($site, $result['ssl']);
        }
    }

    public function sslChecked(Site $site, Carbon $expiresAt): void
    {
        $days = (int) now()->diffInDays($expiresAt, false);
        $warningDays = AlertSettings::int('ssl_warning_days');
        $criticalDays = AlertSettings::int('ssl_critical_days');
        $key = "site:{$site->getKey()}:ssl";

        $severity = match (true) {
            $days <= $criticalDays => 'critical',
            $days <= $warningDays => 'warning',
            default => null,
        };

        if ($severity === null) {
            $this->resolve(
                key: $key,
                title: "SSL renewed: {$site->name}",
                body: sprintf(
                    'Certificate for %s is now valid for %d days (expires %s).',
                    $site->url,
                    $days,
                    $expiresAt->toDateString(),
                ),
            );

            return;
        }

        $this->raise(
            key: $key,
            type: 'site_ssl',
            severity: $severity,
            title: "SSL expiring: {$site->name}",
            body: sprintf(
                'Certificate for %s expires %s (%d days left).',
                $site->url,
                $expiresAt->toDateString(),
                $days,
            ),
            site: $site,
        );
    }

    /**
     * Evaluate a server snapshot (disk and systemd services).
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function serverChecked(array $snapshot): void
    {
        $diskPercent = (float) data_get($snapshot, 'disk.percent', 0);
        $threshold = AlertSettings::int('disk_threshold_percent');

        if ($diskPercent >= $threshold) {
            $this->raise(
                key: 'server:disk',
                type: 'disk',
                severity: $diskPercent >= 90 ? 'critical' : 'warning',
                title: 'Disk usage high',
                body: sprintf('Disk / is %.1f%% full (threshold %d%%).', $diskPercent, $threshold),
            );
        } else {
            $this->resolve(
                key: 'server:disk',
                title: 'Disk usage back to normal',
                body: sprintf('Disk / is %.1f%% full (threshold %d%%).', $diskPercent, $threshold),
            );
        }

        foreach ((array) data_get($snapshot, 'services', []) as $name => $state) {
            $key = "server:service:{$name}";

            if ($state === 'active') {
                $this->resolve(
                    key: $key,
                    title: "Service recovered: {$name}",
                    body: "systemd reports {$name} is active again.",
                );

                continue;
            }

            $this->raise(
                key: $key,
                type: 'service',
                severity: 'critical',
                title: "Service down: {$name}",
                body: "systemd reports {$name} as '{$state}' at ".now()->format('Y-m-d H:i:s').'.',
            );
        }
    }

    /**
     * Open (or refresh) an incident and notify channels when due.
     */
    public function raise(
        string $key,
        string $type,
        string $severity,
        string $title,
        string $body,
        ?Site $site = null,
    ): ?Incident {
        if ($site && $site->notifications_enabled === false) {
            return Incident::query()->open()->where('key', $key)->first();
        }

        $incident = Incident::query()->open()->where('key', $key)->first();

        $created = false;
        $severityChanged = false;

        if (! $incident) {
            $incident = Incident::create([
                'site_id' => $site?->getKey(),
                'key' => $key,
                'type' => $type,
                'severity' => $severity,
                'title' => $title,
                'body' => $body,
                'started_at' => now(),
            ]);

            $created = true;
        } else {
            $severityChanged = $incident->severity !== $severity;

            $incident->update([
                'severity' => $severity,
                'title' => $title,
                'body' => $body,
            ]);
        }

        $cooldown = AlertSettings::int('cooldown_minutes');

        $due = $created
            || $severityChanged
            || $incident->last_notified_at === null
            || $incident->last_notified_at->lte(now()->subMinutes($cooldown));

        if (! $due) {
            return $incident;
        }

        $sent = $this->dispatch($severity, $title, $body);

        if ($sent > 0) {
            $incident->update([
                'last_notified_at' => now(),
                'notifications' => $incident->notifications + 1,
            ]);
        }

        return $incident;
    }

    /**
     * Resolve an open incident and send a recovery notice.
     */
    public function resolve(string $key, string $title, string $body): void
    {
        $incident = Incident::query()->open()->with('site')->where('key', $key)->first();

        if (! $incident) {
            return;
        }

        $incident->update(['resolved_at' => now()]);

        if ($incident->site && $incident->site->notifications_enabled === false) {
            return;
        }

        $this->dispatch('info', $title, $body);
    }

    /**
     * Deliver a notification to every active channel.
     *
     * @return int Number of channels that accepted the message.
     */
    public function dispatch(string $severity, string $title, string $body, bool $force = false): int
    {
        if (! $force && $severity !== 'critical' && AlertSettings::quietHoursActive()) {
            Log::info('Alert suppressed by quiet hours', ['title' => $title]);

            return 0;
        }

        $sent = 0;

        foreach (AlertChannel::query()->where('is_active', true)->get() as $channel) {
            try {
                $delivered = match ($channel->type) {
                    'telegram' => $this->telegram->send($channel, $title, $body),
                    'email' => $this->email->send($channel, $title, $body),
                    default => false,
                };
            } catch (Throwable $e) {
                Log::warning('Alert delivery failed', [
                    'channel' => $channel->type,
                    'title' => $title,
                    'error' => $e->getMessage(),
                ]);

                $delivered = false;
            }

            if ($delivered) {
                $channel->update(['last_sent_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    public function sendTest(): int
    {
        return $this->dispatch(
            severity: 'info',
            title: 'VPS Panel test alert',
            body: 'If you can read this, alerting is configured correctly. Sent at '.now()->format('Y-m-d H:i:s').'.',
            force: true,
        );
    }
}
