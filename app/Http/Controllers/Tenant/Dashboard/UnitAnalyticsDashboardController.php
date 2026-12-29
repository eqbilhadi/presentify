<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Tenant\Dashboard\UnitAnalyticsDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UnitAnalyticsDashboardController extends Controller
{
    public function __construct(
        private readonly UnitAnalyticsDashboardService $unitAnalyticsDashboardService,
    ) {}

    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $month = is_string($request->query('month')) ? $request->query('month') : null;
        $rawMonths = $request->query('months');
        $monthsWindow = is_numeric($rawMonths) ? (int) $rawMonths : null;
        $rawUnitId = $request->query('unit_id');
        $unitId = is_numeric($rawUnitId) ? (int) $rawUnitId : null;
        $forceRefresh = $request->boolean('refresh');

        return Inertia::render(
            'tenant/dashboards/unit-analytics',
            $this->unitAnalyticsDashboardService->getDashboardData(
                user: $user,
                rawMonth: $month,
                rawMonthsWindow: $monthsWindow,
                rawUnitId: $unitId,
                forceRefresh: $forceRefresh,
            ),
        );
    }
}
