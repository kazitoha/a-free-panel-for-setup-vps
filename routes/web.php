<?php

use App\Http\Controllers\GoogleDriveOAuthController;
use App\Http\Controllers\LocalBackupDownloadController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::view('/privacy-policy', 'legal.privacy-policy')->name('legal.privacy');
Route::view('/terms-of-service', 'legal.terms-of-service')->name('legal.terms');

Route::middleware('auth')
    ->prefix('admin/backups/google')
    ->name('google-drive.')
    ->controller(GoogleDriveOAuthController::class)
    ->group(function (): void {
        Route::get('/connect', 'redirect')->name('connect');
        Route::get('/callback', 'callback')->name('callback');
    });

Route::get('/admin/backups/local/{backup}/download', LocalBackupDownloadController::class)
    ->name('admin.local-backups.download');
