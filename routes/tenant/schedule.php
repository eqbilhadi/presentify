<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Schedule\HolidayController;
use App\Http\Controllers\Tenant\Schedule\MyScheduleController;
use App\Http\Controllers\Tenant\Schedule\RosterController;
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

Route::middleware(['auth', 'verified'])
    ->prefix('schedules/roster')
    ->name('tenant.schedules.roster.')
    ->group(function (): void {
        Route::get('/', [RosterController::class, 'index'])
            ->middleware('permission:schedules.view')
            ->name('index');
        Route::get('/export', [RosterController::class, 'exportCsv'])
            ->middleware('permission:schedules.view')
            ->name('export');
        Route::post('/member-schedule', [RosterController::class, 'assignMemberSchedule'])
            ->middleware('permission:schedules.assign')
            ->name('member-schedule.store');
        Route::delete('/member-schedule/{memberSchedule}', [RosterController::class, 'destroyMemberSchedule'])
            ->middleware('permission:schedules.assign')
            ->name('member-schedule.destroy');
        Route::post('/overrides', [RosterController::class, 'upsertOverride'])
            ->middleware('permission:schedules.assign')
            ->name('overrides.upsert');
        Route::delete('/overrides/{scheduleOverride}', [RosterController::class, 'destroyOverride'])
            ->middleware('permission:schedules.assign')
            ->name('overrides.destroy');
        Route::post('/bulk-assign', [RosterController::class, 'bulkAssign'])
            ->middleware('permission:schedules.assign')
            ->name('bulk-assign');
        Route::post('/copy-previous-week', [RosterController::class, 'copyPreviousWeek'])
            ->middleware('permission:schedules.assign')
            ->name('copy-previous-week');
        Route::post('/import', [RosterController::class, 'importCsv'])
            ->middleware('permission:schedules.assign')
            ->name('import');
    });

Route::middleware(['auth', 'verified', 'permission:my_schedule.view'])
    ->get('/my-schedule', [MyScheduleController::class, 'index'])
    ->name('tenant.schedules.mine');
