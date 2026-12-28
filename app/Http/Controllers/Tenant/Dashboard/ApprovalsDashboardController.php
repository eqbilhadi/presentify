<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Tenant\Dashboard\ApprovalsDashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ApprovalsDashboardController extends Controller
{
    public function __construct(
        private readonly ApprovalsDashboardService $approvalsDashboardService,
    ) {}

    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $range = is_string($request->query('range')) ? $request->query('range') : null;
        $requestType = is_string($request->query('request_type')) ? $request->query('request_type') : null;
        $delegationScope = is_string($request->query('delegation_scope')) ? $request->query('delegation_scope') : null;

        return Inertia::render(
            'tenant/dashboards/approvals',
            $this->approvalsDashboardService->getDashboardData(
                user: $user,
                rawRange: $range,
                rawRequestType: $requestType,
                rawDelegationScope: $delegationScope,
            ),
        );
    }
}
