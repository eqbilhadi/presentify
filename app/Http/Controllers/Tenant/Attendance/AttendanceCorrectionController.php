<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\StoreCorrectionRequestRequest;
use App\Models\AttendanceCorrectionRequest;
use App\Models\Member;
use App\Models\User;
use App\Services\Workflow\ApprovalExecutionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceCorrectionController extends Controller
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
            AttendanceCorrectionRequest::STATUS_PENDING,
            AttendanceCorrectionRequest::STATUS_APPROVED,
            AttendanceCorrectionRequest::STATUS_REJECTED,
            AttendanceCorrectionRequest::STATUS_CANCELLED,
        ];
        $normalizedStatus = in_array($status, $allowedStatuses, true) ? $status : 'all';
        $search = $request->string('search')->toString();

        $workspace = $this->approvalExecutionService->getCorrectionWorkspaceData(
            $member,
            $normalizedStatus,
            $search !== '' ? $search : null,
        );

        return Inertia::render('tenant/attendance/correction-requests/index', [
            'currentMember' => $workspace['current_member'],
            'correctionRequests' => $workspace['correction_requests'],
            'summary' => $workspace['summary'],
            'resolvedWorkflow' => $workspace['resolved_workflow'],
            'correctionTypeOptions' => $workspace['correction_type_options'],
            'filters' => [
                'status' => $normalizedStatus,
                'search' => $search,
            ],
        ]);
    }

    public function store(StoreCorrectionRequestRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requester = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        /**
         * @var array{
         *     attendance_date: string,
         *     correction_type: string,
         *     requested_check_in_time?: string|null,
         *     requested_check_out_time?: string|null,
         *     requested_status?: string|null,
         *     reason: string,
         * } $payload
         */
        $payload = $request->validated();

        $correctionRequest = $this->approvalExecutionService->submitCorrectionRequest($requester, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $correctionRequest->status === AttendanceCorrectionRequest::STATUS_APPROVED
                ? 'Pengajuan koreksi presensi disetujui otomatis dan catatan kehadiran diperbarui.'
                : 'Pengajuan koreksi presensi berhasil dikirim ke alur persetujuan.',
        ]);

        return to_route('tenant.attendance-corrections.index');
    }

    public function cancel(Request $request, AttendanceCorrectionRequest $correctionRequest): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $actor = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        $this->approvalExecutionService->cancelCorrectionRequest($actor, $correctionRequest);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Pengajuan koreksi presensi berhasil dibatalkan.',
        ]);

        return to_route('tenant.attendance-corrections.index');
    }
}
