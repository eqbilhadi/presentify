<?php

declare(strict_types=1);

use App\Http\Controllers\Central\Dashboard\AiAnalyticsDashboardController;
use App\Http\Controllers\Central\Dashboard\SecurityAuditDashboardController;
use App\Http\Controllers\Central\Dashboard\SystemHealthDashboardController;
use App\Http\Controllers\Central\Dashboard\TenantOperationsDashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('dashboard')
    ->name('central.dashboard.')
    ->group(function (): void {
        Route::get('/tenants', TenantOperationsDashboardController::class)
            ->middleware('permission:tenants.view')
            ->name('tenants');

        Route::get('/ai-analytics', AiAnalyticsDashboardController::class)
            ->middleware('permission:dashboard.ai.view')
            ->name('ai-analytics');

        Route::get('/security-audit', SecurityAuditDashboardController::class)
            ->middleware('permission:system.audit.view')
            ->name('security-audit');

        Route::get('/system-health', SystemHealthDashboardController::class)
            ->middleware('permission:system.audit.view')
            ->name('system-health');
    });
