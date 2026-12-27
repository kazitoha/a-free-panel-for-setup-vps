<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

class AlertSettings
{
    /**
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        'ssl_warning_days' => 21,
        'ssl_critical_days' => 7,
        'disk_threshold_percent' => 85,
        'cooldown_minutes' => 60,
        'quiet_hours_start' => null,
        'quiet_hours_end' => null,
        'timezone' => 'Asia/Dhaka',
        'maintenance_from' => null,
        'maintenance_to' => null,
        'maintenance_note' => null,
        'heartbeat_enabled' => false,
        'heartbeat_time' => '09:00',
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $default ??= self::DEFAULTS[$key] ?? null;

        return Setting::query()->where('key', $key)->first()?->value ?? $default;
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function put(string $key, mixed $value): void
    {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value === null ? null : (string) $value],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'ssl_warning_days' => self::int('ssl_warning_days'),
            'ssl_critical_days' => self::int('ssl_critical_days'),
            'disk_threshold_percent' => self::int('disk_threshold_percent'),
            'cooldown_minutes' => self::int('cooldown_minutes'),
            'quiet_hours_start' => self::get('quiet_hours_start'),
            'quiet_hours_end' => self::get('quiet_hours_end'),
            'timezone' => (string) self::get('timezone'),
            'maintenance_from' => self::get('maintenance_from'),
            'maintenance_to' => self::get('maintenance_to'),
            'maintenance_note' => (string) (self::get('maintenance_note') ?? ''),
            'heartbeat_enabled' => (bool) self::get('heartbeat_enabled'),
            'heartbeat_time' => (string) self::get('heartbeat_time'),
        ];
    }

    public static function channel(string $type): AlertChannel
    {
        return AlertChannel::query()->firstOrCreate(
            ['type' => $type],
            [
                'name' => ucfirst($type),
                'config' => [],
                'is_active' => false,
            ],
        );
    }

    /**
     * @return array{telegram: AlertChannel, email: AlertChannel, slack: AlertChannel, discord: AlertChannel, webhook: AlertChannel}
     */
    public static function channels(): array
    {
        return [
            'telegram' => self::channel('telegram'),
            'email' => self::channel('email'),
            'slack' => self::channel('slack'),
            'discord' => self::channel('discord'),
            'webhook' => self::channel('webhook'),
        ];
    }

    public static function quietHoursActive(): bool
    {
        $start = self::get('quiet_hours_start');
        $end = self::get('quiet_hours_end');

        if (blank($start) || blank($end) || $start === $end) {
            return false;
        }

        $now = now((string) self::get('timezone'))->format('H:i');

        if ($start < $end) {
            return $now >= $start && $now < $end;
        }

        return $now >= $start || $now < $end;
    }

    /**
     * Whether a planned maintenance window is open right now. Alerts are still
     * recorded as incidents, but nothing is delivered to a channel.
     */
    public static function maintenanceActive(?CarbonInterface $at = null): bool
    {
        [$from, $to] = self::maintenanceWindow();

        if ($from === null || $to === null) {
            return false;
        }

        $at ??= now();

        return $at->betweenIncluded($from, $to);
    }

    /**
     * @return array{0: CarbonInterface|null, 1: CarbonInterface|null}
     */
    public static function maintenanceWindow(): array
    {
        $from = self::get('maintenance_from');
        $to = self::get('maintenance_to');

        if (blank($from) || blank($to)) {
            return [null, null];
        }

        try {
            $from = CarbonImmutable::parse((string) $from, (string) self::get('timezone'));
            $to = CarbonImmutable::parse((string) $to, (string) self::get('timezone'));
        } catch (Throwable) {
            return [null, null];
        }

        return $from->lessThan($to) ? [$from, $to] : [$to, $from];
    }

    public static function maintenanceDescription(): ?string
    {
        [$from, $to] = self::maintenanceWindow();

        if ($from === null || $to === null) {
            return null;
        }

        $note = trim((string) (self::get('maintenance_note') ?? ''));

        return sprintf(
            'Maintenance %s → %s%s',
            $from->format('Y-m-d H:i'),
            $to->format('Y-m-d H:i'),
            $note !== '' ? ' · '.$note : '',
        );
    }

    public static function heartbeatEnabled(): bool
    {
        return (bool) self::get('heartbeat_enabled');
    }

    public static function heartbeatTime(): string
    {
        $time = (string) self::get('heartbeat_time');

        return preg_match('/^\d{2}:\d{2}$/', $time) === 1 ? $time : '09:00';
    }
}
