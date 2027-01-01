<?php

namespace App\Filament\Pages;

use App\Models\PanelSession;
use App\Models\User;
use App\Services\Security\ActiveSessions as ActiveSessionsService;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use UnitEnum;

class ActiveSessions extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|UnitEnum|null $navigationGroup = 'Security';

    protected static ?string $navigationLabel = 'Active sessions';

    protected static ?string $title = 'Active sessions & two-factor authentication';

    protected static ?string $slug = 'sessions';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.active-sessions';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * @return Collection<int, PanelSession>
     */
    public function sessions(): Collection
    {
        return PanelSession::query()
            ->with('user')
            ->orderByDesc('last_activity')
            ->limit(100)
            ->get();
    }

    public function revokeSession(int $sessionId): void
    {
        $session = PanelSession::query()->find($sessionId);

        if ($session === null) {
            return;
        }

        $isCurrent = $session->isCurrent();

        app(ActiveSessionsService::class)->revoke($session);

        app(ActivityLogger::class)->log(
            'auth.session_revoke',
            'Signed out a device'.($isCurrent ? ' (current session)' : ''),
            ['user_id' => $session->user_id, 'ip_address' => $session->ip_address],
        );

        if ($isCurrent) {
            auth()->logout();
            session()->invalidate();
            session()->regenerateToken();

            $this->redirect(route('filament.admin.auth.login'));

            return;
        }

        Notification::make()
            ->title('Device signed out')
            ->success()
            ->send();
    }

    public function logoutOtherDevices(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        $count = app(ActiveSessionsService::class)->revokeOthersFor($user);

        app(ActivityLogger::class)->log(
            'auth.session_revoke',
            "Signed out {$count} other session(s)",
            ['count' => $count],
        );

        Notification::make()
            ->title($count === 0 ? 'No other sessions' : "Signed out {$count} other device(s)")
            ->success()
            ->send();
    }

    public function logoutAllOtherSessions(): void
    {
        $count = app(ActiveSessionsService::class)->revokeAllExceptCurrent();

        app(ActivityLogger::class)->log(
            'auth.session_revoke',
            "Signed out every other session on all accounts ({$count})",
            ['count' => $count],
        );

        Notification::make()
            ->title($count === 0 ? 'No other sessions' : "Signed out {$count} session(s)")
            ->success()
            ->send();
    }

    public function twoFactorStatus(): array
    {
        $admins = User::query()->where('role', User::ROLE_ADMIN)->orderBy('name')->get();

        return [
            'enabled' => $admins->filter(fn (User $user): bool => $user->hasTwoFactorEnabled())->count(),
            'total' => $admins->count(),
            'profile_url' => rescue(fn (): string => route('filament.admin.auth.profile'), '', false),
        ];
    }

    public function lastSeen(PanelSession $session): string
    {
        try {
            return $session->last_activity?->diffForHumans() ?? 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
