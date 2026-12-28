<?php

declare(strict_types=1);

namespace App\Http\Controllers\Universal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Central\CentralDashboardService;
use App\Services\Tenant\Dashboard\DailyAttendanceDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private readonly CentralDashboardService $centralDashboardService,
        private readonly DailyAttendanceDashboardService $dailyAttendanceDashboardService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (tenancy()->initialized) {
            $date = is_string($request->query('date'))
                ? $request->query('date')
                : null;

            return Inertia::render(
                'dashboard',
                $this->dailyAttendanceDashboardService->getDailyData($user, $date),
            );
        }

        $growthRange = is_string($request->query('growth_range'))
            ? $request->query('growth_range')
            : null;

        return Inertia::render(
            'central/dashboard',
            $this->centralDashboardService->getExecutiveData($user, $growthRange),
        );
    }
}
