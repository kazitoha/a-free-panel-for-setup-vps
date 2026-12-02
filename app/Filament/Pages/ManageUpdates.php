<?php

namespace App\Filament\Pages;

use App\Models\PackageUpdate;
use App\Services\PackageUpdates;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

class ManageUpdates extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Package updates';

    protected static ?string $title = 'Package updates';

    protected static ?string $slug = 'updates';

    protected string $view = 'filament.pages.manage-updates';

    /**
     * Queue an upgrade for one package. The scheduler (CLI) runs it within
     * a minute through the restricted agent; the browser never shells out.
     */
    public function requestUpgrade(string $package): void
    {
        if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
            Notification::make()->title("Invalid package name: {$package}")->danger()->send();

            return;
        }

        $pending = PackageUpdate::query()
            ->whereIn('status', ['requested', 'running'])
            ->where('package', $package)
            ->exists();

        if ($pending) {
            Notification::make()->title("{$package} is already queued")->warning()->send();

            return;
        }

        PackageUpdate::create([
            'package' => $package,
            'requested_by' => auth()->user()?->email ?? 'unknown',
            'status' => 'requested',
        ]);

        Notification::make()
            ->title("Upgrade of {$package} queued")
            ->body('The server scheduler runs it within a minute. Check the history below for the result.')
            ->success()
            ->send();
    }

    /**
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function upgradablePackages(): array
    {
        return app(PackageUpdates::class)->upgradable();
    }

    public function lastCheckedAt(): ?string
    {
        return app(PackageUpdates::class)->lastCheckedAt()?->timezone(config('app.timezone'))->format('H:i');
    }

    public function agentAvailable(): bool
    {
        return app(PackageUpdates::class)->agentAvailable();
    }

    /**
     * @return Collection<int, PackageUpdate>
     */
    public function recentUpdates(): Collection
    {
        return PackageUpdate::query()->latest()->limit(20)->get();
    }
}
