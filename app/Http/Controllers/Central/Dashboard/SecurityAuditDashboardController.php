<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Central\Dashboard\SecurityAuditDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SecurityAuditDashboardController extends Controller
{
    public function __construct(
        private readonly SecurityAuditDashboardService $dashboardService,
    ) {}

    public function __invoke(Request $request): Response
    {
        $range = is_string($request->query('range')) ? $request->query('range') : null;
        $forceRefresh = $request->boolean('refresh');

        return Inertia::render(
            'central/dashboards/security-audit',
            $this->dashboardService->getDashboardData($range, $forceRefresh),
        );
    }
}
