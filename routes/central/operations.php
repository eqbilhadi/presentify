<?php

declare(strict_types=1);

use App\Http\Controllers\Central\SystemAuditController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->group(function (): void {
        Route::get('/system-audit', [SystemAuditController::class, 'index'])
            ->middleware('permission:system.audit.view')
            ->name('central.system-audit.index');
    });
