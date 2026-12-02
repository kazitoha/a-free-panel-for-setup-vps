<?php

namespace App\Services\Alerting;

use App\Models\AlertChannel;
use App\Models\Setting;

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
     * @return array{telegram: AlertChannel, email: AlertChannel}
     */
    public static function channels(): array
    {
        return [
            'telegram' => self::channel('telegram'),
            'email' => self::channel('email'),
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
}
