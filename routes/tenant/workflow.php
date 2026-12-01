<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Workflow\ApprovalInboxController;
use App\Http\Controllers\Tenant\Workflow\WorkflowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('workflows')
    ->name('tenant.workflows.')
    ->group(function (): void {
        Route::get('/', [WorkflowController::class, 'index'])
            ->middleware('permission:workflows.view')
            ->name('index');
        Route::post('/', [WorkflowController::class, 'store'])
            ->middleware('permission:workflows.create')
            ->name('store');
        Route::put('/{workflow}', [WorkflowController::class, 'update'])
            ->middleware('permission:workflows.update')
            ->name('update');
        Route::patch('/{workflow}/toggle-status', [WorkflowController::class, 'toggleStatus'])
            ->middleware('permission:workflows.update')
            ->name('toggle-status');
        Route::delete('/{workflow}', [WorkflowController::class, 'destroy'])
            ->middleware('permission:workflows.delete')
            ->name('destroy');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('approvals')
    ->name('tenant.approvals.')
    ->group(function (): void {
        Route::get('/', [ApprovalInboxController::class, 'index'])
            ->middleware('permission:approvals.view')
            ->name('index');
        Route::post('/{approval}/decide', [ApprovalInboxController::class, 'decide'])
            ->middleware('permission:approvals.update')
            ->name('decide');
    });
