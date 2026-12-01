<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Workflow;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Workflow\StoreWorkflowRequest;
use App\Models\Workflow;
use App\Services\Workflow\WorkflowDefinitionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorkflowController extends Controller
{
    public function __construct(
        private readonly WorkflowDefinitionService $workflowDefinitionService,
    ) {}

    public function index(Request $request): Response
    {
        $search = $request->string('search')->toString();
        $targetType = $request->string('target_type')->toString();
        $normalizedTarget = in_array($targetType, Workflow::TARGET_TYPES, true) ? $targetType : 'all';
        $status = $request->string('status')->toString();
        $normalizedStatus = in_array($status, ['active', 'inactive'], true) ? $status : 'all';

        $workspace = $this->workflowDefinitionService->getWorkspaceData(
            $search !== '' ? $search : null,
            $normalizedTarget,
            $normalizedStatus,
        );

        return Inertia::render('tenant/workflow/workflows/index', [
            'workflows' => $workspace['workflows'],
            'summary' => $workspace['summary'],
            'unitOptions' => $workspace['unit_options'],
            'roleOptions' => $workspace['role_options'],
            'memberOptions' => $workspace['member_options'],
            'targetTypeOptions' => $workspace['target_type_options'],
            'approverTypeOptions' => $workspace['approver_type_options'],
            'filters' => [
                'search' => $search,
                'target_type' => $normalizedTarget,
                'status' => $normalizedStatus,
            ],
        ]);
    }

    public function store(StoreWorkflowRequest $request): RedirectResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $workflow = $this->workflowDefinitionService->create($payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Alur persetujuan \"{$workflow->name}\" berhasil ditambahkan.",
        ]);

        return to_route('tenant.workflows.index');
    }

    public function update(StoreWorkflowRequest $request, Workflow $workflow): RedirectResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $updated = $this->workflowDefinitionService->update($workflow, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Alur persetujuan \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.workflows.index');
    }

    public function toggleStatus(Workflow $workflow): RedirectResponse
    {
        $updated = $this->workflowDefinitionService->toggleStatus($workflow);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $updated->is_active
                ? "Alur persetujuan \"{$updated->name}\" diaktifkan."
                : "Alur persetujuan \"{$updated->name}\" dinonaktifkan.",
        ]);

        return to_route('tenant.workflows.index');
    }

    public function destroy(Workflow $workflow): RedirectResponse
    {
        $name = $workflow->name;
        $this->workflowDefinitionService->delete($workflow);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Alur persetujuan \"{$name}\" berhasil dihapus.",
        ]);

        return to_route('tenant.workflows.index');
    }
}
