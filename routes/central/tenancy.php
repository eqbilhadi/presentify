<?php

declare(strict_types=1);

use App\Http\Controllers\Central\AiQuotaController;
use Illuminate\Support\Facades\Route;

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
