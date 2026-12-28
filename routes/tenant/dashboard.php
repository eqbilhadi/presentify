<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Dashboard\ApprovalsDashboardController;
use App\Http\Controllers\Tenant\Dashboard\IntegrityFraudDashboardController;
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
    });
