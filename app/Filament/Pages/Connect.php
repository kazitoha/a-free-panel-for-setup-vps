<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Filament\Pages\Concerns\ManagesConnectPairing;
use App\Filament\Pages\Concerns\PresentsConnectStatus;
use App\Services\Connect\ConnectInviteManager;
use App\Services\Connect\ConnectManager;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class Connect extends Page
{
    use InteractsWithPanelTabs;
    use ManagesConnectPairing;
    use PresentsConnectStatus;

    private const TABS = ['pairing', 'activity'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Connect';

    protected static ?string $title = 'Connect servers';

    protected static ?string $slug = 'connect';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.connect';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(ConnectManager $connect, ConnectInviteManager $invites): void
    {
        $this->initializePanelTab('pairing');

        $this->seedSelections($connect);

        $active = $invites->active();

        if ($active !== null) {
            $this->inviteExpiresAt = $active->expires_at?->toDateTimeString();
        }
    }

    private function ensureAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
    }
}
