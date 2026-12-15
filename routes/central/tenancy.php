<?php

declare(strict_types=1);

use App\Http\Controllers\Central\AiQuotaController;
use App\Http\Controllers\Central\TenantController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('tenants')
    ->name('central.tenants.')
    ->group(function (): void {
        Route::get('/', [TenantController::class, 'index'])
            ->middleware('permission:tenants.view')
            ->name('index');

        Route::post('/', [TenantController::class, 'store'])
            ->middleware('permission:tenants.create')
            ->name('store');

        Route::put('/{tenant}', [TenantController::class, 'update'])
            ->middleware('permission:tenants.update')
            ->name('update');

        Route::patch('/{tenant}/toggle-status', [TenantController::class, 'toggleStatus'])
            ->middleware('permission:tenants.update')
            ->name('toggle-status');

        Route::post('/{tenant}/users', [TenantController::class, 'attachUser'])
            ->middleware('permission:tenants.update')
            ->name('users.attach');

        Route::delete('/{tenant}/users/{user}', [TenantController::class, 'detachUser'])
            ->middleware('permission:tenants.update')
            ->name('users.detach');

        Route::post('/{tenant}/impersonate', [TenantController::class, 'impersonate'])
            ->middleware('permission:tenants.manage')
            ->name('impersonate');

        Route::delete('/{tenant}', [TenantController::class, 'destroy'])
            ->middleware('permission:tenants.delete')
            ->name('destroy');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('ai-quotas')
    ->name('central.ai-quotas.')
    ->group(function (): void {
        Route::get('/', [AiQuotaController::class, 'index'])
            ->middleware('permission:tenants.view')
            ->name('index');

        Route::patch('/{tenant}', [AiQuotaController::class, 'update'])
            ->middleware('permission:tenants.update')
            ->name('update');
    });
