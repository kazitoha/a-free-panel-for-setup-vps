<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Services\Operations\SystemSchedule;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class SystemSchedules extends Page
{
    use InteractsWithPanelTabs;

    private const TABS = ['cron', 'timers', 'root'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'System schedules';

    protected static ?string $title = 'System schedules';

    protected static ?string $slug = 'system-schedules';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.system-schedules';

    public function mount(): void
    {
        $this->initializePanelTab('cron');
    }

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    /**
     * @return array{
     *     cron: list<array{source: string, user: string, schedule: string, command: string, raw: string}>,
     *     timers: list<array{unit: string, activates: string, next: ?string, last: ?string}>,
     *     root_crontab: string,
     *     helper: bool,
     *     generated_at: ?string
     * }
     */
    public function snapshot(): array
    {
        return app(SystemSchedule::class)->snapshot();
    }
}
