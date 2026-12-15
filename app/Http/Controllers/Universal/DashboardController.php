<?php

declare(strict_types=1);

namespace App\Http\Controllers\Universal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Central\CentralDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private readonly CentralDashboardService $centralDashboardService,
    ) {}

    public function index(Request $request): Response
    {
        if (tenancy()->initialized) {
            return Inertia::render('dashboard');
        }

        /** @var User $user */
        $user = $request->user();
        $growthRange = is_string($request->query('growth_range'))
            ? $request->query('growth_range')
            : null;

        return Inertia::render(
            'central/dashboard',
            $this->centralDashboardService->getExecutiveData($user, $growthRange),
        );
    }
}
