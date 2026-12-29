<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Tenant\Dashboard\IntegrityFraudDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IntegrityFraudDashboardController extends Controller
{
    public function __construct(
        private readonly IntegrityFraudDashboardService $integrityFraudDashboardService,
    ) {}

    public function __invoke(Request $request): Response
    {
        $range = is_string($request->query('range')) ? $request->query('range') : null;
        $riskLevel = is_string($request->query('risk_level')) ? $request->query('risk_level') : null;
        $reviewStatus = is_string($request->query('review_status')) ? $request->query('review_status') : null;
        $forceRefresh = $request->boolean('refresh');

        return Inertia::render(
            'tenant/dashboards/integrity-fraud',
            $this->integrityFraudDashboardService->getDashboardData(
                rawRange: $range,
                rawRiskLevel: $riskLevel,
                rawReviewStatus: $reviewStatus,
                forceRefresh: $forceRefresh,
            ),
        );
    }
}
