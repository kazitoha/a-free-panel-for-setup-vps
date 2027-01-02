<?php

use App\Http\Controllers\DomainBackupDownloadController;
use App\Http\Controllers\GoogleDriveOAuthController;
use App\Http\Controllers\LocalBackupDownloadController;
use App\Http\Controllers\PhpMyAdminSignonController;
use App\Http\Controllers\TerminalOutputController;
use App\Http\Middleware\EnforcePanelIpAllowlist;
use App\Models\Incident;
use App\Models\Site;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::get('/status', function () {
    $sites = Site::query()
        ->where('is_active', true)
        ->orderBy('sort_order')
        ->orderBy('name')
        ->get(['id', 'name', 'last_check_ok', 'last_checked_at']);

    $incidents = Incident::query()
        ->open()
        ->latest('started_at')
        ->limit(20)
        ->get(['id', 'title', 'severity', 'started_at']);

    return response()
        ->view('status', [
            'sites' => $sites,
            'incidents' => $incidents,
            'checkedAt' => $sites->max('last_checked_at'),
        ])
        ->header('Cache-Control', 'no-store');
})->name('status');

Route::view('/privacy-policy', 'legal.privacy-policy')->name('legal.privacy');
Route::view('/terms-of-service', 'legal.terms-of-service')->name('legal.terms');

Route::middleware([EnforcePanelIpAllowlist::class, 'auth'])
    ->prefix('admin/backups/google')
    ->name('google-drive.')
    ->controller(GoogleDriveOAuthController::class)
    ->group(function (): void {
        Route::get('/connect', 'redirect')->name('connect');
        Route::get('/callback', 'callback')->name('callback');
    });

Route::get('/admin/backups/local/{backup}/download', LocalBackupDownloadController::class)
    ->middleware(EnforcePanelIpAllowlist::class)
    ->name('admin.local-backups.download');

Route::get('/admin/domain-backups/{backup}/download', DomainBackupDownloadController::class)
    ->middleware([EnforcePanelIpAllowlist::class, Authenticate::class])
    ->name('admin.domain-backups.download');

Route::get('/admin/files/terminal/{terminalCommand}/output', TerminalOutputController::class)
    ->middleware(EnforcePanelIpAllowlist::class)
    ->name('admin.terminal-output');

Route::get('/admin/phpmyadmin/signon', PhpMyAdminSignonController::class)
    ->middleware([EnforcePanelIpAllowlist::class, Authenticate::class])
    ->name('admin.phpmyadmin.signon');

Route::get('/admin/phpmyadmin/logout', [PhpMyAdminSignonController::class, 'logout'])
    ->middleware(EnforcePanelIpAllowlist::class)
    ->name('admin.phpmyadmin.logout');
