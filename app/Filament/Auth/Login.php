<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Services\Security\ActiveSessions;
use App\Services\Security\PanelSecurity;
use App\Services\Support\ActivityLogger;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Support\Facades\RateLimiter;

class Login extends BaseLogin
{
    /**
     * A successful sign-in resets both the short window and the long lockout,
     * so a user who mistyped a few times is not punished afterwards.
     */
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        if ($response !== null) {
            $this->clearRateLimiter('authenticate');
            app(PanelSecurity::class)->clearLoginLockout();

            $user = auth()->user();

            if ($user instanceof User) {
                app(ActiveSessions::class)->touch($user);
            }
        }

        return $response;
    }

    /**
     * Filament applies a 5-per-minute limit by default. The panel adds a
     * configurable longer lockout per IP so repeated failures cannot keep
     * probing forever after the short window resets.
     */
    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null): void
    {
        $security = app(PanelSecurity::class);
        $method = $method ?? 'authenticate';

        try {
            parent::rateLimit(
                $security->loginMaxAttempts(),
                $security->loginDecaySeconds(),
                $method,
                $component,
            );
        } catch (TooManyRequestsException $exception) {
            $this->logThrottle($exception->secondsUntilAvailable);

            throw $exception;
        }

        $key = $security->loginLockoutKey();

        if (RateLimiter::tooManyAttempts($key, $security->loginLockoutAttempts())) {
            $seconds = RateLimiter::availableIn($key);

            $this->logThrottle($seconds);

            throw new TooManyRequestsException(
                static::class,
                $method,
                (string) request()->ip(),
                $seconds,
            );
        }

        RateLimiter::hit($key, $security->loginLockoutMinutes() * 60);
    }

    private function logThrottle(int $seconds): void
    {
        $email = trim((string) ($this->data['email'] ?? ''));

        app(ActivityLogger::class)->log(
            'auth.login_throttled',
            'Sign-in blocked for '.($email !== '' ? $email : 'an unknown account'),
            ['email' => $email !== '' ? $email : null, 'retry_after_seconds' => $seconds],
            actor: $email !== '' ? $email : 'guest',
        );
    }
}
