<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Attendance\AttendanceCorrectionController;
use App\Http\Controllers\Tenant\Attendance\AttendanceOverrideController;
use App\Http\Controllers\Tenant\Attendance\AttendanceReportController;
use App\Http\Controllers\Tenant\Attendance\CheckInController;
use App\Http\Controllers\Tenant\Attendance\CustomFieldSchemaController;
use App\Http\Controllers\Tenant\Attendance\FraudAssessmentController;
use App\Http\Controllers\Tenant\Attendance\LeaveRequestController;
use App\Http\Controllers\Tenant\Attendance\OfflineSyncController;
use App\Http\Controllers\Tenant\Attendance\OvertimeRequestController;
use App\Http\Controllers\Tenant\Attendance\PolicyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('attendance')
    ->name('tenant.attendance.')
    ->group(function (): void {
        Route::get('/check-in', [CheckInController::class, 'index'])
            ->middleware('permission:attendances.view')
            ->name('check-in.index');
        Route::post('/check-in', [CheckInController::class, 'checkIn'])
            ->middleware('permission:attendances.create')
            ->name('check-in.store');
        Route::post('/check-out', [CheckInController::class, 'checkOut'])
            ->middleware('permission:attendances.create')
            ->name('check-out.store');
        Route::post('/override', AttendanceOverrideController::class)
            ->middleware('permission:attendance.override')
            ->name('override');
        Route::get('/fraud-assessments', [FraudAssessmentController::class, 'index'])
            ->middleware('permission:attendance.override')
            ->name('fraud-assessments.index');
        Route::post('/fraud-assessments/{assessment}/review', [FraudAssessmentController::class, 'review'])
            ->middleware('permission:attendance.override')
            ->name('fraud-assessments.review');
        Route::get('/offline-token', [OfflineSyncController::class, 'token'])
            ->middleware('permission:attendances.create')
            ->name('offline-token');
        Route::post('/offline-sync', [OfflineSyncController::class, 'sync'])
            ->middleware('permission:attendances.create')
            ->name('offline-sync');
    });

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

        Route::prefix('{policy}/custom-fields')
            ->name('custom-fields.')
            ->group(function (): void {
                Route::get('/', [CustomFieldSchemaController::class, 'edit'])
                    ->middleware('permission:policies.view')
                    ->name('edit');
                Route::put('/', [CustomFieldSchemaController::class, 'update'])
                    ->middleware('permission:policies.update')
                    ->name('update');
                Route::delete('/', [CustomFieldSchemaController::class, 'reset'])
                    ->middleware('permission:policies.update')
                    ->name('reset');
            });
    });

Route::middleware(['auth', 'verified'])
    ->prefix('leave-requests')
    ->name('tenant.leave-requests.')
    ->group(function (): void {
        Route::get('/', [LeaveRequestController::class, 'index'])
            ->middleware('permission:leaves.view')
            ->name('index');
        Route::post('/', [LeaveRequestController::class, 'store'])
            ->middleware('permission:leaves.create')
            ->name('store');
        Route::post('/ocr-preview', [LeaveRequestController::class, 'ocrPreview'])
            ->middleware('permission:leaves.create')
            ->name('ocr-preview');
        Route::get('/{leaveRequest}/attachment', [LeaveRequestController::class, 'downloadAttachment'])
            ->middleware('permission:leaves.view|approvals.view')
            ->name('attachment');
        Route::patch('/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel'])
            ->middleware('permission:leaves.update')
            ->name('cancel');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('overtime-requests')
    ->name('tenant.overtime-requests.')
    ->group(function (): void {
        Route::get('/', [OvertimeRequestController::class, 'index'])
            ->middleware('permission:overtimes.view')
            ->name('index');
        Route::post('/', [OvertimeRequestController::class, 'store'])
            ->middleware('permission:overtimes.create')
            ->name('store');
        Route::patch('/{overtimeRequest}/cancel', [OvertimeRequestController::class, 'cancel'])
            ->middleware('permission:overtimes.update')
            ->name('cancel');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('attendance-corrections')
    ->name('tenant.attendance-corrections.')
    ->group(function (): void {
        Route::get('/', [AttendanceCorrectionController::class, 'index'])
            ->middleware('permission:attendance_corrections.view')
            ->name('index');
        Route::post('/', [AttendanceCorrectionController::class, 'store'])
            ->middleware('permission:attendance_corrections.create')
            ->name('store');
        Route::patch('/{correctionRequest}/cancel', [AttendanceCorrectionController::class, 'cancel'])
            ->middleware('permission:attendance_corrections.update')
            ->name('cancel');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('attendance/reports')
    ->name('tenant.attendance.reports.')
    ->group(function (): void {
        Route::get('/', [AttendanceReportController::class, 'index'])
            ->middleware('permission:attendance_reports.view')
            ->name('index');
        Route::get('/export', [AttendanceReportController::class, 'export'])
            ->middleware('permission:attendance_reports.export')
            ->name('export');
    });
