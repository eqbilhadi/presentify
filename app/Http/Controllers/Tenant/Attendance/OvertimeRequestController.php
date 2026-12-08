<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\StoreOvertimeRequestRequest;
use App\Models\Member;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Workflow\ApprovalExecutionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OvertimeRequestController extends Controller
{
    public function __construct(
        private readonly ApprovalExecutionService $approvalExecutionService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);

        $status = $request->string('status')->toString();
        $allowedStatuses = [
            OvertimeRequest::STATUS_PENDING,
            OvertimeRequest::STATUS_APPROVED,
            OvertimeRequest::STATUS_REJECTED,
            OvertimeRequest::STATUS_CANCELLED,
        ];
        $normalizedStatus = in_array($status, $allowedStatuses, true) ? $status : 'all';
        $search = $request->string('search')->toString();

        $workspace = $this->approvalExecutionService->getOvertimeWorkspaceData(
            $member,
            $normalizedStatus,
            $search !== '' ? $search : null,
        );

        return Inertia::render('tenant/attendance/overtime-requests/index', [
            'currentMember' => $workspace['current_member'],
            'overtimeRequests' => $workspace['overtime_requests'],
            'summary' => $workspace['summary'],
            'resolvedWorkflow' => $workspace['resolved_workflow'],
            'overtimeTypeOptions' => $workspace['overtime_type_options'],
            'filters' => [
                'status' => $normalizedStatus,
                'search' => $search,
            ],
        ]);
    }

    public function store(StoreOvertimeRequestRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requester = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        /**
         * @var array{
         *     overtime_date: string,
         *     start_time: string,
         *     end_time: string,
         *     overtime_type: string,
         *     reason: string,
         * } $payload
         */
        $payload = $request->validated();

        $overtimeRequest = $this->approvalExecutionService->submitOvertimeRequest($requester, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $overtimeRequest->status === OvertimeRequest::STATUS_APPROVED
                ? 'Pengajuan lembur langsung disetujui otomatis.'
                : 'Pengajuan lembur berhasil dikirim ke alur persetujuan.',
        ]);

        return to_route('tenant.overtime-requests.index');
    }

    public function cancel(Request $request, OvertimeRequest $overtimeRequest): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $actor = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        $this->approvalExecutionService->cancelOvertimeRequest($actor, $overtimeRequest);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Pengajuan lembur berhasil dibatalkan.',
        ]);

        return to_route('tenant.overtime-requests.index');
    }
}
