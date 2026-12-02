<?php

use App\Http\Controllers\GoogleDriveOAuthController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::middleware('auth')
    ->prefix('admin/backups/google')
    ->name('google-drive.')
    ->controller(GoogleDriveOAuthController::class)
    ->group(function (): void {
        Route::get('/connect', 'redirect')->name('connect');
        Route::get('/callback', 'callback')->name('callback');
    });
