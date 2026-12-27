<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use App\Models\AlertDelivery;
use App\Models\Incident;
use App\Models\Site;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AlertService
{
    public function __construct(
        private TelegramSender $telegram,
        private EmailSender $email,
        private SlackSender $slack,
        private DiscordSender $discord,
        private WebhookSender $webhook,
    ) {}

    /**
     * Evaluate the result of a single site check and raise/resolve incidents.
     *
     * @param  array{code:int, ms:int, error:?string, ssl:?Carbon, ok?:bool}  $result
     */
    public function siteChecked(Site $site, ?bool $wasUp, array $result): void
    {
        $isUp = $result['ok'] ?? ($result['code'] >= 200 && $result['code'] < 400);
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

        if ($isUp) {
            $this->responseTimeChecked($site, (int) $result['ms'], $result['code']);
        }

        if ($result['ssl'] instanceof Carbon) {
            $this->sslChecked($site, $result['ssl']);
        }
    }

    /**
     * Raise a warning when a responding site is slower than its own threshold.
     */
    public function responseTimeChecked(Site $site, int $ms, int $code): void
    {
        $threshold = $site->response_threshold_ms;
        $key = "site:{$site->getKey()}:slow";

        if ($threshold === null || $threshold <= 0) {
            return;
        }

        if ($ms > $threshold) {
            $this->raise(
                key: $key,
                type: 'site_slow',
                severity: 'warning',
                title: "Site slow: {$site->name}",
                body: sprintf(
                    '%s responded with HTTP %d in %d ms at %s (threshold %d ms).',
                    $site->url,
                    $code,
                    $ms,
                    now()->format('Y-m-d H:i:s'),
                    $threshold,
                ),
                site: $site,
            );

            return;
        }

        $this->resolve(
            key: $key,
            title: "Site speed normal: {$site->name}",
            body: sprintf('%s is responding in %d ms (threshold %d ms).', $site->url, $ms, $threshold),
        );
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

        $sent = $this->dispatch($severity, $title, $body, incidentId: $incident->getKey());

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
     * Deliver a notification to every active channel and record one delivery
     * row per channel so failures can be retried and inspected in the panel.
     *
     * @return int Number of channels that accepted the message immediately.
     */
    public function dispatch(
        string $severity,
        string $title,
        string $body,
        bool $force = false,
        ?int $incidentId = null,
    ): int {
        $suppression = $force ? null : $this->suppressionReason($severity);

        if ($suppression !== null) {
            Log::info('Alert suppressed by '.$suppression, ['title' => $title]);

            $this->recordSuppressed($severity, $title, $body, $suppression, $incidentId);

            return 0;
        }

        $sent = 0;

        foreach (AlertChannel::query()->where('is_active', true)->get() as $channel) {
            $delivery = AlertDelivery::query()->create([
                'alert_channel_id' => $channel->getKey(),
                'incident_id' => $incidentId,
                'channel_type' => $channel->type,
                'severity' => $severity,
                'title' => $title,
                'body' => $body,
                'status' => AlertDelivery::STATUS_PENDING,
            ]);

            if ($this->deliver($delivery, $channel)) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Retry failed deliveries whose backoff has elapsed.
     *
     * @return array{sent: int, failed: int}
     */
    public function retryDue(int $limit = 50): array
    {
        $sent = 0;
        $failed = 0;

        AlertDelivery::query()
            ->dueForRetry()
            ->oldest('id')
            ->limit($limit)
            ->get()
            ->each(function (AlertDelivery $delivery) use (&$sent, &$failed): void {
                $channel = $delivery->channel;

                if ($channel === null || ! $channel->is_active) {
                    $delivery->update([
                        'status' => AlertDelivery::STATUS_FAILED,
                        'attempts' => AlertDelivery::MAX_ATTEMPTS,
                        'error' => 'The alert channel is no longer active.',
                        'next_attempt_at' => null,
                    ]);

                    $failed++;

                    return;
                }

                if ($this->deliver($delivery, $channel)) {
                    $sent++;
                } else {
                    $failed++;
                }
            });

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * Try one delivery and persist the outcome.
     */
    private function deliver(AlertDelivery $delivery, AlertChannel $channel): bool
    {
        try {
            $delivered = match ($channel->type) {
                'telegram' => $this->telegram->send($channel, $delivery->title, $delivery->body),
                'email' => $this->email->send($channel, $delivery->title, $delivery->body),
                'slack' => $this->slack->send($channel, $delivery->title, $delivery->body),
                'discord' => $this->discord->send($channel, $delivery->title, $delivery->body),
                'webhook' => $this->webhook->send($channel, $delivery->title, $delivery->body),
                default => false,
            };

            if ($delivered) {
                $delivery->update([
                    'status' => AlertDelivery::STATUS_SENT,
                    'attempts' => $delivery->attempts + 1,
                    'error' => null,
                    'sent_at' => now(),
                    'next_attempt_at' => null,
                ]);

                $channel->update(['last_sent_at' => now()]);

                return true;
            }

            $this->recordFailure($delivery, 'The channel rejected the message (check its configuration).');

            return false;
        } catch (Throwable $exception) {
            Log::warning('Alert delivery failed', [
                'channel' => $channel->type,
                'title' => $delivery->title,
                'error' => $exception->getMessage(),
            ]);

            $this->recordFailure($delivery, Str::limit($exception->getMessage(), 500));

            return false;
        }
    }

    private function recordFailure(AlertDelivery $delivery, string $error): void
    {
        $attempts = $delivery->attempts + 1;
        $willRetry = $attempts < AlertDelivery::MAX_ATTEMPTS;

        $delivery->update([
            'status' => AlertDelivery::STATUS_FAILED,
            'attempts' => $attempts,
            'error' => $error,
            'next_attempt_at' => $willRetry ? now()->addSeconds(AlertDelivery::backoffSeconds($attempts)) : null,
        ]);
    }

    private function recordSuppressed(
        string $severity,
        string $title,
        string $body,
        string $reason,
        ?int $incidentId,
    ): void {
        foreach (AlertChannel::query()->where('is_active', true)->get() as $channel) {
            AlertDelivery::query()->create([
                'alert_channel_id' => $channel->getKey(),
                'incident_id' => $incidentId,
                'channel_type' => $channel->type,
                'severity' => $severity,
                'title' => $title,
                'body' => $body,
                'status' => AlertDelivery::STATUS_SUPPRESSED,
                'attempts' => 0,
                'error' => 'Muted by '.$reason.'.',
            ]);
        }
    }

    private function suppressionReason(string $severity): ?string
    {
        if (AlertSettings::maintenanceActive()) {
            return 'the maintenance window';
        }

        if ($severity !== 'critical' && AlertSettings::quietHoursActive()) {
            return 'quiet hours';
        }

        return null;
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
