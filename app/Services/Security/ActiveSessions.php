<?php

namespace App\Services\Security;

use App\Models\PanelSession;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps a lightweight list of signed-in devices for the panel, independent of
 * the session driver, and lets an admin sign devices out. Revoked sessions are
 * blocked by the TrackPanelSession middleware through a cache marker, so the
 * sign-out works even when sessions live in files, cookies or Redis.
 */
class ActiveSessions
{
    public const REVOKED_PREFIX = 'panel.session.revoked:';

    public function touch(?User $user = null): void
    {
        $sessionId = $this->sessionId();

        if ($sessionId === '' || $user === null) {
            return;
        }

        if ($this->isRevoked($sessionId)) {
            return;
        }

        try {
            PanelSession::query()->updateOrCreate(
                ['session_id' => $sessionId],
                [
                    'user_id' => $user->getKey(),
                    'ip_address' => request()->ip(),
                    'user_agent' => Str::limit((string) request()->userAgent(), 500, ''),
                    'last_activity' => now(),
                ],
            );
        } catch (Throwable) {
            // The table may be missing during an upgrade before migrations run.
        }
    }

    public function forgetCurrent(): void
    {
        $sessionId = $this->sessionId();

        if ($sessionId === '') {
            return;
        }

        try {
            PanelSession::query()->where('session_id', $sessionId)->delete();
        } catch (Throwable) {
            // Ignore during install / before migrations.
        }
    }

    public function isRevoked(string $sessionId): bool
    {
        if ($sessionId === '') {
            return false;
        }

        try {
            return Cache::has(self::REVOKED_PREFIX.$sessionId);
        } catch (Throwable) {
            return false;
        }
    }

    public function revoke(PanelSession $session): void
    {
        try {
            Cache::put(self::REVOKED_PREFIX.$session->session_id, true, now()->addDays(2));
        } catch (Throwable) {
            // Best effort; the session storage is still deleted below.
        }

        $this->destroyStoredSession($session->session_id);
        $session->delete();
    }

    public function revokeOthersFor(User $user, ?string $exceptSessionId = null): int
    {
        $exceptSessionId ??= $this->sessionId();

        $sessions = PanelSession::query()
            ->where('user_id', $user->getKey())
            ->when($exceptSessionId !== '', fn ($query) => $query->where('session_id', '!=', $exceptSessionId))
            ->get();

        foreach ($sessions as $session) {
            $this->revoke($session);
        }

        return $sessions->count();
    }

    public function revokeAllExceptCurrent(): int
    {
        $current = $this->sessionId();

        $sessions = PanelSession::query()
            ->when($current !== '', fn ($query) => $query->where('session_id', '!=', $current))
            ->get();

        foreach ($sessions as $session) {
            $this->revoke($session);
        }

        return $sessions->count();
    }

    public function destroyStoredSession(string $sessionId): void
    {
        if ($sessionId === '') {
            return;
        }

        try {
            $driver = config('session.driver');

            if ($driver === 'database') {
                $table = (string) config('session.table', 'sessions');

                if (Schema::hasTable($table)) {
                    DB::table($table)->where('id', $sessionId)->delete();
                }
            }

            if ($driver === 'file') {
                $path = rtrim((string) config('session.files', storage_path('framework/sessions')), '/').'/'.$sessionId;

                if (is_file($path)) {
                    @unlink($path);
                }
            }
        } catch (Throwable) {
            // A cache marker still blocks the session on its next request.
        }
    }

    private function sessionId(): string
    {
        try {
            return (string) session()->getId();
        } catch (Throwable) {
            return '';
        }
    }
}
