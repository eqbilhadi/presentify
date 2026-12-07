<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Kiosk\KioskDisplayController;
use App\Http\Controllers\Tenant\Kiosk\KioskManagementController;
use App\Http\Controllers\Tenant\Kiosk\KioskQrController;
use Illuminate\Support\Facades\Route;

Route::prefix('kiosk')
    ->name('tenant.kiosk.')
    ->group(function (): void {
        Route::middleware(['auth', 'verified', 'permission:kiosk.manage'])
            ->group(function (): void {
                Route::get('/', [KioskManagementController::class, 'index'])
                    ->name('index');
                Route::post('/devices', [KioskManagementController::class, 'store'])
                    ->name('devices.store');
                Route::patch('/devices/{kioskDevice}', [KioskManagementController::class, 'update'])
                    ->name('devices.update');
                Route::post('/devices/{kioskDevice}/pairing-code', [KioskManagementController::class, 'generatePairingCode'])
                    ->name('devices.pairing-code');
                Route::post('/devices/{kioskDevice}/revoke', [KioskManagementController::class, 'revoke'])
                    ->name('devices.revoke');
            });

        Route::get('/pair', [KioskDisplayController::class, 'pair'])
            ->name('pair');
        Route::post('/pair', [KioskDisplayController::class, 'claim'])
            ->name('pair.claim');
        Route::post('/unpair', [KioskDisplayController::class, 'unpair'])
            ->name('unpair');

        Route::get('/display', [KioskDisplayController::class, 'display'])
            ->middleware('kiosk.token:kiosk.qr.display')
            ->name('display');
        Route::get('/qr-token', KioskQrController::class)
            ->middleware('kiosk.token:kiosk.qr.display')
            ->name('qr-token');
        Route::post('/scan', [KioskDisplayController::class, 'scan'])
            ->middleware('kiosk.token:kiosk.scan')
            ->name('scan');
    });
