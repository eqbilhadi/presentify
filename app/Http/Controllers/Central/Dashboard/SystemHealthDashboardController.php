<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Central\Dashboard\SystemHealthDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SystemHealthDashboardController extends Controller
{
    public function __construct(
        private readonly SystemHealthDashboardService $dashboardService,
    ) {}

    public function __invoke(Request $request): Response
    {
        $range = is_string($request->query('range')) ? $request->query('range') : null;

        return Inertia::render(
            'central/dashboards/system-health',
            $this->dashboardService->getDashboardData($range),
        );
    }
}
