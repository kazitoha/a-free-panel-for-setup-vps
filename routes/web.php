<?php

use App\Http\Controllers\GoogleDriveOAuthController;
use App\Http\Controllers\LocalBackupDownloadController;
use App\Http\Controllers\PhpMyAdminSignonController;
use App\Http\Controllers\TerminalOutputController;
use App\Http\Middleware\EnforcePanelIpAllowlist;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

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

Route::get('/admin/files/terminal/{terminalCommand}/output', TerminalOutputController::class)
    ->middleware(EnforcePanelIpAllowlist::class)
    ->name('admin.terminal-output');

Route::get('/admin/phpmyadmin/signon', PhpMyAdminSignonController::class)
    ->middleware([EnforcePanelIpAllowlist::class, Authenticate::class])
    ->name('admin.phpmyadmin.signon');

Route::get('/admin/phpmyadmin/logout', [PhpMyAdminSignonController::class, 'logout'])
    ->middleware(EnforcePanelIpAllowlist::class)
    ->name('admin.phpmyadmin.logout');
