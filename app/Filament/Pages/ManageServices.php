<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\ServiceAction;
use App\Services\Monitoring\ServerStats;
use App\Services\Operations\ServiceActionRunner;
use App\Services\Operations\ServiceAgent;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use UnitEnum;

class ManageServices extends Page
{
    use InteractsWithPanelTabs;

    private const TABS = ['services', 'history'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Services';

    protected static ?string $title = 'Services';

    protected static ?string $slug = 'services';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.manage-services';

    public function mount(): void
    {
        $this->initializePanelTab('services');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, string>
     */
    public function services(): array
    {
        $snapshot = app(ServerStats::class)->snapshot();

        return is_array($snapshot['services'] ?? null) ? $snapshot['services'] : [];
    }

    public function agentAvailable(): bool
    {
        return app(ServiceAgent::class)->available();
    }

    /**
     * @return Collection<int, ServiceAction>
     */
    public function recentActions(): Collection
    {
        return ServiceAction::query()->latest('id')->limit(15)->get();
    }

    public function requestAction(string $service, string $action, ServiceActionRunner $runner): void
    {
        try {
            $runner->request($service, $action, (string) (auth()->user()?->email ?? 'panel'));

            Notification::make()
                ->title(ucfirst($action).' queued for '.$service)
                ->body('The scheduler runs it through panel-service within a minute.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not queue the action')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }
}
