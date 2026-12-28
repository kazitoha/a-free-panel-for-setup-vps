<?php

use App\Http\Controllers\ConnectPeerController;
use Illuminate\Support\Facades\Route;

Route::prefix('connect')
    ->middleware('throttle:60,1')
    ->name('api.connect.')
    ->group(function (): void {
        Route::post('handshake', [ConnectPeerController::class, 'handshake'])->name('handshake');
        Route::post('approve', [ConnectPeerController::class, 'approve'])->name('approve');
        Route::post('state', [ConnectPeerController::class, 'state'])->name('state');
        Route::post('sync', [ConnectPeerController::class, 'sync'])->name('sync');
        Route::post('retry', [ConnectPeerController::class, 'retry'])->name('retry');
        Route::post('disconnect', [ConnectPeerController::class, 'disconnect'])->name('disconnect');
    });
