<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\Organization\DelegationController;
use App\Http\Controllers\Tenant\Organization\MemberController;
use App\Http\Controllers\Tenant\Organization\UnitController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('organization/units')
    ->name('tenant.organization.units.')
    ->group(function (): void {
        Route::get('/', [UnitController::class, 'index'])
            ->middleware('permission:units.view')
            ->name('index');
        Route::post('/', [UnitController::class, 'store'])
            ->middleware('permission:units.create')
            ->name('store');
        Route::put('/{unit}', [UnitController::class, 'update'])
            ->middleware('permission:units.update')
            ->name('update');
        Route::patch('/{unit}/move', [UnitController::class, 'move'])
            ->middleware('permission:units.update')
            ->name('move');
        Route::delete('/{unit}', [UnitController::class, 'destroy'])
            ->middleware('permission:units.delete')
            ->name('destroy');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('organization/members')
    ->name('tenant.organization.members.')
    ->group(function (): void {
        Route::get('/', [MemberController::class, 'index'])
            ->middleware('permission:members.view')
            ->name('index');
        Route::post('/', [MemberController::class, 'store'])
            ->middleware('permission:members.create')
            ->name('store');
        Route::put('/{member}', [MemberController::class, 'update'])
            ->middleware('permission:members.update')
            ->name('update');
        Route::patch('/{member}/unit', [MemberController::class, 'updateUnit'])
            ->middleware('permission:members.update')
            ->name('unit.update');
        Route::post('/{member}/reset-device', [MemberController::class, 'resetDevice'])
            ->middleware('permission:device.reset')
            ->name('device.reset');
        Route::delete('/{member}', [MemberController::class, 'destroy'])
            ->middleware('permission:members.delete')
            ->name('destroy');
    });

Route::middleware(['auth', 'verified'])
    ->prefix('organization/delegations')
    ->name('tenant.organization.delegations.')
    ->group(function (): void {
        Route::get('/', [DelegationController::class, 'index'])
            ->middleware('permission:delegations.view')
            ->name('index');
        Route::post('/', [DelegationController::class, 'store'])
            ->middleware('permission:delegations.create')
            ->name('store');
        Route::put('/{delegation}', [DelegationController::class, 'update'])
            ->middleware('permission:delegations.update')
            ->name('update');
        Route::patch('/{delegation}/toggle-status', [DelegationController::class, 'toggleStatus'])
            ->middleware('permission:delegations.update')
            ->name('toggle-status');
        Route::delete('/{delegation}', [DelegationController::class, 'destroy'])
            ->middleware('permission:delegations.delete')
            ->name('destroy');
    });
