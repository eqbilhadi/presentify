<?php

declare(strict_types=1);

use App\Http\Controllers\Central\QueueMonitorController;
use App\Http\Controllers\Central\SystemAuditController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->group(function (): void {
        Route::get('/system-audit', [SystemAuditController::class, 'index'])
            ->middleware('permission:system.audit.view')
            ->name('central.system-audit.index');

        Route::get('/queue-monitor', [QueueMonitorController::class, 'index'])
            ->middleware('permission:system.audit.view')
            ->name('central.queue-monitor.index');

        Route::post('/queue-monitor/failed/retry-all', [QueueMonitorController::class, 'retryAll'])
            ->middleware('permission:system.audit.view')
            ->name('central.queue-monitor.failed.retry-all');

        Route::post('/queue-monitor/failed/{uuid}/retry', [QueueMonitorController::class, 'retry'])
            ->where('uuid', '[A-Za-z0-9\-]+')
            ->middleware('permission:system.audit.view')
            ->name('central.queue-monitor.failed.retry');

        Route::delete('/queue-monitor/failed', [QueueMonitorController::class, 'flush'])
            ->middleware('permission:system.audit.view')
            ->name('central.queue-monitor.failed.flush');

        Route::delete('/queue-monitor/failed/{uuid}', [QueueMonitorController::class, 'destroy'])
            ->where('uuid', '[A-Za-z0-9\-]+')
            ->middleware('permission:system.audit.view')
            ->name('central.queue-monitor.failed.destroy');
    });
