<?php

namespace App\Services\Files;

use App\Models\Setting;
use Throwable;

/**
 * Configurable guardrails for the File manager terminal. Values live in the
 * settings table (editable on Security > Access & throttling) with config/env
 * defaults so a fresh install works without any extra setup.
 */
class TerminalSettings
{
    public const KEY_TIMEOUT_SECONDS = 'terminal.timeout_seconds';

    public const KEY_MAX_CONCURRENCY = 'terminal.max_concurrency';

    public function timeoutSeconds(): int
    {
        return $this->clampInt(
            self::KEY_TIMEOUT_SECONDS,
            (int) config('panel.terminal_timeout_seconds', TerminalService::TIMEOUT_SECONDS),
            5,
            1800,
        );
    }

    public function maxConcurrency(): int
    {
        return $this->clampInt(
            self::KEY_MAX_CONCURRENCY,
            (int) config('panel.terminal_max_concurrency', 2),
            1,
            10,
        );
    }

    public function save(?int $timeoutSeconds, ?int $maxConcurrency): void
    {
        Setting::query()->updateOrCreate(
            ['key' => self::KEY_TIMEOUT_SECONDS],
            ['value' => (string) max(5, min(1800, $timeoutSeconds ?? $this->timeoutSeconds()))],
        );

        Setting::query()->updateOrCreate(
            ['key' => self::KEY_MAX_CONCURRENCY],
            ['value' => (string) max(1, min(10, $maxConcurrency ?? $this->maxConcurrency()))],
        );
    }

    private function clampInt(string $key, int $default, int $min, int $max): int
    {
        try {
            $value = Setting::query()->where('key', $key)->first()?->value;
        } catch (Throwable) {
            $value = null;
        }

        if (! is_numeric($value)) {
            return max($min, min($max, $default));
        }

        return max($min, min($max, (int) $value));
    }
}
