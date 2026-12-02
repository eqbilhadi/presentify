<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\StorePolicyRequest;
use App\Models\AttendancePolicy;
use App\Services\Attendance\PolicyManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PolicyController extends Controller
{
    public function __construct(
        private readonly PolicyManagementService $policyManagementService,
    ) {}

    public function index(Request $request): Response
    {
        $search = $request->string('search')->toString();
        $pattern = $request->string('pattern')->toString();
        $normalizedPattern = in_array($pattern, AttendancePolicy::PATTERNS, true) ? $pattern : 'all';
        $status = $request->string('status')->toString();
        $normalizedStatus = in_array($status, ['active', 'inactive'], true) ? $status : 'all';

        $workspace = $this->policyManagementService->getWorkspaceData(
            $search !== '' ? $search : null,
            $normalizedPattern,
            $normalizedStatus,
        );

        return Inertia::render('tenant/attendance/policies/index', [
            'policies' => $workspace['policies'],
            'summary' => $workspace['summary'],
            'unitOptions' => $workspace['unit_options'],
            'patternOptions' => $workspace['pattern_options'],
            'methodOptions' => $workspace['method_options'],
            'timezoneOptions' => $workspace['timezone_options'],
            'defaultRulesTemplate' => $workspace['default_rules_template'],
            'filters' => [
                'search' => $search,
                'pattern' => $normalizedPattern,
                'status' => $normalizedStatus,
            ],
        ]);
    }

    public function store(StorePolicyRequest $request): RedirectResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $policy = $this->policyManagementService->create($payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Kebijakan presensi \"{$policy->name}\" berhasil ditambahkan.",
        ]);

        return to_route('tenant.policies.index');
    }

    public function update(StorePolicyRequest $request, AttendancePolicy $policy): RedirectResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $updated = $this->policyManagementService->update($policy, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Kebijakan presensi \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.policies.index');
    }

    public function toggleStatus(AttendancePolicy $policy): RedirectResponse
    {
        $updated = $this->policyManagementService->toggleStatus($policy);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $updated->is_active
                ? "Kebijakan \"{$updated->name}\" diaktifkan."
                : "Kebijakan \"{$updated->name}\" dinonaktifkan.",
        ]);

        return to_route('tenant.policies.index');
    }

    public function destroy(AttendancePolicy $policy): RedirectResponse
    {
        $name = $policy->name;
        $this->policyManagementService->delete($policy);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Kebijakan presensi \"{$name}\" berhasil dihapus.",
        ]);

        return to_route('tenant.policies.index');
    }
}
