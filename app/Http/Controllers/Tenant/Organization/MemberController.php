<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Organization;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Organization\ResetMemberDeviceRequest;
use App\Http\Requests\Tenant\Organization\StoreMemberRequest;
use App\Http\Requests\Tenant\Organization\UpdateMemberUnitRequest;
use App\Models\Member;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Organization\DeviceBindingService;
use App\Services\Organization\MemberManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MemberController extends Controller
{
    public function __construct(
        private readonly MemberManagementService $memberManagementService,
        private readonly DeviceBindingService $deviceBindingService,
    ) {}

    public function index(Request $request): Response
    {
        $search = $request->string('search')->toString();
        $unitParam = $request->string('unit_id')->toString();
        $unitId = is_numeric($unitParam) ? (int) $unitParam : null;
        $status = $request->string('status')->toString();
        $normalizedStatus = in_array($status, ['active', 'inactive'], true) ? $status : 'all';
        $includeSubunits = $request->boolean('include_subunits', true);

        $workspace = $this->memberManagementService->getWorkspaceData(
            $this->currentTenant(),
            $search !== '' ? $search : null,
            $unitId,
            $normalizedStatus,
            $includeSubunits,
        );

        return Inertia::render('tenant/organization/members/index', [
            'members' => $workspace['members'],
            'summary' => $workspace['summary'],
            'unitOptions' => $workspace['unit_options'],
            'roleOptions' => $workspace['role_options'],
            'availableTenantUsers' => $workspace['available_tenant_users'],
            'filters' => [
                'search' => $search,
                'unit_id' => $unitParam,
                'status' => $normalizedStatus,
                'include_subunits' => $includeSubunits,
            ],
        ]);
    }

    public function store(StoreMemberRequest $request): RedirectResponse
    {
        /** @var array{tenant_user_id?: int|null, name: string, email?: string|null, password?: string|null, nip?: string|null, position?: string|null, unit_id?: int|null, is_active?: bool, role_ids: array<int, string>} $payload */
        $payload = $request->validated();
        $member = $this->memberManagementService->create($this->currentTenant(), $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Pegawai \"{$member->name}\" berhasil ditambahkan ke instansi.",
        ]);

        return to_route('tenant.organization.members.index');
    }

    public function update(StoreMemberRequest $request, Member $member): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array{name: string, nip?: string|null, position?: string|null, unit_id?: int|null, is_active?: bool, role_ids: array<int, string>} $payload */
        $payload = $request->validated();

        $updated = $this->memberManagementService->update($this->currentTenant(), $member, $payload, $actor);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Data pegawai \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.organization.members.index');
    }

    public function updateUnit(UpdateMemberUnitRequest $request, Member $member): RedirectResponse
    {
        $rawUnitId = $request->validated('unit_id');
        $unitId = is_numeric($rawUnitId) ? (int) $rawUnitId : null;

        $updated = $this->memberManagementService->updateUnit($member, $unitId);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Penempatan unit kerja untuk \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.organization.members.index');
    }

    public function resetDevice(ResetMemberDeviceRequest $request, Member $member): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $reason = (string) $request->validated('reason');

        $this->deviceBindingService->resetDevice(
            member: $member,
            actorUser: $actor,
            reason: $reason,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Ikatan perangkat untuk \"{$member->name}\" berhasil direset.",
        ]);

        return to_route('tenant.organization.members.index');
    }

    public function destroy(Request $request, Member $member): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $name = $member->name;

        $this->memberManagementService->delete($this->currentTenant(), $member, $actor);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Pegawai \"{$name}\" berhasil dihapus dari instansi.",
        ]);

        return to_route('tenant.organization.members.index');
    }

    private function currentTenant(): Tenant
    {
        $tenant = tenancy()->tenant;
        abort_unless($tenant instanceof Tenant, 404);

        return $tenant;
    }
}
