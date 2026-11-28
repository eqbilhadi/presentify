<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Organization;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Organization\MoveUnitRequest;
use App\Http\Requests\Tenant\Organization\StoreUnitRequest;
use App\Models\Unit;
use App\Services\Organization\UnitManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UnitController extends Controller
{
    public function __construct(
        private readonly UnitManagementService $unitManagementService,
    ) {}

    public function index(Request $request): Response
    {
        $search = $request->string('search')->toString();
        $status = $request->string('status')->toString();
        $normalizedStatus = in_array($status, ['active', 'inactive'], true) ? $status : 'all';

        $workspace = $this->unitManagementService->getTreeWorkspaceData(
            $search !== '' ? $search : null,
            $normalizedStatus,
        );

        return Inertia::render('tenant/organization/units/index', [
            'tree' => $workspace['tree'],
            'summary' => $workspace['summary'],
            'parentOptions' => $workspace['parent_options'],
            'leaderOptions' => $workspace['leader_options'],
            'filters' => [
                'search' => $search,
                'status' => $normalizedStatus,
            ],
        ]);
    }

    public function store(StoreUnitRequest $request): RedirectResponse
    {
        /** @var array{parent_id?: int|null, name: string, code?: string|null, leader_member_id?: int|null, is_active?: bool} $payload */
        $payload = $request->validated();
        $unit = $this->unitManagementService->create($payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Unit kerja \"{$unit->name}\" berhasil ditambahkan.",
        ]);

        return to_route('tenant.organization.units.index');
    }

    public function update(StoreUnitRequest $request, Unit $unit): RedirectResponse
    {
        /** @var array{parent_id?: int|null, name: string, code?: string|null, leader_member_id?: int|null, is_active?: bool} $payload */
        $payload = $request->validated();
        $updated = $this->unitManagementService->update($unit, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Unit kerja \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.organization.units.index');
    }

    public function move(MoveUnitRequest $request, Unit $unit): RedirectResponse
    {
        $rawParentId = $request->validated('parent_id');
        $parentId = is_numeric($rawParentId) ? (int) $rawParentId : null;

        $moved = $this->unitManagementService->move($unit, $parentId);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Posisi unit \"{$moved->name}\" berhasil dipindahkan.",
        ]);

        return to_route('tenant.organization.units.index');
    }

    public function destroy(Unit $unit): RedirectResponse
    {
        $name = $unit->name;
        $this->unitManagementService->delete($unit);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Unit kerja \"{$name}\" berhasil dihapus.",
        ]);

        return to_route('tenant.organization.units.index');
    }
}
