<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Services\Central\CentralAuditTrailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SystemAuditController extends Controller
{
    public function __construct(
        private readonly CentralAuditTrailService $auditTrailService,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $action = is_string($request->query('action')) ? $request->query('action') : null;
        $tenantId = is_string($request->query('tenant_id')) ? $request->query('tenant_id') : null;
        $rawActorId = $request->query('actor_user_id');
        $actorUserId = is_numeric($rawActorId) ? (int) $rawActorId : null;
        $dateFrom = is_string($request->query('date_from')) ? $request->query('date_from') : null;
        $dateTo = is_string($request->query('date_to')) ? $request->query('date_to') : null;
        $search = is_string($request->query('search')) ? $request->query('search') : null;

        $data = $this->auditTrailService->listLogs(
            action: $action,
            tenantId: $tenantId,
            actorUserId: $actorUserId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            search: $search,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($data);
        }

        return Inertia::render('central/system-audit/index', $data);
    }
}
