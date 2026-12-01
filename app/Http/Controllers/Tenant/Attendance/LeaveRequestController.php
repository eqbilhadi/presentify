<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\StoreLeaveRequestRequest;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\User;
use App\Services\Workflow\ApprovalExecutionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LeaveRequestController extends Controller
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
            LeaveRequest::STATUS_PENDING,
            LeaveRequest::STATUS_APPROVED,
            LeaveRequest::STATUS_REJECTED,
            LeaveRequest::STATUS_CANCELLED,
        ];
        $normalizedStatus = in_array($status, $allowedStatuses, true) ? $status : 'all';
        $search = $request->string('search')->toString();

        $workspace = $this->approvalExecutionService->getLeaveWorkspaceData(
            $member,
            $normalizedStatus,
            $search !== '' ? $search : null,
        );

        return Inertia::render('tenant/attendance/leave-requests/index', [
            'currentMember' => $workspace['current_member'],
            'leaveRequests' => $workspace['leave_requests'],
            'summary' => $workspace['summary'],
            'activePolicy' => $workspace['active_policy'],
            'resolvedWorkflow' => $workspace['resolved_workflow'],
            'requestTypeOptions' => $workspace['request_type_options'],
            'filters' => [
                'status' => $normalizedStatus,
                'search' => $search,
            ],
        ]);
    }

    public function store(StoreLeaveRequestRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requester = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        /**
         * @var array{
         *     request_type: string,
         *     start_date: string,
         *     end_date: string,
         *     reason: string,
         *     custom_data?: array<string, mixed>|null,
         * } $payload
         */
        $payload = $request->validated();

        $leaveRequest = $this->approvalExecutionService->submitLeaveRequest($requester, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $leaveRequest->status === LeaveRequest::STATUS_APPROVED
                ? 'Pengajuan izin langsung disetujui otomatis.'
                : 'Pengajuan izin berhasil dikirim ke alur persetujuan.',
        ]);

        return to_route('tenant.leave-requests.index');
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $actor = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        $this->approvalExecutionService->cancelLeaveRequest($actor, $leaveRequest);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Pengajuan izin berhasil dibatalkan.',
        ]);

        return to_route('tenant.leave-requests.index');
    }
}
