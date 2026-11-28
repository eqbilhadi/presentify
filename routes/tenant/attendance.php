<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Attendance\PolicyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('policies')
    ->name('tenant.policies.')
    ->group(function (): void {
        Route::get('/', [PolicyController::class, 'index'])
            ->middleware('permission:policies.view')
            ->name('index');
        Route::post('/', [PolicyController::class, 'store'])
            ->middleware('permission:policies.create')
            ->name('store');
        Route::put('/{policy}', [PolicyController::class, 'update'])
            ->middleware('permission:policies.update')
            ->name('update');
        Route::patch('/{policy}/toggle-status', [PolicyController::class, 'toggleStatus'])
            ->middleware('permission:policies.update')
            ->name('toggle-status');
        Route::delete('/{policy}', [PolicyController::class, 'destroy'])
            ->middleware('permission:policies.delete')
            ->name('destroy');
    });
