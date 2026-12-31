<?php

namespace App\Services\Security;

use App\Models\Setting;
use App\Rules\ValidIpOrCidr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class PanelSecurity
{
    public const KEY_ALLOWED_IPS = 'panel.allowed_ips';

    public const KEY_LOGIN_MAX_ATTEMPTS = 'panel.login_max_attempts';

    public const KEY_LOGIN_DECAY_SECONDS = 'panel.login_decay_seconds';

    public const KEY_LOGIN_LOCKOUT_ATTEMPTS = 'panel.login_lockout_attempts';

    public const KEY_LOGIN_LOCKOUT_MINUTES = 'panel.login_lockout_minutes';

    /**
     * @var list<string>|null
     */
    private ?array $cachedAllowedIps = null;

    /**
     * The stored allowlist. An empty list means the IP restriction is disabled.
     *
     * @return list<string>
     */
    public function allowedIps(): array
    {
        if ($this->cachedAllowedIps !== null) {
            return $this->cachedAllowedIps;
        }

        $stored = $this->stored(self::KEY_ALLOWED_IPS);

        if ($stored === null) {
            return $this->cachedAllowedIps = [];
        }

        return $this->cachedAllowedIps = $this->filterValid(self::entries($stored));
    }

    /**
     * Store the normalized allowlist. Invalid entries are rejected.
     *
     * @return list<string>
     */
    public function saveAllowedIps(string $entries): array
    {
        $invalid = self::invalidEntries($entries);

        if ($invalid !== []) {
            throw new InvalidArgumentException('Invalid IP or CIDR entry: '.implode(', ', $invalid));
        }

        $normalized = self::entries($entries);

        Setting::query()->updateOrCreate(
            ['key' => self::KEY_ALLOWED_IPS],
            ['value' => implode("\n", $normalized)],
        );

        $this->cachedAllowedIps = $normalized;

        return $normalized;
    }

    public function clearAllowedIps(): void
    {
        $this->saveAllowedIps('');
    }

    public function isAllowed(?string $ip): bool
    {
        $allowlist = $this->allowedIps();

        if ($allowlist === []) {
            return true;
        }

        if ($ip === null || $ip === '') {
            return false;
        }

        foreach ($allowlist as $rule) {
            if ($this->ipMatches($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    public function ipMatches(string $ip, string $rule): bool
    {
        $ipBinary = @inet_pton(trim($ip));
        $rule = trim($rule);

        if ($ipBinary === false || $rule === '') {
            return false;
        }

        if (! str_contains($rule, '/')) {
            $ruleBinary = @inet_pton($rule);

            return $ruleBinary !== false && hash_equals($ruleBinary, $ipBinary);
        }

        [$subnet, $prefix] = explode('/', $rule, 2);

        if (! is_numeric($prefix)) {
            return false;
        }

        $subnetBinary = @inet_pton(trim($subnet));

        if ($subnetBinary === false || strlen($subnetBinary) !== strlen($ipBinary)) {
            return false;
        }

        $prefix = (int) $prefix;
        $maxBits = strlen($ipBinary) * 8;

        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($prefix, 8);

        if (substr($ipBinary, 0, $fullBytes) !== substr($subnetBinary, 0, $fullBytes)) {
            return false;
        }

        $remainingBits = $prefix % 8;

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBinary[$fullBytes]) & $mask) === (ord($subnetBinary[$fullBytes]) & $mask);
    }

    public function loginMaxAttempts(): int
    {
        return $this->storedInt(self::KEY_LOGIN_MAX_ATTEMPTS, (int) config('panel.login_max_attempts', 5), 1, 60);
    }

    public function loginDecaySeconds(): int
    {
        return $this->storedInt(self::KEY_LOGIN_DECAY_SECONDS, (int) config('panel.login_decay_seconds', 60), 10, 3600);
    }

    public function loginLockoutAttempts(): int
    {
        return $this->storedInt(self::KEY_LOGIN_LOCKOUT_ATTEMPTS, (int) config('panel.login_lockout_attempts', 10), 2, 100);
    }

    public function loginLockoutMinutes(): int
    {
        return $this->storedInt(self::KEY_LOGIN_LOCKOUT_MINUTES, (int) config('panel.login_lockout_minutes', 15), 1, 1440);
    }

    public function loginLockoutKey(?string $ip = null): string
    {
        return 'panel-login-lockout:'.sha1((string) ($ip ?? request()->ip()));
    }

    public function clearLoginLockout(?string $ip = null): void
    {
        RateLimiter::clear($this->loginLockoutKey($ip));
    }

    /**
     * Normalize raw textarea/CLI input into unique entries. Comments after "#"
     * and comma/space separated values are supported.
     *
     * @return list<string>
     */
    public static function entries(?string $raw): array
    {
        $entries = [];

        foreach (preg_split('/\r?\n/', (string) $raw) ?: [] as $line) {
            $line = trim(Str::before($line, '#'));

            foreach (preg_split('/[\s,]+/', $line) ?: [] as $entry) {
                $entry = trim($entry);

                if ($entry !== '') {
                    $entries[] = $entry;
                }
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * @return list<string>
     */
    public static function invalidEntries(?string $raw): array
    {
        return array_values(array_filter(
            self::entries($raw),
            fn (string $entry): bool => ! ValidIpOrCidr::isValid($entry),
        ));
    }

    /**
     * @param  list<string>  $entries
     * @return list<string>
     */
    private function filterValid(array $entries): array
    {
        return array_values(array_filter($entries, fn (string $entry): bool => ValidIpOrCidr::isValid($entry)));
    }

    private function stored(string $key): ?string
    {
        try {
            $value = Setting::query()->where('key', $key)->first()?->value;
        } catch (Throwable) {
            // The settings table may not exist yet on a half-installed server.
            return null;
        }

        return is_string($value) ? $value : null;
    }

    private function storedInt(string $key, int $default, int $min, int $max): int
    {
        $value = $this->stored($key);

        if (! is_numeric($value)) {
            return max($min, min($max, $default));
        }

        return max($min, min($max, (int) $value));
    }
}
