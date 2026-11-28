<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Organization;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Organization\StoreDelegationRequest;
use App\Models\Delegation;
use App\Services\Organization\DelegationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DelegationController extends Controller
{
    public function __construct(
        private readonly DelegationService $delegationService,
    ) {}

    public function index(Request $request): Response
    {
        $search = $request->string('search')->toString();
        $state = $request->string('state')->toString();
        $normalizedState = in_array($state, ['active_now', 'upcoming', 'expired', 'revoked'], true)
            ? $state
            : 'all';
        $unitParam = $request->string('unit_id')->toString();
        $unitId = is_numeric($unitParam) ? (int) $unitParam : null;

        $workspace = $this->delegationService->getWorkspaceData(
            $search !== '' ? $search : null,
            $normalizedState,
            $unitId,
        );

        return Inertia::render('tenant/organization/delegations/index', [
            'delegations' => $workspace['delegations'],
            'summary' => $workspace['summary'],
            'memberOptions' => $workspace['member_options'],
            'unitOptions' => $workspace['unit_options'],
            'filters' => [
                'search' => $search,
                'state' => $normalizedState,
                'unit_id' => $unitParam,
            ],
        ]);
    }

    public function store(StoreDelegationRequest $request): RedirectResponse
    {
        /** @var array{from_member_id: int, to_member_id: int, unit_id: int, starts_at: string, ends_at: string, notes?: string|null, is_active?: bool} $payload */
        $payload = $request->validated();
        $this->delegationService->create($payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Delegasi wewenang sementara berhasil ditambahkan.',
        ]);

        return to_route('tenant.organization.delegations.index');
    }

    public function update(StoreDelegationRequest $request, Delegation $delegation): RedirectResponse
    {
        /** @var array{from_member_id: int, to_member_id: int, unit_id: int, starts_at: string, ends_at: string, notes?: string|null, is_active?: bool} $payload */
        $payload = $request->validated();
        $this->delegationService->update($delegation, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Data delegasi wewenang berhasil diperbarui.',
        ]);

        return to_route('tenant.organization.delegations.index');
    }

    public function toggleStatus(Delegation $delegation): RedirectResponse
    {
        $updated = $this->delegationService->toggleStatus($delegation);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $updated->is_active
                ? 'Delegasi wewenang diaktifkan kembali.'
                : 'Delegasi wewenang berhasil dicabut.',
        ]);

        return to_route('tenant.organization.delegations.index');
    }

    public function destroy(Delegation $delegation): RedirectResponse
    {
        $this->delegationService->delete($delegation);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Data delegasi wewenang berhasil dihapus.',
        ]);

        return to_route('tenant.organization.delegations.index');
    }
}
