<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ExploresDatabaseTables;
use App\Filament\Pages\Concerns\ManagesDatabaseInstances;
use App\Filament\Pages\Concerns\ManagesDatabaseUsers;
use App\Services\Databases\DatabaseManager;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Livewire\Attributes\Url;
use UnitEnum;

class ManageDatabases extends Page implements HasTable
{
    use ExploresDatabaseTables, InteractsWithTable {
        ExploresDatabaseTables::table insteadof InteractsWithTable;
    }
    use ManagesDatabaseInstances;
    use ManagesDatabaseUsers;

    /**
     * @var list<string>
     */
    private const TABS = ['manage', 'health', 'browse'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Databases';

    protected static ?string $title = 'Databases';

    protected static ?string $slug = 'databases';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.manage-databases';

    #[Url(as: 'tab')]
    public string $tab = 'manage';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'manage';
        }
    }

    public function available(): bool
    {
        return app(DatabaseManager::class)->available();
    }

    public function phpMyAdminUrl(): string
    {
        return route('admin.phpmyadmin.signon');
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
        }
    }

    private function ensureAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
    }
}
