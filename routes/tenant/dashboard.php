<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Dashboard\ApprovalsDashboardController;
use App\Http\Controllers\Tenant\Dashboard\IntegrityFraudDashboardController;
use App\Http\Controllers\Tenant\Dashboard\KioskOfflineDashboardController;
use App\Http\Controllers\Tenant\Dashboard\UnitAnalyticsDashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('dashboard')
    ->name('tenant.dashboard.')
    ->group(function (): void {
        Route::get('/approvals', ApprovalsDashboardController::class)
            ->middleware('permission:dashboard.approvals.view')
            ->name('approvals');

        Route::get('/integrity-fraud', IntegrityFraudDashboardController::class)
            ->middleware('permission:dashboard.fraud.view')
            ->name('integrity-fraud');

        Route::get('/kiosk-offline', KioskOfflineDashboardController::class)
            ->middleware('permission:dashboard.kiosk.view')
            ->name('kiosk-offline');

        Route::get('/unit-analytics', UnitAnalyticsDashboardController::class)
            ->middleware('permission:dashboard.unit-analytics.view')
            ->name('unit-analytics');
    });
