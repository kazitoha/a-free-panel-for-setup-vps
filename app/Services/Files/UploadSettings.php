<?php

namespace App\Services\Files;

use App\Models\Setting;
use Throwable;

/**
 * The File Manager upload limit, stored in the settings table so admins can
 * change it from the panel without editing .env or redeploying.
 */
class UploadSettings
{
    public const KEY = 'panel.file_manager_upload_max_mb';

    private const BYTES_PER_MEGABYTE = 1024 * 1024;

    public function __construct(private ?int $serverMaxMegabytesOverride = null) {}

    public function configuredMegabytes(): int
    {
        try {
            $stored = Setting::query()->where('key', self::KEY)->first()?->value;
        } catch (Throwable) {
            return $this->defaultMegabytes();
        }

        if (is_numeric($stored)) {
            return max(1, (int) $stored);
        }

        return $this->defaultMegabytes();
    }

    public function maxMegabytes(): int
    {
        return $this->configuredMegabytes();
    }

    public function maxKilobytes(): int
    {
        return $this->maxMegabytes() * 1024;
    }

    public function saveMegabytes(int $megabytes): void
    {
        $megabytes = max(1, $megabytes);

        Setting::query()->updateOrCreate(
            ['key' => self::KEY],
            ['value' => (string) $megabytes],
        );

        $this->applyLivewireLimit();
    }

    /**
     * Keep Livewire's temporary upload rule in sync with the configured limit,
     * otherwise files are rejected before the File Manager ever sees them.
     */
    public function applyLivewireLimit(): void
    {
        config()->set('livewire.temporary_file_upload.rules', [
            'required',
            'file',
            'max:'.$this->maxKilobytes(),
        ]);
    }

    /**
     * Largest upload the PHP process accepts, in whole megabytes. Returns 0
     * when PHP does not report a usable limit.
     */
    public function serverMaxMegabytes(): int
    {
        if ($this->serverMaxMegabytesOverride !== null) {
            return max(0, $this->serverMaxMegabytesOverride);
        }

        $limits = [];

        foreach (['upload_max_filesize', 'post_max_size'] as $directive) {
            $bytes = self::bytes((string) ini_get($directive));

            if ($bytes !== null) {
                $limits[] = $bytes;
            }
        }

        if ($limits === []) {
            return 0;
        }

        // Leave a little room for the multipart envelope in post_max_size.
        $bytes = max(1, min($limits) - self::BYTES_PER_MEGABYTE);

        return max(1, (int) floor($bytes / self::BYTES_PER_MEGABYTE));
    }

    private function defaultMegabytes(): int
    {
        $kilobytes = (int) config('panel.file_manager_upload_max_kb', 51200);

        return max(1, (int) floor($kilobytes / 1024));
    }

    private static function bytes(string $value): ?int
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $number = (float) $value;

        if ($number <= 0) {
            return null;
        }

        return match (strtolower(substr($value, -1))) {
            'g' => (int) ($number * 1024 ** 3),
            'm' => (int) ($number * 1024 ** 2),
            'k' => (int) ($number * 1024),
            default => (int) $number,
        };
    }
}
