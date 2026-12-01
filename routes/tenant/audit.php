<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Audit\AuditLogController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('audit-logs')
    ->name('tenant.audit-logs.')
    ->group(function (): void {
        Route::get('/', [AuditLogController::class, 'index'])
            ->middleware('permission:audit.view')
            ->name('index');
    });
