<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\AI\CommandBarController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    ->prefix('ai/command')
    ->name('tenant.ai.command.')
    ->group(function (): void {
        Route::post('/query', [CommandBarController::class, 'query'])
            ->middleware('permission:ai.command_bar.use')
            ->name('query');

        Route::post('/policy-draft', [CommandBarController::class, 'policyDraft'])
            ->middleware(['permission:ai.command_bar.use', 'permission:policies.create'])
            ->name('policy-draft');
    });
