<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\ComponentInstall;
use App\Services\Operations\ServerSetup;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use UnitEnum;

class Setup extends Page
{
    use InteractsWithPanelTabs;

    private const TABS = ['components', 'history'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Setup';

    protected static ?string $title = 'Server setup';

    protected static ?string $slug = 'setup';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.setup';

    public string $mailHostname = '';

    public string $mailDomain = '';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(ServerSetup $setup): void
    {
        $this->initializePanelTab('components');

        $this->mailHostname = $setup->defaultMailHostname();
        $this->mailDomain = $this->defaultMailDomain($this->mailHostname);
        $setup->markOnboardingComplete();
    }

    public static function getNavigationBadge(): ?string
    {
        $missing = count(app(ServerSetup::class)->missing());

        return $missing > 0 ? (string) $missing : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /**
     * @return list<array{component: string, label: string, description: string, installed: bool, installable: bool, pending: ?string, last_status: ?string}>
     */
    public function components(): array
    {
        return app(ServerSetup::class)->statuses();
    }

    public function agentAvailable(): bool
    {
        return app(ServerSetup::class)->agentAvailable();
    }

    /**
     * @return Collection<int, ComponentInstall>
     */
    public function recentInstalls(): Collection
    {
        return ComponentInstall::query()->latest('id')->limit(15)->get();
    }

    public function install(string $component, ServerSetup $setup): void
    {
        $this->ensureAdmin();

        if (! $setup->agentAvailable()) {
            Notification::make()
                ->title('Component installer helper is missing')
                ->body('Run sudo panel-deploy (or deploy/install.sh) once on the server to restore /usr/local/bin/panel-setup and /usr/local/lib/panel/panel-install.sh, then try again.')
                ->danger()
                ->send();

            return;
        }

        try {
            $setup->request($component, (string) (auth()->user()?->email ?? 'panel'));
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not queue the install')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Install queued')
            ->body('The scheduler runs it within a minute. Progress appears in the recent installs list below.')
            ->success()
            ->send();
    }

    public function installMailu(ServerSetup $setup): void
    {
        $this->ensureAdmin();

        $this->validate([
            'mailHostname' => ['required', 'string', 'max:253'],
            'mailDomain' => ['nullable', 'string', 'max:253'],
        ]);

        if (! $setup->agentAvailable()) {
            Notification::make()
                ->title('Component installer helper is missing')
                ->body('Run sudo panel-deploy (or deploy/install.sh) once on the server to restore /usr/local/bin/panel-setup and /usr/local/lib/panel/panel-install.sh, then try again.')
                ->danger()
                ->send();

            return;
        }

        try {
            $setup->request('mailu', (string) (auth()->user()?->email ?? 'panel'), [
                'mail_hostname' => $this->mailHostname,
                'mail_domain' => $this->mailDomain,
            ]);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not queue Mailu')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Mailu install queued')
            ->body('Point the mail hostname, MX and SPF/DKIM/DMARC records at this server. The scheduler starts the install within a minute.')
            ->success()
            ->send();
    }

    private function ensureAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
    }

    private function defaultMailDomain(string $hostname): string
    {
        $host = strtolower(trim($hostname));

        if (str_starts_with($host, 'mail.')) {
            return substr($host, 5);
        }

        return $host;
    }
}
