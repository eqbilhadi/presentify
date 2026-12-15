<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\Central\Dashboard\TenantOperationsDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TenantOperationsDashboardController extends Controller
{
    public function __construct(
        private readonly TenantOperationsDashboardService $dashboardService,
    ) {}

    public function __invoke(Request $request): Response
    {
        $search = is_string($request->query('search')) ? $request->query('search') : null;
        $status = is_string($request->query('status')) ? $request->query('status') : null;

        return Inertia::render(
            'central/dashboards/tenant-operations',
            $this->dashboardService->getDashboardData(
                search: $search,
                status: $status,
            ),
        );
    }
}
