<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Widgets\HeartbeatStatus;
use App\Filament\Widgets\NeedsAttention;
use App\Filament\Widgets\SecurityHealthScore;
use App\Filament\Widgets\ServerStats;
use App\Filament\Widgets\SiteResponseTrend;
use App\Filament\Widgets\SitesOverview;
use App\Http\Middleware\EnforcePanelIpAllowlist;
use App\Http\Middleware\TrackPanelSession;
use App\Services\Support\PanelGlobalSearchProvider;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandName('VPS Panel')
            ->brandLogo(fn (): View => view('filament.brand-logo'))
            ->brandLogoHeight('2.25rem')
            ->favicon(asset('favicon.svg'))
            ->defaultThemeMode(ThemeMode::Light)
            ->sidebarWidth('14.5rem')
            ->maxContentWidth(Width::Full)
            ->simplePageMaxContentWidth(Width::Small)
            ->login(Login::class)
            ->profile()
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->recoverable()
                    ->brandName('VPS Panel'),
            ])
            ->colors([
                'primary' => [
                    50 => '#ecf8ee',
                    100 => '#d5f0da',
                    200 => '#ade1b7',
                    300 => '#7dcd8d',
                    400 => '#45b55d',
                    500 => '#1a8a2f',
                    600 => '#20a53a',
                    700 => '#1b8631',
                    800 => '#176c29',
                    900 => '#145723',
                    950 => '#092c12',
                ],
            ])
            ->navigationGroups([
                NavigationGroup::make('Sites')
                    ->collapsible(),
                NavigationGroup::make('Monitoring')
                    ->collapsible(),
                NavigationGroup::make('Security')
                    ->collapsible()
                    ->collapsed(),
                NavigationGroup::make('Server')
                    ->collapsible()
                    ->collapsed(),
                NavigationGroup::make('Maintenance')
                    ->collapsible()
                    ->collapsed(),
                NavigationGroup::make('Settings')
                    ->collapsible()
                    ->collapsed(),
            ])
            ->globalSearch(PanelGlobalSearchProvider::class)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->spa(hasPrefetching: true)
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                NeedsAttention::class,
                ServerStats::class,
                SecurityHealthScore::class,
                SitesOverview::class,
                SiteResponseTrend::class,
                HeartbeatStatus::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                EnforcePanelIpAllowlist::class,
                TrackPanelSession::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): View => view('filament.topbar.background-jobs'),
            )
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): View => view('filament.topbar.theme-toggle'),
            )
            ->renderHook(
                PanelsRenderHook::SIMPLE_LAYOUT_END,
                fn (): View => view('filament.simple-theme-toggle'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): View => view('filament.sidebar-active-group'),
            );
    }
}
