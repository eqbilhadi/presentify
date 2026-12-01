<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Audit;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Audit\AuditLogFilterRequest;
use App\Services\Audit\AuditTrailService;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    public function __construct(
        private readonly AuditTrailService $auditTrailService,
    ) {}

    public function index(AuditLogFilterRequest $request): Response
    {
        $search = $request->string('search')->toString();
        $action = $request->string('action')->toString();
        $entityType = $request->string('entity_type')->toString();
        $dateFrom = $request->string('date_from')->toString();
        $dateTo = $request->string('date_to')->toString();
        $perPage = $request->integer('per_page', 25);

        $normalizedAction = $action !== '' ? $action : 'all';
        $normalizedEntityType = $entityType !== '' ? $entityType : 'all';

        $workspace = $this->auditTrailService->getWorkspaceData(
            $search !== '' ? $search : null,
            $normalizedAction,
            $normalizedEntityType,
            $dateFrom !== '' ? $dateFrom : null,
            $dateTo !== '' ? $dateTo : null,
            $perPage,
        );

        return Inertia::render('tenant/audit/index', [
            'logs' => $workspace['logs'],
            'pagination' => $workspace['pagination'],
            'summary' => $workspace['summary'],
            'actionOptions' => $workspace['action_options'],
            'entityOptions' => $workspace['entity_options'],
            'filters' => [
                'search' => $search,
                'action' => $normalizedAction,
                'entity_type' => $normalizedEntityType,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }
}
