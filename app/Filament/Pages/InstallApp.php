<?php

namespace App\Filament\Pages;

use App\Models\AppInstall;
use App\Services\Domains\AppInstaller;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use UnitEnum;

class InstallApp extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static string|UnitEnum|null $navigationGroup = 'Sites';

    protected static ?string $navigationLabel = 'Install app';

    protected static ?string $title = 'Install app';

    protected static ?string $slug = 'install-app';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.install-app';

    public string $template = 'wordpress';

    public string $domain = '';

    public string $phpVersion = '8.4';

    public int $nodePort = 3000;

    public bool $createDatabase = true;

    public bool $createDns = true;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /**
     * @return Collection<int, AppInstall>
     */
    public function recentInstalls()
    {
        return AppInstall::query()->latest('id')->limit(15)->get();
    }

    public function install(AppInstaller $installer): void
    {
        $this->validate([
            'template' => ['required', 'string', 'in:'.implode(',', array_keys(AppInstall::TEMPLATES))],
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/'],
            'phpVersion' => ['required', 'string', 'max:10'],
            'nodePort' => ['nullable', 'integer', 'min:1024', 'max:65535'],
            'createDatabase' => ['required', 'boolean'],
            'createDns' => ['required', 'boolean'],
        ]);

        try {
            $installer->request($this->template, $this->domain, [
                'php_version' => $this->phpVersion,
                'node_port' => $this->nodePort,
                'create_database' => $this->createDatabase && in_array($this->template, ['laravel', 'wordpress'], true),
                'create_dns' => $this->createDns,
            ], (int) auth()->id());

            $this->domain = '';

            Notification::make()
                ->title('App install queued')
                ->body('The scheduler installs the app, creates the domain and Caddy block within a minute.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not queue the install')->body($exception->getMessage())->danger()->send();
        }
    }
}
