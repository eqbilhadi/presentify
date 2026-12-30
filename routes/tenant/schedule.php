<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Schedule\HolidayController;
use App\Http\Controllers\Tenant\Schedule\WorkScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('schedules/templates')
    ->name('tenant.schedules.templates.')
    ->group(function (): void {
        Route::get('/', [WorkScheduleController::class, 'index'])
            ->middleware('permission:schedule_templates.view')
            ->name('index');
        Route::post('/', [WorkScheduleController::class, 'store'])
            ->middleware('permission:schedule_templates.create')
            ->name('store');
        Route::put('/{workSchedule}', [WorkScheduleController::class, 'update'])
            ->middleware('permission:schedule_templates.update')
            ->name('update');
        Route::patch('/{workSchedule}/toggle-status', [WorkScheduleController::class, 'toggleStatus'])
            ->middleware('permission:schedule_templates.update')
            ->name('toggle-status');
        Route::delete('/{workSchedule}', [WorkScheduleController::class, 'destroy'])
            ->middleware('permission:schedule_templates.delete')
            ->name('destroy');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('holidays')
    ->name('tenant.holidays.')
    ->group(function (): void {
        Route::get('/', [HolidayController::class, 'index'])
            ->middleware('permission:holidays.view')
            ->name('index');
        Route::post('/', [HolidayController::class, 'store'])
            ->middleware('permission:holidays.create')
            ->name('store');
        Route::put('/{holiday}', [HolidayController::class, 'update'])
            ->middleware('permission:holidays.update')
            ->name('update');
        Route::delete('/{holiday}', [HolidayController::class, 'destroy'])
            ->middleware('permission:holidays.delete')
            ->name('destroy');
    });
