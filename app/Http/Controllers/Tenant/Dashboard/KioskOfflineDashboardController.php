<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Tenant\Dashboard\KioskOfflineDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class KioskOfflineDashboardController extends Controller
{
    public function __construct(
        private readonly KioskOfflineDashboardService $kioskOfflineDashboardService,
    ) {}

    public function __invoke(Request $request): Response
    {
        $range = is_string($request->query('range')) ? $request->query('range') : null;
        $forceRefresh = $request->boolean('refresh');

        return Inertia::render(
            'tenant/dashboards/kiosk-offline',
            $this->kioskOfflineDashboardService->getDashboardData($range, $forceRefresh),
        );
    }
}
