<?php

use App\Http\Controllers\Api\V1\PanelApiController;
use App\Http\Controllers\ConnectPeerController;
use App\Http\Controllers\DeployWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('deploy/{domain:domain}/{token}', DeployWebhookController::class)
    ->middleware('throttle:30,1')
    ->name('api.deploy.webhook');

Route::prefix('v1')
    ->name('api.v1.')
    ->group(function (): void {
        Route::middleware(['api.token:status.read', 'throttle:60,1'])->get('status', [PanelApiController::class, 'status'])->name('status');
        Route::middleware(['api.token:domains.read', 'throttle:60,1'])->get('domains', [PanelApiController::class, 'domains'])->name('domains.index');
        Route::middleware(['api.token:domains.read', 'throttle:60,1'])->get('domains/{domain:domain}', [PanelApiController::class, 'showDomain'])->name('domains.show');
        Route::middleware(['api.token:deploy.write', 'throttle:30,1'])->post('domains/{domain:domain}/deploy', [PanelApiController::class, 'deploy'])->name('domains.deploy');
        Route::middleware(['api.token:dns.read', 'throttle:60,1'])->get('domains/{domain:domain}/dns', [PanelApiController::class, 'dnsRecords'])->name('domains.dns.index');
        Route::middleware(['api.token:dns.write', 'throttle:60,1'])->post('domains/{domain:domain}/dns', [PanelApiController::class, 'dnsStore'])->name('domains.dns.store');
        Route::middleware(['api.token:dns.write', 'throttle:60,1'])->delete('domains/{domain:domain}/dns', [PanelApiController::class, 'dnsDestroy'])->name('domains.dns.destroy');
        Route::middleware(['api.token:domains.read', 'throttle:60,1'])->get('domains/{domain:domain}/ssl', [PanelApiController::class, 'ssl'])->name('domains.ssl');
        Route::middleware(['api.token:backup.write', 'throttle:30,1'])->post('domains/{domain:domain}/backup', [PanelApiController::class, 'backup'])->name('domains.backup');
        Route::middleware(['api.token:databases.read', 'throttle:60,1'])->get('databases', [PanelApiController::class, 'databases'])->name('databases.index');
        Route::middleware(['api.token:databases.write', 'throttle:30,1'])->post('databases', [PanelApiController::class, 'storeDatabase'])->name('databases.store');
    });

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
