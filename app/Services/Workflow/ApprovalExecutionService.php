<?php

declare(strict_types=1);

namespace App\Services\Workflow;

use App\Jobs\AI\ProcessLeaveDocumentOcrJob;
use App\Models\Approval;
use App\Models\Attendance;
use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendancePolicy;
use App\Models\Delegation;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\OvertimeRequest;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
use App\Services\AI\DocumentOcrService;
use App\Services\Attendance\AttendanceAbsenceService;
use App\Services\Attendance\AttendanceOverrideService;
use App\Services\Attendance\CustomFieldBuilderService;
use App\Services\Attendance\PolicyManagementService;
use App\Services\Organization\DelegationService;
use App\Services\Organization\UnitHierarchyService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class ApprovalExecutionService
{
    public const APPROVE_ALL_UNITS_PERMISSION = 'leave.approve_all_units';

    public function __construct(
        private readonly WorkflowDefinitionService $workflowDefinitionService,
        private readonly PolicyManagementService $policyManagementService,
        private readonly CustomFieldBuilderService $customFieldBuilderService,
        private readonly DelegationService $delegationService,
        private readonly UnitHierarchyService $unitHierarchyService,
        private readonly AttendanceAbsenceService $attendanceAbsenceService,
        private readonly AttendanceOverrideService $attendanceOverrideService,
        private readonly DocumentOcrService $documentOcrService,
    ) {}

    public function resolveActiveMemberForUser(User $user): Member
    {
        $member = Member::findActiveForUser($user);

        if (! $member instanceof Member) {
            throw ValidationException::withMessages([
                'member' => 'Akun Anda belum terhubung sebagai pegawai aktif pada instansi ini.',
            ]);
        }

        return $member;
    }

    /**
     * @param  array{
     *     request_type: string,
     *     start_date: string,
     *     end_date: string,
     *     reason: string,
     *     custom_data?: array<string, mixed>|null,
     * }  $data
     */
    public function submitLeaveRequest(
        Member $requester,
        array $data,
        ?CarbonInterface $at = null,
        ?UploadedFile $attachment = null,
        ?User $actorUser = null,
    ): LeaveRequest {
        if (! $requester->is_active || $requester->status !== 'active') {
            throw ValidationException::withMessages([
                'member' => 'Hanya pegawai aktif yang dapat mengajukan izin atau cuti.',
            ]);
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $startDate = CarbonImmutable::parse($data['start_date'])->startOfDay();
        $endDate = CarbonImmutable::parse($data['end_date'])->startOfDay();

        if ($endDate->lessThan($startDate)) {
            throw ValidationException::withMessages([
                'end_date' => 'Tanggal selesai tidak boleh lebih awal daripada tanggal mulai.',
            ]);
        }

        $policy = $this->policyManagementService->resolvePolicyForMember($requester);
        $rawCustomData = is_array($data['custom_data'] ?? null) ? $data['custom_data'] : [];
        $validatedCustomData = $this->validateCustomFields(
            $policy,
            $rawCustomData,
            (string) $data['request_type'],
        );

        $workflow = $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_LEAVE_REQUEST,
        );

        if (! $workflow instanceof Workflow || $workflow->steps_json === []) {
            throw ValidationException::withMessages([
                'workflow' => 'Belum ada alur persetujuan aktif untuk unit atau instansi Anda.',
            ]);
        }

        $requester->loadMissing(['unit.parent']);

        $attachmentPath = $attachment instanceof UploadedFile
            ? $this->documentOcrService->storeAttachment($attachment, $requester, $now)
            : null;

        try {
            $createdLeave = DB::transaction(function () use (
                $requester,
                $policy,
                $workflow,
                $data,
                $startDate,
                $endDate,
                $validatedCustomData,
                $attachmentPath,
                $now,
            ): LeaveRequest {
                /** @var LeaveRequest $leaveRequest */
                $leaveRequest = LeaveRequest::query()->create([
                    'member_id' => $requester->id,
                    'unit_id' => $requester->unit_id,
                    'policy_id' => $policy?->id,
                    'workflow_id' => $workflow->id,
                    'request_type' => (string) $data['request_type'],
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'total_days' => (int) $startDate->diffInDays($endDate) + 1,
                    'reason' => trim((string) $data['reason']),
                    'custom_data' => $validatedCustomData === [] ? null : $validatedCustomData,
                    'attachment_path' => $attachmentPath,
                    'status' => LeaveRequest::STATUS_PENDING,
                    'current_step' => 1,
                    'submitted_at' => $now,
                ]);

                $this->createApprovalSteps($leaveRequest, $requester, $workflow, $now);

                $firstPending = $leaveRequest->approvals()
                    ->where('status', Approval::STATUS_PENDING)
                    ->orderBy('step_order')
                    ->first();

                if ($firstPending instanceof Approval) {
                    $leaveRequest->update(['current_step' => $firstPending->step_order]);
                } else {
                    $leaveRequest->update([
                        'status' => LeaveRequest::STATUS_APPROVED,
                        'current_step' => count($workflow->steps_json),
                        'decided_at' => $now,
                    ]);
                    $this->attendanceAbsenceService->syncApprovedLeaveRequest($leaveRequest->refresh());
                }

                return $leaveRequest->refresh();
            });

            if ($attachmentPath !== null) {
                $tenant = tenancy()->initialized ? tenancy()->tenant : null;
                $tenantId = $tenant instanceof Tenant ? (string) $tenant->getTenantKey() : null;

                ProcessLeaveDocumentOcrJob::dispatch(
                    leaveRequestId: $createdLeave->id,
                    actorUserId: $actorUser instanceof User ? $actorUser->id : $requester->global_user_id,
                    tenantId: $tenantId,
                )->afterCommit();
            }

            return $createdLeave->refresh()->load([
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code,path,depth,parent_id,leader_member_id',
                'policy:id,name,code,custom_fields_schema',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ]);
        } catch (Throwable $exception) {
            if ($attachmentPath !== null) {
                Storage::disk('local')->delete($attachmentPath);
            }

            throw $exception;
        }
    }

    public function cancelLeaveRequest(Member $actor, LeaveRequest $leaveRequest, ?CarbonInterface $at = null): LeaveRequest
    {
        if ($leaveRequest->member_id !== $actor->id) {
            throw ValidationException::withMessages([
                'leave_request' => 'Anda hanya dapat membatalkan pengajuan milik Anda sendiri.',
            ]);
        }

        if (! in_array($leaveRequest->status, [LeaveRequest::STATUS_PENDING, LeaveRequest::STATUS_DRAFT], true)) {
            throw ValidationException::withMessages([
                'leave_request' => 'Hanya pengajuan berstatus menunggu yang dapat dibatalkan.',
            ]);
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        return DB::transaction(function () use ($leaveRequest, $now): LeaveRequest {
            $leaveRequest->approvals()
                ->where('status', Approval::STATUS_PENDING)
                ->update([
                    'status' => Approval::STATUS_CANCELLED,
                    'decision_notes' => 'Pengajuan dibatalkan oleh pemohon.',
                    'acted_at' => $now,
                ]);

            $leaveRequest->update([
                'status' => LeaveRequest::STATUS_CANCELLED,
                'decided_at' => $now,
            ]);

            return $leaveRequest->refresh();
        });
    }

    /**
     * @param  array{
     *     overtime_date: string,
     *     start_time: string,
     *     end_time: string,
     *     overtime_type: string,
     *     reason: string,
     * }  $data
     */
    public function submitOvertimeRequest(Member $requester, array $data, ?CarbonInterface $at = null): OvertimeRequest
    {
        if (! $requester->is_active || $requester->status !== 'active') {
            throw ValidationException::withMessages([
                'member' => 'Hanya pegawai aktif yang dapat mengajukan lembur.',
            ]);
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $overtimeDate = CarbonImmutable::parse($data['overtime_date'])->startOfDay();
        $startTime = trim($data['start_time']);
        $endTime = trim($data['end_time']);
        $durationMinutes = $this->calculateOvertimeDurationMinutes($overtimeDate, $startTime, $endTime);

        if ($durationMinutes < 15) {
            throw ValidationException::withMessages([
                'end_time' => 'Durasi lembur minimal 15 menit.',
            ]);
        }

        if ($durationMinutes > 12 * 60) {
            throw ValidationException::withMessages([
                'end_time' => 'Durasi lembur maksimal 12 jam (720 menit) per pengajuan.',
            ]);
        }

        $policy = $this->policyManagementService->resolvePolicyForMember($requester);
        $workflow = $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_OVERTIME_REQUEST,
        ) ?? $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_LEAVE_REQUEST,
        );

        if (! $workflow instanceof Workflow || $workflow->steps_json === []) {
            throw ValidationException::withMessages([
                'workflow' => 'Belum ada alur persetujuan aktif untuk pengajuan lembur di unit atau instansi Anda.',
            ]);
        }

        $requester->loadMissing(['unit.parent']);

        return DB::transaction(function () use (
            $requester,
            $policy,
            $workflow,
            $data,
            $overtimeDate,
            $startTime,
            $endTime,
            $durationMinutes,
            $now,
        ): OvertimeRequest {
            /** @var OvertimeRequest $overtimeRequest */
            $overtimeRequest = OvertimeRequest::query()->create([
                'member_id' => $requester->id,
                'unit_id' => $requester->unit_id,
                'policy_id' => $policy?->id,
                'workflow_id' => $workflow->id,
                'overtime_date' => $overtimeDate->toDateString(),
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_minutes' => $durationMinutes,
                'overtime_type' => (string) $data['overtime_type'],
                'reason' => trim($data['reason']),
                'status' => OvertimeRequest::STATUS_PENDING,
                'current_step' => 1,
                'submitted_at' => $now,
            ]);

            $this->createApprovalSteps($overtimeRequest, $requester, $workflow, $now);

            $firstPending = $overtimeRequest->approvals()
                ->where('status', Approval::STATUS_PENDING)
                ->orderBy('step_order')
                ->first();

            if ($firstPending instanceof Approval) {
                $overtimeRequest->update(['current_step' => $firstPending->step_order]);
            } else {
                $overtimeRequest->update([
                    'status' => OvertimeRequest::STATUS_APPROVED,
                    'approved_minutes' => $durationMinutes,
                    'current_step' => count($workflow->steps_json),
                    'decided_at' => $now,
                ]);
                $this->syncApprovedOvertimeToAttendance($overtimeRequest->refresh());
            }

            return $overtimeRequest->refresh()->load([
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ]);
        });
    }

    public function cancelOvertimeRequest(Member $actor, OvertimeRequest $overtimeRequest, ?CarbonInterface $at = null): OvertimeRequest
    {
        if ($overtimeRequest->member_id !== $actor->id) {
            throw ValidationException::withMessages([
                'overtime_request' => 'Anda hanya dapat membatalkan pengajuan lembur milik Anda sendiri.',
            ]);
        }

        if (! in_array($overtimeRequest->status, [OvertimeRequest::STATUS_PENDING, OvertimeRequest::STATUS_DRAFT], true)) {
            throw ValidationException::withMessages([
                'overtime_request' => 'Hanya pengajuan lembur berstatus menunggu yang dapat dibatalkan.',
            ]);
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        return DB::transaction(function () use ($overtimeRequest, $now): OvertimeRequest {
            $overtimeRequest->approvals()
                ->where('status', Approval::STATUS_PENDING)
                ->update([
                    'status' => Approval::STATUS_CANCELLED,
                    'decision_notes' => 'Pengajuan lembur dibatalkan oleh pemohon.',
                    'acted_at' => $now,
                ]);

            $overtimeRequest->update([
                'status' => OvertimeRequest::STATUS_CANCELLED,
                'decided_at' => $now,
            ]);

            return $overtimeRequest->refresh();
        });
    }

    /**
     * @return array{
     *     current_member: array<string, mixed>|null,
     *     overtime_requests: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         pending: int,
     *         approved: int,
     *         approved_minutes: int,
     *     },
     *     resolved_workflow: array<string, mixed>|null,
     *     overtime_type_options: array<int, array{value: string, label: string}>,
     * }
     */
    public function getOvertimeWorkspaceData(
        ?Member $requester,
        ?string $status = null,
        ?string $search = null,
    ): array {
        if (! $requester instanceof Member) {
            return [
                'current_member' => null,
                'overtime_requests' => [],
                'summary' => [
                    'total' => 0,
                    'pending' => 0,
                    'approved' => 0,
                    'approved_minutes' => 0,
                ],
                'resolved_workflow' => null,
                'overtime_type_options' => $this->overtimeTypeOptions(),
            ];
        }

        $requester->loadMissing('unit:id,name,code');

        $allRequests = OvertimeRequest::query()
            ->where('member_id', $requester->id)
            ->with([
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ])
            ->orderByDesc('overtime_date')
            ->orderByDesc('id')
            ->get();

        $total = $allRequests->count();
        $pending = $allRequests->where('status', OvertimeRequest::STATUS_PENDING)->count();
        $approvedCollection = $allRequests->where('status', OvertimeRequest::STATUS_APPROVED);
        $approved = $approvedCollection->count();
        $approvedMinutes = (int) $approvedCollection->sum(
            static fn (OvertimeRequest $item): int => $item->approved_minutes ?? $item->duration_minutes,
        );

        $filtered = $allRequests;

        if ($status !== null && $status !== 'all') {
            $filtered = $filtered->where('status', $status);
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (OvertimeRequest $item) use ($term): bool {
                $reason = strtolower($item->reason);
                $type = strtolower($item->overtime_type);
                $dateStr = $item->overtime_date->toDateString();

                return str_contains($reason, $term)
                    || str_contains($type, $term)
                    || str_contains($dateStr, $term);
            });
        }

        $workflow = $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_OVERTIME_REQUEST,
        ) ?? $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_LEAVE_REQUEST,
        );

        $roleNames = Role::query()->pluck('name', 'id')->all();

        return [
            'current_member' => [
                'id' => $requester->id,
                'name' => $requester->name,
                'nip' => $requester->nip,
                'position' => $requester->position,
                'unit_name' => $requester->unit?->name,
            ],
            'overtime_requests' => $filtered->values()->map(
                fn (OvertimeRequest $item): array => $this->formatOvertimeRequest($item),
            )->all(),
            'summary' => [
                'total' => $total,
                'pending' => $pending,
                'approved' => $approved,
                'approved_minutes' => $approvedMinutes,
            ],
            'resolved_workflow' => $workflow instanceof Workflow ? [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'code' => $workflow->code,
                'steps' => array_map(static function (array $step) use ($roleNames): array {
                    $roleId = is_string($step['approver_role_id'] ?? null) ? $step['approver_role_id'] : null;

                    return [
                        'step' => (int) ($step['step'] ?? 1),
                        'name' => (string) ($step['name'] ?? ''),
                        'approver_type' => (string) ($step['approver_type'] ?? Workflow::APPROVER_UNIT_LEADER),
                        'approver_role_name' => $roleId !== null ? ($roleNames[$roleId] ?? null) : null,
                        'allow_delegation' => (bool) ($step['allow_delegation'] ?? true),
                    ];
                }, $workflow->steps_json),
            ] : null,
            'overtime_type_options' => $this->overtimeTypeOptions(),
        ];
    }

    /**
     * @param  array{
     *     attendance_date: string,
     *     correction_type: string,
     *     requested_check_in_time?: string|null,
     *     requested_check_out_time?: string|null,
     *     requested_status?: string|null,
     *     reason: string,
     * }  $data
     */
    public function submitCorrectionRequest(
        Member $requester,
        array $data,
        ?CarbonInterface $at = null,
    ): AttendanceCorrectionRequest {
        if (! $requester->is_active || $requester->status !== 'active') {
            throw ValidationException::withMessages([
                'member' => 'Hanya pegawai aktif yang dapat mengajukan koreksi presensi.',
            ]);
        }

        $checkInTime = is_string($data['requested_check_in_time'] ?? null) && trim($data['requested_check_in_time']) !== ''
            ? trim($data['requested_check_in_time'])
            : null;
        $checkOutTime = is_string($data['requested_check_out_time'] ?? null) && trim($data['requested_check_out_time']) !== ''
            ? trim($data['requested_check_out_time'])
            : null;
        $requestedStatus = is_string($data['requested_status'] ?? null) && trim($data['requested_status']) !== ''
            ? trim($data['requested_status'])
            : null;

        if ($checkInTime === null && $checkOutTime === null && $requestedStatus === null) {
            throw ValidationException::withMessages([
                'requested_check_in_time' => 'Isi minimal satu perubahan (jam masuk, jam pulang, atau status kehadiran).',
            ]);
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $attendanceDate = CarbonImmutable::parse($data['attendance_date'])->startOfDay();
        $dateString = $attendanceDate->toDateString();

        $existingAttendance = Attendance::query()
            ->where('member_id', $requester->id)
            ->whereDate('attendance_date', $dateString)
            ->first();

        $policy = $this->policyManagementService->resolvePolicyForMember($requester);
        $workflow = $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_ATTENDANCE_CORRECTION,
        ) ?? $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_LEAVE_REQUEST,
        );

        if (! $workflow instanceof Workflow || $workflow->steps_json === []) {
            throw ValidationException::withMessages([
                'workflow' => 'Belum ada alur persetujuan aktif untuk koreksi presensi di unit atau instansi Anda.',
            ]);
        }

        $requester->loadMissing(['unit.parent']);

        return DB::transaction(function () use (
            $requester,
            $existingAttendance,
            $policy,
            $workflow,
            $data,
            $dateString,
            $checkInTime,
            $checkOutTime,
            $requestedStatus,
            $now,
        ): AttendanceCorrectionRequest {
            /** @var AttendanceCorrectionRequest $correctionRequest */
            $correctionRequest = AttendanceCorrectionRequest::query()->create([
                'member_id' => $requester->id,
                'unit_id' => $requester->unit_id,
                'policy_id' => $policy?->id,
                'workflow_id' => $workflow->id,
                'attendance_id' => $existingAttendance?->id,
                'attendance_date' => $dateString,
                'correction_type' => (string) $data['correction_type'],
                'requested_check_in_time' => $checkInTime,
                'requested_check_out_time' => $checkOutTime,
                'requested_status' => $requestedStatus,
                'reason' => trim((string) $data['reason']),
                'status' => AttendanceCorrectionRequest::STATUS_PENDING,
                'current_step' => 1,
                'submitted_at' => $now,
            ]);

            $this->createApprovalSteps($correctionRequest, $requester, $workflow, $now);

            $firstPending = $correctionRequest->approvals()
                ->where('status', Approval::STATUS_PENDING)
                ->orderBy('step_order')
                ->first();

            if ($firstPending instanceof Approval) {
                $correctionRequest->update(['current_step' => $firstPending->step_order]);
            } else {
                $correctionRequest->update([
                    'status' => AttendanceCorrectionRequest::STATUS_APPROVED,
                    'current_step' => count($workflow->steps_json),
                    'decided_at' => $now,
                ]);
                $this->applyApprovedCorrectionToAttendance($correctionRequest->refresh(), $requester);
            }

            return $correctionRequest->refresh()->load([
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ]);
        });
    }

    public function cancelCorrectionRequest(
        Member $actor,
        AttendanceCorrectionRequest $correctionRequest,
        ?CarbonInterface $at = null,
    ): AttendanceCorrectionRequest {
        if ($correctionRequest->member_id !== $actor->id) {
            throw ValidationException::withMessages([
                'correction_request' => 'Anda hanya dapat membatalkan pengajuan koreksi milik Anda sendiri.',
            ]);
        }

        if (! in_array($correctionRequest->status, [AttendanceCorrectionRequest::STATUS_PENDING, AttendanceCorrectionRequest::STATUS_DRAFT], true)) {
            throw ValidationException::withMessages([
                'correction_request' => 'Hanya pengajuan koreksi berstatus menunggu yang dapat dibatalkan.',
            ]);
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        return DB::transaction(function () use ($correctionRequest, $now): AttendanceCorrectionRequest {
            $correctionRequest->approvals()
                ->where('status', Approval::STATUS_PENDING)
                ->update([
                    'status' => Approval::STATUS_CANCELLED,
                    'decision_notes' => 'Pengajuan koreksi presensi dibatalkan oleh pemohon.',
                    'acted_at' => $now,
                ]);

            $correctionRequest->update([
                'status' => AttendanceCorrectionRequest::STATUS_CANCELLED,
                'decided_at' => $now,
            ]);

            return $correctionRequest->refresh();
        });
    }

    /**
     * @return array{
     *     current_member: array<string, mixed>|null,
     *     correction_requests: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         pending: int,
     *         approved: int,
     *         rejected: int,
     *     },
     *     resolved_workflow: array<string, mixed>|null,
     *     correction_type_options: array<int, array{value: string, label: string}>,
     * }
     */
    public function getCorrectionWorkspaceData(
        ?Member $requester,
        ?string $status = null,
        ?string $search = null,
    ): array {
        if (! $requester instanceof Member) {
            return [
                'current_member' => null,
                'correction_requests' => [],
                'summary' => [
                    'total' => 0,
                    'pending' => 0,
                    'approved' => 0,
                    'rejected' => 0,
                ],
                'resolved_workflow' => null,
                'correction_type_options' => $this->correctionTypeOptions(),
            ];
        }

        $requester->loadMissing('unit:id,name,code');

        $allRequests = AttendanceCorrectionRequest::query()
            ->where('member_id', $requester->id)
            ->with([
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ])
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->get();

        $total = $allRequests->count();
        $pending = $allRequests->where('status', AttendanceCorrectionRequest::STATUS_PENDING)->count();
        $approved = $allRequests->where('status', AttendanceCorrectionRequest::STATUS_APPROVED)->count();
        $rejected = $allRequests->where('status', AttendanceCorrectionRequest::STATUS_REJECTED)->count();

        $filtered = $allRequests;

        if ($status !== null && $status !== 'all') {
            $filtered = $filtered->where('status', $status);
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (AttendanceCorrectionRequest $item) use ($term): bool {
                return str_contains(strtolower($item->reason), $term)
                    || str_contains(strtolower($item->correction_type), $term)
                    || str_contains($item->attendance_date->toDateString(), $term);
            });
        }

        $workflow = $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_ATTENDANCE_CORRECTION,
        ) ?? $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_LEAVE_REQUEST,
        );

        $roleNames = Role::query()->pluck('name', 'id')->all();

        return [
            'current_member' => [
                'id' => $requester->id,
                'name' => $requester->name,
                'nip' => $requester->nip,
                'position' => $requester->position,
                'unit_name' => $requester->unit?->name,
            ],
            'correction_requests' => $filtered->values()->map(
                fn (AttendanceCorrectionRequest $item): array => $this->formatCorrectionRequest($item),
            )->all(),
            'summary' => [
                'total' => $total,
                'pending' => $pending,
                'approved' => $approved,
                'rejected' => $rejected,
            ],
            'resolved_workflow' => $workflow instanceof Workflow ? [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'code' => $workflow->code,
                'steps' => array_map(static function (array $step) use ($roleNames): array {
                    $roleId = is_string($step['approver_role_id'] ?? null) ? $step['approver_role_id'] : null;

                    return [
                        'step' => (int) ($step['step'] ?? 1),
                        'name' => (string) ($step['name'] ?? ''),
                        'approver_type' => (string) ($step['approver_type'] ?? Workflow::APPROVER_UNIT_LEADER),
                        'approver_role_name' => $roleId !== null ? ($roleNames[$roleId] ?? null) : null,
                        'allow_delegation' => (bool) ($step['allow_delegation'] ?? true),
                    ];
                }, $workflow->steps_json),
            ] : null,
            'correction_type_options' => $this->correctionTypeOptions(),
        ];
    }

    public function processDecision(
        Member $actor,
        Approval $approval,
        string $action,
        ?string $notes = null,
        ?CarbonInterface $at = null,
    ): Approval {
        if (! in_array($action, ['approve', 'reject'], true)) {
            throw ValidationException::withMessages([
                'action' => 'Tindakan persetujuan harus berupa approve atau reject.',
            ]);
        }

        $trimmedNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
        if ($action === 'reject' && ($trimmedNotes === null || mb_strlen($trimmedNotes) < 3)) {
            throw ValidationException::withMessages([
                'decision_notes' => 'Alasan penolakan wajib diisi minimal 3 karakter.',
            ]);
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        return DB::transaction(function () use ($actor, $approval, $action, $trimmedNotes, $now): Approval {
            $freshApproval = Approval::query()
                ->with(['workflow', 'approvable'])
                ->lockForUpdate()
                ->findOrFail($approval->id);

            $authorization = $this->canMemberActOnApproval($actor, $freshApproval, $now);

            if (! $authorization['authorized']) {
                throw ValidationException::withMessages([
                    'decision' => $authorization['reason'] ?? 'Anda tidak berwenang memproses langkah persetujuan ini.',
                ]);
            }

            $freshApproval->update([
                'status' => $action === 'approve' ? Approval::STATUS_APPROVED : Approval::STATUS_REJECTED,
                'acted_by_member_id' => $actor->id,
                'delegation_id' => $authorization['delegation']?->id,
                'decision_notes' => $trimmedNotes,
                'acted_at' => $now,
            ]);

            $approvable = $freshApproval->approvable;

            if ($approvable instanceof LeaveRequest) {
                $this->advanceLeaveRequestAfterDecision($approvable, $freshApproval, $action, $now);
            } elseif ($approvable instanceof OvertimeRequest) {
                $this->advanceOvertimeRequestAfterDecision($approvable, $freshApproval, $action, $now);
            } elseif ($approvable instanceof AttendanceCorrectionRequest) {
                $this->advanceCorrectionRequestAfterDecision($approvable, $freshApproval, $action, $actor, $now);
            }

            return $freshApproval->refresh()->load([
                'workflow:id,name,code,steps_json',
                'assignedMember:id,name,nip,position',
                'actedByMember:id,name,nip,position',
                'delegation:id,from_member_id,to_member_id,unit_id',
                'delegation.fromMember:id,name',
                'approverRole:id,name',
                'approvable',
            ]);
        });
    }

    /**
     * @return array{
     *     authorized: bool,
     *     via_delegation: bool,
     *     via_all_units_permission: bool,
     *     delegation: Delegation|null,
     *     reason: string|null,
     * }
     */
    public function canMemberActOnApproval(
        Member $actor,
        Approval $approval,
        ?CarbonInterface $at = null,
        ?bool $hasApproveAllUnitsPermission = null,
    ): array {
        if (! $actor->is_active || $actor->status !== 'active') {
            return $this->deny('Keanggotaan Anda tidak aktif pada instansi ini.');
        }

        if ($approval->status !== Approval::STATUS_PENDING) {
            return $this->deny('Langkah persetujuan ini sudah diproses atau dibatalkan.');
        }

        $point = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $approval->loadMissing(['workflow', 'approvable']);
        $approvable = $approval->approvable;

        if (
            $approvable instanceof LeaveRequest
            || $approvable instanceof OvertimeRequest
            || $approvable instanceof AttendanceCorrectionRequest
        ) {
            if ($approvable->status !== LeaveRequest::STATUS_PENDING) {
                return $this->deny('Pengajuan ini sudah tidak berstatus menunggu keputusan.');
            }

            if ($approval->step_order !== $approvable->current_step) {
                return $this->deny('Langkah persetujuan ini belum aktif menunggu giliran.');
            }

            if ($approvable->member_id === $actor->id) {
                return $this->deny('Anda tidak dapat menyetujui atau menolak pengajuan Anda sendiri.');
            }

            $approvable->loadMissing('member:id,unit_id');
            $targetUnitId = $approvable->unit_id ?? $approvable->member->unit_id;
        } else {
            $targetUnitId = null;
        }

        $authorization = $this->resolveStepAuthorization($actor, $approval, $targetUnitId, $point);

        if ($authorization['authorized']) {
            return $authorization;
        }

        $canApproveAllUnits = $hasApproveAllUnitsPermission ?? $this->memberCanApproveAllUnits($actor);

        if ($approvable instanceof LeaveRequest && $canApproveAllUnits) {
            return $this->allowViaAllUnitsPermission();
        }

        return $authorization;
    }

    public function memberCanApproveAllUnits(Member $member, ?User $actorUser = null): bool
    {
        $user = $actorUser;

        if (! $user instanceof User && $member->global_user_id > 0) {
            $user = User::query()->find($member->global_user_id);
        }

        if (! $user instanceof User) {
            return false;
        }

        return $user->can(self::APPROVE_ALL_UNITS_PERMISSION);
    }

    public function canMemberAccessLeaveAttachment(
        Member $actor,
        LeaveRequest $leaveRequest,
        ?User $actorUser = null,
        ?CarbonInterface $at = null,
    ): bool {
        if (! $actor->is_active || $actor->status !== 'active') {
            return false;
        }

        if ($leaveRequest->member_id === $actor->id) {
            return true;
        }

        if ($this->memberCanApproveAllUnits($actor, $actorUser)) {
            return true;
        }

        $leaveRequest->loadMissing(['approvals', 'member:id,unit_id']);

        foreach ($leaveRequest->approvals as $step) {
            if ($step->assigned_member_id === $actor->id || $step->acted_by_member_id === $actor->id) {
                return true;
            }

            if ($step->approver_role_id !== null && $this->memberHasRole($actor, $step->approver_role_id)) {
                return true;
            }
        }

        $targetUnitId = $leaveRequest->unit_id ?? $leaveRequest->member->unit_id;
        $targetUnit = $targetUnitId !== null ? Unit::query()->find($targetUnitId) : null;

        if ($targetUnit instanceof Unit) {
            if ($this->leadsUnitDirectlyOrAncestor($actor, $targetUnit)) {
                return true;
            }

            $point = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
            $delegation = $this->findActiveDelegationForScope($actor, $targetUnit, $point);

            if ($delegation instanceof Delegation) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *     current_member: array<string, mixed>|null,
     *     items: array<int, array<string, mixed>>,
     *     summary: array{
     *         pending_count: int,
     *         delegated_pending_count: int,
     *         approved_by_me: int,
     *         rejected_by_me: int,
     *     },
     *     active_delegations: array<int, array<string, mixed>>,
     *     request_type_options: array<int, array{value: string, label: string}>,
     * }
     */
    public function getInboxData(
        ?Member $actor,
        string $tab = 'pending',
        ?string $search = null,
        ?string $requestType = null,
        ?CarbonInterface $at = null,
    ): array {
        $point = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        if (! $actor instanceof Member) {
            return [
                'current_member' => null,
                'items' => [],
                'summary' => [
                    'pending_count' => 0,
                    'delegated_pending_count' => 0,
                    'approved_by_me' => 0,
                    'rejected_by_me' => 0,
                ],
                'active_delegations' => [],
                'request_type_options' => $this->approvalRequestTypeOptions(),
            ];
        }

        $actor->loadMissing('unit:id,name,code');
        $canApproveAllUnits = $this->memberCanApproveAllUnits($actor);

        $pendingCandidates = Approval::query()
            ->where('status', Approval::STATUS_PENDING)
            ->whereIn('approvable_type', [
                LeaveRequest::class,
                OvertimeRequest::class,
                AttendanceCorrectionRequest::class,
            ])
            ->with($this->approvalInboxRelations())
            ->orderBy('created_at')
            ->get();

        $this->loadLeaveApprovableRelations($pendingCandidates);

        /** @var array<int, array{approval: Approval, via_delegation: bool, via_all_units_permission: bool, delegation: Delegation|null}> $actionablePending */
        $actionablePending = [];
        $delegatedPendingCount = 0;

        foreach ($pendingCandidates as $candidate) {
            $auth = $this->canMemberActOnApproval($actor, $candidate, $point, $canApproveAllUnits);
            if (! $auth['authorized']) {
                continue;
            }

            if ($auth['via_delegation']) {
                $delegatedPendingCount++;
            }

            $actionablePending[] = [
                'approval' => $candidate,
                'via_delegation' => $auth['via_delegation'],
                'via_all_units_permission' => $auth['via_all_units_permission'],
                'delegation' => $auth['delegation'],
            ];
        }

        $historyApprovals = Approval::query()
            ->where('acted_by_member_id', $actor->id)
            ->whereIn('status', [Approval::STATUS_APPROVED, Approval::STATUS_REJECTED])
            ->whereIn('approvable_type', [
                LeaveRequest::class,
                OvertimeRequest::class,
                AttendanceCorrectionRequest::class,
            ])
            ->with($this->approvalInboxRelations())
            ->orderByDesc('acted_at')
            ->get();

        $this->loadLeaveApprovableRelations($historyApprovals);

        $approvedByMe = $historyApprovals->where('status', Approval::STATUS_APPROVED)->count();
        $rejectedByMe = $historyApprovals->where('status', Approval::STATUS_REJECTED)->count();

        $items = $tab === 'history'
            ? $historyApprovals->map(fn (Approval $approval): array => $this->formatInboxApproval(
                $approval,
                $approval->delegation instanceof Delegation,
                $approval->delegation,
                false,
                false,
            ))->values()->all()
            : array_map(fn (array $entry): array => $this->formatInboxApproval(
                $entry['approval'],
                $entry['via_delegation'],
                $entry['delegation'],
                true,
                $entry['via_all_units_permission'],
            ), $actionablePending);

        if ($requestType !== null && $requestType !== 'all') {
            $items = array_values(array_filter(
                $items,
                static fn (array $item): bool => $item['leave_request']['request_type'] === $requestType,
            ));
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $items = array_values(array_filter($items, static function (array $item) use ($term): bool {
                $leave = $item['leave_request'];
                $haystacks = [
                    strtolower((string) $leave['member']['name']),
                    strtolower((string) ($leave['member']['nip'] ?? '')),
                    strtolower((string) ($leave['unit']['name'] ?? '')),
                    strtolower((string) ($leave['reason'] ?? '')),
                    strtolower((string) $item['step_name']),
                ];

                foreach ($haystacks as $value) {
                    if ($value !== '' && str_contains($value, $term)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        $activeDelegations = $this->delegationService->getActiveDelegationsForReceiver($actor, $point)
            ->loadMissing(['fromMember:id,name,position', 'unit:id,name,code'])
            ->map(static fn (Delegation $delegation): array => [
                'id' => $delegation->id,
                'from_member_name' => $delegation->fromMember->name,
                'from_member_position' => $delegation->fromMember->position,
                'unit_name' => $delegation->unit->name,
                'ends_at' => $delegation->ends_at->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'current_member' => [
                'id' => $actor->id,
                'name' => $actor->name,
                'nip' => $actor->nip,
                'position' => $actor->position,
                'unit_name' => $actor->unit?->name,
                'can_approve_all_units' => $canApproveAllUnits,
            ],
            'items' => $items,
            'summary' => [
                'pending_count' => count($actionablePending),
                'delegated_pending_count' => $delegatedPendingCount,
                'approved_by_me' => $approvedByMe,
                'rejected_by_me' => $rejectedByMe,
            ],
            'active_delegations' => $activeDelegations,
            'request_type_options' => $this->approvalRequestTypeOptions(),
        ];
    }

    /**
     * @return array{
     *     current_member: array<string, mixed>|null,
     *     leave_requests: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         pending: int,
     *         approved: int,
     *         rejected: int,
     *     },
     *     active_policy: array<string, mixed>|null,
     *     resolved_workflow: array<string, mixed>|null,
     *     request_type_options: array<int, array{value: string, label: string}>,
     * }
     */
    public function getLeaveWorkspaceData(
        ?Member $requester,
        ?string $status = null,
        ?string $search = null,
    ): array {
        if (! $requester instanceof Member) {
            return [
                'current_member' => null,
                'leave_requests' => [],
                'summary' => [
                    'total' => 0,
                    'pending' => 0,
                    'approved' => 0,
                    'rejected' => 0,
                ],
                'active_policy' => null,
                'resolved_workflow' => null,
                'request_type_options' => $this->leaveRequestTypeOptions(),
            ];
        }

        $requester->loadMissing('unit:id,name,code');

        $allRequests = LeaveRequest::query()
            ->where('member_id', $requester->id)
            ->with([
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'policy:id,name,code,custom_fields_schema',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ])
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get();

        $total = $allRequests->count();
        $pending = $allRequests->where('status', LeaveRequest::STATUS_PENDING)->count();
        $approved = $allRequests->where('status', LeaveRequest::STATUS_APPROVED)->count();
        $rejected = $allRequests->where('status', LeaveRequest::STATUS_REJECTED)->count();

        $filtered = $allRequests;

        if ($status !== null && $status !== 'all') {
            $filtered = $filtered->where('status', $status);
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (LeaveRequest $leave) use ($term): bool {
                $reason = strtolower((string) ($leave->reason ?? ''));
                $type = strtolower($leave->request_type);
                $workflowName = strtolower((string) ($leave->workflow->name ?? ''));

                return str_contains($reason, $term)
                    || str_contains($type, $term)
                    || str_contains($workflowName, $term);
            });
        }

        $policy = $this->policyManagementService->resolvePolicyForMember($requester);
        $workflow = $this->workflowDefinitionService->resolveWorkflowForMember(
            $requester,
            Workflow::TARGET_LEAVE_REQUEST,
        );

        $roleNames = Role::query()->pluck('name', 'id')->all();

        $customFields = $policy instanceof AttendancePolicy && is_array($policy->custom_fields_schema)
            ? $this->customFieldBuilderService->normalizeFields($policy->custom_fields_schema)
            : [];

        return [
            'current_member' => [
                'id' => $requester->id,
                'name' => $requester->name,
                'nip' => $requester->nip,
                'position' => $requester->position,
                'unit_name' => $requester->unit?->name,
            ],
            'leave_requests' => $filtered->values()->map(
                fn (LeaveRequest $leave): array => $this->formatLeaveRequest($leave),
            )->all(),
            'summary' => [
                'total' => $total,
                'pending' => $pending,
                'approved' => $approved,
                'rejected' => $rejected,
            ],
            'active_policy' => $policy instanceof AttendancePolicy ? [
                'id' => $policy->id,
                'name' => $policy->name,
                'code' => $policy->code,
                'custom_fields_schema' => $customFields,
            ] : null,
            'resolved_workflow' => $workflow instanceof Workflow ? [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'code' => $workflow->code,
                'steps' => array_map(static function (array $step) use ($roleNames): array {
                    $roleId = is_string($step['approver_role_id'] ?? null) ? $step['approver_role_id'] : null;

                    return [
                        'step' => (int) ($step['step'] ?? 1),
                        'name' => (string) ($step['name'] ?? ''),
                        'approver_type' => (string) ($step['approver_type'] ?? Workflow::APPROVER_UNIT_LEADER),
                        'approver_role_name' => $roleId !== null ? ($roleNames[$roleId] ?? null) : null,
                        'allow_delegation' => (bool) ($step['allow_delegation'] ?? true),
                    ];
                }, $workflow->steps_json),
            ] : null,
            'request_type_options' => $this->leaveRequestTypeOptions(),
        ];
    }

    /**
     * @param  array<string, mixed>  $rawCustomData
     * @return array<string, mixed>
     */
    private function validateCustomFields(
        ?AttendancePolicy $policy,
        array $rawCustomData,
        ?string $requestType = null,
    ): array {
        if (! $policy instanceof AttendancePolicy || ! is_array($policy->custom_fields_schema) || $policy->custom_fields_schema === []) {
            return [];
        }

        $normalized = $this->customFieldBuilderService->normalizeFields($policy->custom_fields_schema);
        $scopedFields = $this->customFieldBuilderService->filterFieldsForRequestType($normalized, $requestType);

        if ($scopedFields === []) {
            return [];
        }

        $rules = $this->customFieldBuilderService->buildValidationRules($policy, 'custom_data', $requestType);

        /** @var array{custom_data?: array<string, mixed>} $validated */
        $validated = Validator::make(['custom_data' => $rawCustomData], $rules)->validate();

        return is_array($validated['custom_data'] ?? null) ? $validated['custom_data'] : [];
    }

    private function createApprovalSteps(
        LeaveRequest|OvertimeRequest|AttendanceCorrectionRequest $approvable,
        Member $requester,
        Workflow $workflow,
        CarbonImmutable $now,
    ): void {
        $unit = $requester->unit;
        $parentUnit = $this->resolveParentUnit($unit);

        foreach ($workflow->steps_json as $index => $step) {
            $stepOrder = is_numeric($step['step'] ?? null) ? (int) $step['step'] : ($index + 1);
            $stepName = (string) ($step['name'] ?? "Langkah {$stepOrder}");
            $approverType = (string) ($step['approver_type'] ?? Workflow::APPROVER_UNIT_LEADER);
            $autoSkip = (bool) ($step['auto_skip_if_requester_is_approver'] ?? true);

            $assignedMemberId = null;
            $approverRoleId = null;

            if ($approverType === Workflow::APPROVER_UNIT_LEADER) {
                $assignedMemberId = $unit?->leader_member_id;
            } elseif ($approverType === Workflow::APPROVER_PARENT_UNIT_LEADER) {
                $assignedMemberId = $parentUnit?->leader_member_id;
            } elseif ($approverType === Workflow::APPROVER_ROLE) {
                $approverRoleId = is_string($step['approver_role_id'] ?? null) && $step['approver_role_id'] !== ''
                    ? $step['approver_role_id']
                    : null;
            } elseif ($approverType === Workflow::APPROVER_SPECIFIC_MEMBER) {
                $assignedMemberId = is_numeric($step['approver_member_id'] ?? null)
                    ? (int) $step['approver_member_id']
                    : null;
            }

            $skipReason = null;

            if ($autoSkip && $assignedMemberId !== null && $assignedMemberId === $requester->id) {
                $skipReason = 'Otomatis dilewati karena pemohon merupakan penanggung jawab langkah ini.';
            } elseif ($approverType === Workflow::APPROVER_PARENT_UNIT_LEADER && ! $parentUnit instanceof Unit) {
                $skipReason = 'Otomatis dilewati karena unit pemohon tidak memiliki unit induk.';
            }

            Approval::query()->create([
                'workflow_id' => $workflow->id,
                'approvable_type' => $approvable::class,
                'approvable_id' => $approvable->id,
                'step_order' => $stepOrder,
                'step_name' => $stepName,
                'approver_type' => $approverType,
                'approver_role_id' => $approverRoleId,
                'assigned_member_id' => $assignedMemberId,
                'status' => $skipReason !== null ? Approval::STATUS_SKIPPED : Approval::STATUS_PENDING,
                'decision_notes' => $skipReason,
                'acted_at' => $skipReason !== null ? $now : null,
            ]);
        }
    }

    private function advanceOvertimeRequestAfterDecision(
        OvertimeRequest $overtimeRequest,
        Approval $decidedApproval,
        string $action,
        CarbonImmutable $now,
    ): void {
        if ($action === 'reject') {
            Approval::query()
                ->where('approvable_type', OvertimeRequest::class)
                ->where('approvable_id', $overtimeRequest->id)
                ->where('step_order', '>', $decidedApproval->step_order)
                ->where('status', Approval::STATUS_PENDING)
                ->update([
                    'status' => Approval::STATUS_CANCELLED,
                    'decision_notes' => 'Dibatalkan otomatis karena pengajuan lembur ditolak pada langkah sebelumnya.',
                    'acted_at' => $now,
                ]);

            $overtimeRequest->update([
                'status' => OvertimeRequest::STATUS_REJECTED,
                'decided_at' => $now,
            ]);

            return;
        }

        $nextPending = Approval::query()
            ->where('approvable_type', OvertimeRequest::class)
            ->where('approvable_id', $overtimeRequest->id)
            ->where('status', Approval::STATUS_PENDING)
            ->orderBy('step_order')
            ->first();

        if ($nextPending instanceof Approval) {
            $overtimeRequest->update([
                'current_step' => $nextPending->step_order,
            ]);

            return;
        }

        $overtimeRequest->update([
            'status' => OvertimeRequest::STATUS_APPROVED,
            'approved_minutes' => $overtimeRequest->duration_minutes,
            'decided_at' => $now,
        ]);

        $this->syncApprovedOvertimeToAttendance($overtimeRequest->refresh());
    }

    private function syncApprovedOvertimeToAttendance(OvertimeRequest $overtimeRequest): void
    {
        if ($overtimeRequest->status !== OvertimeRequest::STATUS_APPROVED) {
            return;
        }

        $dateString = $overtimeRequest->overtime_date->toDateString();

        $attendance = Attendance::query()
            ->where('member_id', $overtimeRequest->member_id)
            ->whereDate('attendance_date', $dateString)
            ->first();

        if (! $attendance instanceof Attendance) {
            return;
        }

        $flags = is_array($attendance->integrity_flags) ? $attendance->integrity_flags : [];
        $flags['overtime_approval'] = [
            'overtime_request_id' => $overtimeRequest->id,
            'approved_minutes' => $overtimeRequest->approved_minutes ?? $overtimeRequest->duration_minutes,
            'start_time' => $overtimeRequest->start_time,
            'end_time' => $overtimeRequest->end_time,
            'overtime_type' => $overtimeRequest->overtime_type,
        ];

        Attendance::withoutAuditing(function () use ($attendance, $flags): void {
            $attendance->update([
                'integrity_flags' => $flags,
            ]);
        });

        if ($overtimeRequest->attendance_id !== $attendance->id) {
            $overtimeRequest->update(['attendance_id' => $attendance->id]);
        }
    }

    private function calculateOvertimeDurationMinutes(
        CarbonImmutable $date,
        string $startTime,
        string $endTime,
    ): int {
        $start = CarbonImmutable::parse("{$date->toDateString()} {$startTime}");
        $end = CarbonImmutable::parse("{$date->toDateString()} {$endTime}");

        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        return max(0, (int) $start->diffInMinutes($end));
    }

    private function advanceCorrectionRequestAfterDecision(
        AttendanceCorrectionRequest $correctionRequest,
        Approval $decidedApproval,
        string $action,
        Member $actor,
        CarbonImmutable $now,
    ): void {
        if ($action === 'reject') {
            Approval::query()
                ->where('approvable_type', AttendanceCorrectionRequest::class)
                ->where('approvable_id', $correctionRequest->id)
                ->where('step_order', '>', $decidedApproval->step_order)
                ->where('status', Approval::STATUS_PENDING)
                ->update([
                    'status' => Approval::STATUS_CANCELLED,
                    'decision_notes' => 'Dibatalkan otomatis karena pengajuan koreksi ditolak pada langkah sebelumnya.',
                    'acted_at' => $now,
                ]);

            $correctionRequest->update([
                'status' => AttendanceCorrectionRequest::STATUS_REJECTED,
                'decided_at' => $now,
            ]);

            return;
        }

        $nextPending = Approval::query()
            ->where('approvable_type', AttendanceCorrectionRequest::class)
            ->where('approvable_id', $correctionRequest->id)
            ->where('status', Approval::STATUS_PENDING)
            ->orderBy('step_order')
            ->first();

        if ($nextPending instanceof Approval) {
            $correctionRequest->update([
                'current_step' => $nextPending->step_order,
            ]);

            return;
        }

        $correctionRequest->update([
            'status' => AttendanceCorrectionRequest::STATUS_APPROVED,
            'decided_at' => $now,
        ]);

        $this->applyApprovedCorrectionToAttendance($correctionRequest->refresh(), $actor);
    }

    private function applyApprovedCorrectionToAttendance(
        AttendanceCorrectionRequest $correction,
        ?Member $approverMember = null,
    ): void {
        if ($correction->status !== AttendanceCorrectionRequest::STATUS_APPROVED) {
            return;
        }

        $attendance = $this->attendanceOverrideService->override(
            payload: [
                'attendance_id' => $correction->attendance_id,
                'member_id' => $correction->member_id,
                'attendance_date' => $correction->attendance_date->toDateString(),
                'status' => $correction->requested_status ?? Attendance::STATUS_PRESENT,
                'check_in_time' => $correction->requested_check_in_time,
                'check_out_time' => $correction->requested_check_out_time,
                'reason' => "Koreksi presensi disetujui (#{$correction->id}): {$correction->reason}",
            ],
            actorMember: $approverMember,
        );

        if ($correction->attendance_id !== $attendance->id) {
            $correction->update(['attendance_id' => $attendance->id]);
        }
    }

    private function advanceLeaveRequestAfterDecision(
        LeaveRequest $leaveRequest,
        Approval $decidedApproval,
        string $action,
        CarbonImmutable $now,
    ): void {
        if ($action === 'reject') {
            Approval::query()
                ->where('approvable_type', LeaveRequest::class)
                ->where('approvable_id', $leaveRequest->id)
                ->where('step_order', '>', $decidedApproval->step_order)
                ->where('status', Approval::STATUS_PENDING)
                ->update([
                    'status' => Approval::STATUS_CANCELLED,
                    'decision_notes' => 'Dibatalkan otomatis karena pengajuan ditolak pada langkah sebelumnya.',
                    'acted_at' => $now,
                ]);

            $leaveRequest->update([
                'status' => LeaveRequest::STATUS_REJECTED,
                'decided_at' => $now,
            ]);

            return;
        }

        $nextPending = Approval::query()
            ->where('approvable_type', LeaveRequest::class)
            ->where('approvable_id', $leaveRequest->id)
            ->where('status', Approval::STATUS_PENDING)
            ->orderBy('step_order')
            ->first();

        if ($nextPending instanceof Approval) {
            $leaveRequest->update([
                'current_step' => $nextPending->step_order,
            ]);

            return;
        }

        $leaveRequest->update([
            'status' => LeaveRequest::STATUS_APPROVED,
            'decided_at' => $now,
        ]);

        $this->attendanceAbsenceService->syncApprovedLeaveRequest($leaveRequest->refresh());
    }

    /**
     * @return array{
     *     authorized: bool,
     *     via_delegation: bool,
     *     via_all_units_permission: bool,
     *     delegation: Delegation|null,
     *     reason: string|null,
     * }
     */
    private function resolveStepAuthorization(
        Member $actor,
        Approval $approval,
        ?int $targetUnitId,
        CarbonImmutable $point,
    ): array {
        $allowDelegation = $this->isDelegationAllowedForStep($approval);
        $targetUnit = $targetUnitId !== null ? Unit::query()->find($targetUnitId) : null;

        if ($approval->approver_type === Workflow::APPROVER_UNIT_LEADER) {
            return $this->authorizeUnitLeaderStep($actor, $approval, $targetUnit, $allowDelegation, $point);
        }

        if ($approval->approver_type === Workflow::APPROVER_PARENT_UNIT_LEADER) {
            $parentUnit = $this->resolveParentUnit($targetUnit);

            return $this->authorizeUnitLeaderStep($actor, $approval, $parentUnit, $allowDelegation, $point);
        }

        if ($approval->approver_type === Workflow::APPROVER_SPECIFIC_MEMBER) {
            if ($approval->assigned_member_id !== null && $actor->id === $approval->assigned_member_id) {
                return $this->allowDirect();
            }

            if ($allowDelegation && $approval->assigned_member_id !== null) {
                $delegation = $this->findActiveDelegationForScope(
                    actor: $actor,
                    scopeUnit: $targetUnit,
                    point: $point,
                    requiredFromMemberId: $approval->assigned_member_id,
                );

                if ($delegation instanceof Delegation) {
                    return $this->allowViaDelegation($delegation);
                }

                return $this->deny('Anda bukan penanggung jawab yang ditunjuk maupun penerima delegasi aktifnya.');
            }

            return $this->deny(
                $allowDelegation
                    ? 'Anda bukan penanggung jawab yang ditunjuk pada langkah ini.'
                    : 'Langkah persetujuan ini hanya dapat diproses oleh penanggung jawab yang ditunjuk tanpa delegasi.',
            );
        }

        if ($approval->approver_type === Workflow::APPROVER_ROLE) {
            $roleId = $approval->approver_role_id;

            if ($roleId !== null && $this->memberHasRole($actor, $roleId)) {
                return $this->allowDirect();
            }

            if ($allowDelegation && $roleId !== null) {
                $delegation = $this->findActiveDelegationForRole(
                    actor: $actor,
                    scopeUnit: $targetUnit,
                    roleId: $roleId,
                    point: $point,
                );

                if ($delegation instanceof Delegation) {
                    return $this->allowViaDelegation($delegation);
                }
            }

            return $this->deny('Anda tidak memiliki peran atau delegasi aktif yang diperlukan untuk langkah ini.');
        }

        return $this->deny('Tipe approver langkah tidak dikenali.');
    }

    /**
     * @return array{
     *     authorized: bool,
     *     via_delegation: bool,
     *     via_all_units_permission: bool,
     *     delegation: Delegation|null,
     *     reason: string|null,
     * }
     */
    private function authorizeUnitLeaderStep(
        Member $actor,
        Approval $approval,
        ?Unit $scopeUnit,
        bool $allowDelegation,
        CarbonImmutable $point,
    ): array {
        if (! $scopeUnit instanceof Unit) {
            if ($approval->assigned_member_id !== null && $actor->id === $approval->assigned_member_id) {
                return $this->allowDirect();
            }

            return $this->deny('Unit organisasi pengajuan tidak ditemukan untuk memvalidasi wewenang pimpinan.');
        }

        if ($scopeUnit->is_active && $scopeUnit->leader_member_id === $actor->id) {
            return $this->allowDirect();
        }

        // Preserve authority for an ancestor leader if the immediate unit has no assigned leader
        // or if the actor was explicitly resolved at submission time and still leads the hierarchy.
        if (
            ($scopeUnit->leader_member_id === null || $approval->assigned_member_id === $actor->id)
            && $this->leadsUnitDirectlyOrAncestor($actor, $scopeUnit)
        ) {
            return $this->allowDirect();
        }

        $delegation = $this->findActiveDelegationForScope(
            actor: $actor,
            scopeUnit: $scopeUnit,
            point: $point,
            requiredFromMemberId: $scopeUnit->leader_member_id ?? $approval->assigned_member_id,
            requireUnitAuthority: true,
        );

        if ($delegation instanceof Delegation) {
            if (! $allowDelegation) {
                return $this->deny('Langkah persetujuan ini tidak mengizinkan pelaksanaan melalui delegasi.');
            }

            return $this->allowViaDelegation($delegation);
        }

        return $this->deny("Anda tidak memiliki wewenang pimpinan atau delegasi aktif untuk unit \"{$scopeUnit->name}\".");
    }

    private function findActiveDelegationForScope(
        Member $actor,
        ?Unit $scopeUnit,
        CarbonImmutable $point,
        ?int $requiredFromMemberId = null,
        bool $requireUnitAuthority = false,
    ): ?Delegation {
        /** @var Collection<int, Delegation> $delegations */
        $delegations = Delegation::query()
            ->where('to_member_id', $actor->id)
            ->activeAt($point)
            ->with(['unit:id,name,path,depth,leader_member_id,is_active', 'fromMember:id,name,is_active,status'])
            ->orderByDesc('starts_at')
            ->get();

        foreach ($delegations as $delegation) {
            if (! $delegation->fromMember->is_active || $delegation->fromMember->status !== 'active') {
                continue;
            }

            if (! $delegation->unit->is_active) {
                continue;
            }

            if ($scopeUnit instanceof Unit && ! $this->unitCovers($delegation->unit, $scopeUnit)) {
                continue;
            }

            if ($requireUnitAuthority) {
                $isDelegationFromUnitLeader = $delegation->unit->leader_member_id === $delegation->from_member_id;
                $matchesAssigned = $requiredFromMemberId !== null && $delegation->from_member_id === $requiredFromMemberId;

                if (! $isDelegationFromUnitLeader && ! $matchesAssigned) {
                    continue;
                }
            } elseif ($requiredFromMemberId !== null && $delegation->from_member_id !== $requiredFromMemberId) {
                continue;
            }

            return $delegation;
        }

        return null;
    }

    private function findActiveDelegationForRole(
        Member $actor,
        ?Unit $scopeUnit,
        string $roleId,
        CarbonImmutable $point,
    ): ?Delegation {
        $delegations = Delegation::query()
            ->where('to_member_id', $actor->id)
            ->activeAt($point)
            ->with(['unit:id,name,path,depth,is_active', 'fromMember:id,global_user_id,is_active,status'])
            ->orderByDesc('starts_at')
            ->get();

        foreach ($delegations as $delegation) {
            if (! $delegation->fromMember->is_active || $delegation->fromMember->status !== 'active') {
                continue;
            }

            if (! $delegation->unit->is_active) {
                continue;
            }

            if ($scopeUnit instanceof Unit && ! $this->unitCovers($delegation->unit, $scopeUnit)) {
                continue;
            }

            if ($this->memberHasRole($delegation->fromMember, $roleId)) {
                return $delegation;
            }
        }

        return null;
    }

    private function resolveParentUnit(?Unit $unit): ?Unit
    {
        if (! $unit instanceof Unit || $unit->parent_id === null) {
            return null;
        }

        return Unit::query()->find($unit->parent_id);
    }

    private function leadsUnitDirectlyOrAncestor(Member $actor, Unit $targetUnit): bool
    {
        $ancestorIds = $this->unitHierarchyService->ancestorIds($targetUnit, true);

        return Unit::query()
            ->active()
            ->whereIn('id', $ancestorIds)
            ->where('leader_member_id', $actor->id)
            ->exists();
    }

    private function unitCovers(Unit $broadUnit, Unit $targetUnit): bool
    {
        if ($broadUnit->id === $targetUnit->id) {
            return true;
        }

        if ($broadUnit->path === '' || $targetUnit->path === '') {
            return false;
        }

        return str_starts_with($targetUnit->path, $broadUnit->path.'/');
    }

    private function memberHasRole(Member $member, string $roleId): bool
    {
        $user = User::query()->find($member->global_user_id);

        if ($user instanceof User && $user->roles()->where('rbac_roles.id', $roleId)->exists()) {
            return true;
        }

        return $member->roles()->where('rbac_roles.id', $roleId)->exists();
    }

    private function isDelegationAllowedForStep(Approval $approval): bool
    {
        $workflow = $approval->workflow;
        if (! $workflow instanceof Workflow) {
            return true;
        }

        foreach ($workflow->steps_json as $step) {
            $stepOrder = is_numeric($step['step'] ?? null) ? (int) $step['step'] : null;
            if ($stepOrder === $approval->step_order) {
                return (bool) ($step['allow_delegation'] ?? true);
            }
        }

        return true;
    }

    /**
     * @return array{
     *     authorized: bool,
     *     via_delegation: bool,
     *     via_all_units_permission: bool,
     *     delegation: Delegation|null,
     *     reason: string|null,
     * }
     */
    private function allowDirect(): array
    {
        return [
            'authorized' => true,
            'via_delegation' => false,
            'via_all_units_permission' => false,
            'delegation' => null,
            'reason' => null,
        ];
    }

    /**
     * @return array{
     *     authorized: bool,
     *     via_delegation: bool,
     *     via_all_units_permission: bool,
     *     delegation: Delegation|null,
     *     reason: string|null,
     * }
     */
    private function allowViaDelegation(Delegation $delegation): array
    {
        return [
            'authorized' => true,
            'via_delegation' => true,
            'via_all_units_permission' => false,
            'delegation' => $delegation,
            'reason' => null,
        ];
    }

    /**
     * @return array{
     *     authorized: bool,
     *     via_delegation: bool,
     *     via_all_units_permission: bool,
     *     delegation: Delegation|null,
     *     reason: string|null,
     * }
     */
    private function allowViaAllUnitsPermission(): array
    {
        return [
            'authorized' => true,
            'via_delegation' => false,
            'via_all_units_permission' => true,
            'delegation' => null,
            'reason' => null,
        ];
    }

    /**
     * @return array{
     *     authorized: bool,
     *     via_delegation: bool,
     *     via_all_units_permission: bool,
     *     delegation: Delegation|null,
     *     reason: string|null,
     * }
     */
    private function deny(string $reason): array
    {
        return [
            'authorized' => false,
            'via_delegation' => false,
            'via_all_units_permission' => false,
            'delegation' => null,
            'reason' => $reason,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function approvalInboxRelations(): array
    {
        return [
            'workflow:id,name,code,steps_json',
            'assignedMember:id,name,nip,position',
            'actedByMember:id,name,nip,position',
            'delegation:id,from_member_id,to_member_id,unit_id',
            'delegation.fromMember:id,name',
            'approverRole:id,name',
            'approvable',
        ];
    }

    /**
     * @param  Collection<int, Approval>  $approvals
     */
    private function loadLeaveApprovableRelations(Collection $approvals): void
    {
        $approvals->loadMorph('approvable', [
            LeaveRequest::class => [
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'policy:id,name,code,custom_fields_schema',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ],
            OvertimeRequest::class => [
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ],
            AttendanceCorrectionRequest::class => [
                'member:id,name,nip,position,unit_id',
                'unit:id,name,code',
                'workflow:id,name,code,steps_json',
                'approvals.assignedMember:id,name,nip,position',
                'approvals.actedByMember:id,name,nip,position',
                'approvals.delegation:id,from_member_id,to_member_id,unit_id',
                'approvals.delegation.fromMember:id,name',
                'approvals.approverRole:id,name',
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatInboxApproval(
        Approval $approval,
        bool $viaDelegation,
        ?Delegation $delegation,
        bool $canAct,
        bool $viaAllUnitsPermission = false,
    ): array {
        $approvable = $approval->approvable;

        if ($approvable instanceof OvertimeRequest) {
            $formattedOvertime = $this->formatOvertimeRequest($approvable);
            $hours = intdiv($approvable->duration_minutes, 60);
            $mins = $approvable->duration_minutes % 60;
            $durationLabel = $hours > 0
                ? ($mins > 0 ? "{$hours} jam {$mins} mnt" : "{$hours} jam")
                : "{$mins} menit";

            return [
                'id' => $approval->id,
                'step_order' => $approval->step_order,
                'total_steps' => max(1, $approvable->approvals->count()),
                'step_name' => $approval->step_name,
                'approver_type' => $approval->approver_type,
                'status' => $approval->status,
                'decision_notes' => $approval->decision_notes,
                'acted_at' => $approval->acted_at?->toIso8601String(),
                'can_act' => $canAct,
                'via_delegation' => $viaDelegation,
                'via_all_units_permission' => $viaAllUnitsPermission,
                'delegation_from_name' => $delegation instanceof Delegation ? $delegation->fromMember->name : null,
                'approvable_kind' => 'overtime',
                'overtime_request' => $formattedOvertime,
                'leave_request' => [
                    'id' => $approvable->id,
                    'request_type' => 'overtime',
                    'start_date' => $approvable->overtime_date->toDateString(),
                    'end_date' => $approvable->overtime_date->toDateString(),
                    'total_days' => 1,
                    'reason' => "[{$approvable->start_time} - {$approvable->end_time} ({$durationLabel})] {$approvable->reason}",
                    'custom_data' => null,
                    'custom_fields_schema' => [],
                    'status' => $approvable->status,
                    'current_step' => $approvable->current_step,
                    'submitted_at' => $approvable->submitted_at?->toIso8601String(),
                    'decided_at' => $approvable->decided_at?->toIso8601String(),
                    'member' => $formattedOvertime['member'],
                    'unit' => $formattedOvertime['unit'],
                    'workflow_name' => $formattedOvertime['workflow_name'],
                    'approvals' => $formattedOvertime['approvals'],
                ],
            ];
        }

        if ($approvable instanceof AttendanceCorrectionRequest) {
            $formattedCorrection = $this->formatCorrectionRequest($approvable);
            $parts = [];
            if ($approvable->requested_check_in_time !== null) {
                $parts[] = "Masuk {$approvable->requested_check_in_time}";
            }
            if ($approvable->requested_check_out_time !== null) {
                $parts[] = "Pulang {$approvable->requested_check_out_time}";
            }
            if ($approvable->requested_status !== null) {
                $parts[] = "Status {$approvable->requested_status}";
            }
            $summaryPrefix = $parts !== [] ? '['.implode(' · ', $parts).'] ' : '';

            return [
                'id' => $approval->id,
                'step_order' => $approval->step_order,
                'total_steps' => max(1, $approvable->approvals->count()),
                'step_name' => $approval->step_name,
                'approver_type' => $approval->approver_type,
                'status' => $approval->status,
                'decision_notes' => $approval->decision_notes,
                'acted_at' => $approval->acted_at?->toIso8601String(),
                'can_act' => $canAct,
                'via_delegation' => $viaDelegation,
                'via_all_units_permission' => $viaAllUnitsPermission,
                'delegation_from_name' => $delegation instanceof Delegation ? $delegation->fromMember->name : null,
                'approvable_kind' => 'attendance_correction',
                'correction_request' => $formattedCorrection,
                'leave_request' => [
                    'id' => $approvable->id,
                    'request_type' => 'attendance_correction',
                    'start_date' => $approvable->attendance_date->toDateString(),
                    'end_date' => $approvable->attendance_date->toDateString(),
                    'total_days' => 1,
                    'reason' => "{$summaryPrefix}{$approvable->reason}",
                    'custom_data' => null,
                    'custom_fields_schema' => [],
                    'status' => $approvable->status,
                    'current_step' => $approvable->current_step,
                    'submitted_at' => $approvable->submitted_at?->toIso8601String(),
                    'decided_at' => $approvable->decided_at?->toIso8601String(),
                    'member' => $formattedCorrection['member'],
                    'unit' => $formattedCorrection['unit'],
                    'workflow_name' => $formattedCorrection['workflow_name'],
                    'approvals' => $formattedCorrection['approvals'],
                ],
            ];
        }

        /** @var LeaveRequest $leave */
        $leave = $approvable;

        return [
            'id' => $approval->id,
            'step_order' => $approval->step_order,
            'total_steps' => max(1, $leave->approvals->count()),
            'step_name' => $approval->step_name,
            'approver_type' => $approval->approver_type,
            'status' => $approval->status,
            'decision_notes' => $approval->decision_notes,
            'acted_at' => $approval->acted_at?->toIso8601String(),
            'can_act' => $canAct,
            'via_delegation' => $viaDelegation,
            'via_all_units_permission' => $viaAllUnitsPermission,
            'delegation_from_name' => $delegation instanceof Delegation ? $delegation->fromMember->name : null,
            'approvable_kind' => 'leave',
            'leave_request' => $this->formatLeaveRequest($leave),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOvertimeRequest(OvertimeRequest $overtime): array
    {
        return [
            'id' => $overtime->id,
            'overtime_date' => $overtime->overtime_date->toDateString(),
            'start_time' => $overtime->start_time,
            'end_time' => $overtime->end_time,
            'duration_minutes' => $overtime->duration_minutes,
            'approved_minutes' => $overtime->approved_minutes,
            'overtime_type' => $overtime->overtime_type,
            'reason' => $overtime->reason,
            'status' => $overtime->status,
            'current_step' => $overtime->current_step,
            'submitted_at' => $overtime->submitted_at?->toIso8601String(),
            'decided_at' => $overtime->decided_at?->toIso8601String(),
            'member' => [
                'id' => $overtime->member->id,
                'name' => $overtime->member->name,
                'nip' => $overtime->member->nip,
                'position' => $overtime->member->position,
            ],
            'unit' => $overtime->unit instanceof Unit ? [
                'id' => $overtime->unit->id,
                'name' => $overtime->unit->name,
                'code' => $overtime->unit->code,
            ] : null,
            'workflow_name' => $overtime->workflow?->name,
            'approvals' => $overtime->approvals->values()->map(static fn (Approval $step): array => [
                'id' => $step->id,
                'step_order' => $step->step_order,
                'step_name' => $step->step_name,
                'approver_type' => $step->approver_type,
                'status' => $step->status,
                'assigned_member_name' => $step->assignedMember?->name,
                'approver_role_name' => $step->approverRole?->name,
                'acted_by_member_name' => $step->actedByMember?->name,
                'delegation_from_name' => $step->delegation instanceof Delegation ? $step->delegation->fromMember->name : null,
                'decision_notes' => $step->decision_notes,
                'acted_at' => $step->acted_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatLeaveRequest(LeaveRequest $leave): array
    {
        return [
            'id' => $leave->id,
            'request_type' => $leave->request_type,
            'start_date' => $leave->start_date->toDateString(),
            'end_date' => $leave->end_date->toDateString(),
            'total_days' => $leave->total_days,
            'reason' => $leave->reason,
            'custom_data' => $leave->custom_data,
            'custom_fields_schema' => $leave->policy instanceof AttendancePolicy && is_array($leave->policy->custom_fields_schema)
                ? array_values($leave->policy->custom_fields_schema)
                : [],
            'has_attachment' => is_string($leave->attachment_path) && trim($leave->attachment_path) !== '',
            'attachment_name' => is_string($leave->attachment_path) && trim($leave->attachment_path) !== ''
                ? basename($leave->attachment_path)
                : null,
            'ocr_payload' => $leave->ocr_payload,
            'status' => $leave->status,
            'current_step' => $leave->current_step,
            'submitted_at' => $leave->submitted_at?->toIso8601String(),
            'decided_at' => $leave->decided_at?->toIso8601String(),
            'member' => [
                'id' => $leave->member->id,
                'name' => $leave->member->name,
                'nip' => $leave->member->nip,
                'position' => $leave->member->position,
            ],
            'unit' => $leave->unit instanceof Unit ? [
                'id' => $leave->unit->id,
                'name' => $leave->unit->name,
                'code' => $leave->unit->code,
            ] : null,
            'workflow_name' => $leave->workflow?->name,
            'approvals' => $leave->approvals->values()->map(static fn (Approval $step): array => [
                'id' => $step->id,
                'step_order' => $step->step_order,
                'step_name' => $step->step_name,
                'approver_type' => $step->approver_type,
                'status' => $step->status,
                'assigned_member_name' => $step->assignedMember?->name,
                'approver_role_name' => $step->approverRole?->name,
                'acted_by_member_name' => $step->actedByMember?->name,
                'delegation_from_name' => $step->delegation instanceof Delegation ? $step->delegation->fromMember->name : null,
                'decision_notes' => $step->decision_notes,
                'acted_at' => $step->acted_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCorrectionRequest(AttendanceCorrectionRequest $correction): array
    {
        return [
            'id' => $correction->id,
            'attendance_date' => $correction->attendance_date->toDateString(),
            'correction_type' => $correction->correction_type,
            'requested_check_in_time' => $correction->requested_check_in_time,
            'requested_check_out_time' => $correction->requested_check_out_time,
            'requested_status' => $correction->requested_status,
            'reason' => $correction->reason,
            'status' => $correction->status,
            'current_step' => $correction->current_step,
            'submitted_at' => $correction->submitted_at?->toIso8601String(),
            'decided_at' => $correction->decided_at?->toIso8601String(),
            'member' => [
                'id' => $correction->member->id,
                'name' => $correction->member->name,
                'nip' => $correction->member->nip,
                'position' => $correction->member->position,
            ],
            'unit' => $correction->unit instanceof Unit ? [
                'id' => $correction->unit->id,
                'name' => $correction->unit->name,
                'code' => $correction->unit->code,
            ] : null,
            'workflow_name' => $correction->workflow?->name,
            'approvals' => $correction->approvals->values()->map(static fn (Approval $step): array => [
                'id' => $step->id,
                'step_order' => $step->step_order,
                'step_name' => $step->step_name,
                'approver_type' => $step->approver_type,
                'status' => $step->status,
                'assigned_member_name' => $step->assignedMember?->name,
                'approver_role_name' => $step->approverRole?->name,
                'acted_by_member_name' => $step->actedByMember?->name,
                'delegation_from_name' => $step->delegation instanceof Delegation ? $step->delegation->fromMember->name : null,
                'decision_notes' => $step->decision_notes,
                'acted_at' => $step->acted_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function leaveRequestTypeOptions(): array
    {
        return [
            ['value' => LeaveRequest::TYPE_LEAVE, 'label' => 'Cuti Tahunan / Besar'],
            ['value' => LeaveRequest::TYPE_SICK, 'label' => 'Izin Sakit'],
            ['value' => LeaveRequest::TYPE_OFFICIAL_TRAVEL, 'label' => 'Dinas Luar / SPT'],
            ['value' => LeaveRequest::TYPE_PERMIT, 'label' => 'Izin Keperluan Penting'],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function approvalRequestTypeOptions(): array
    {
        return [
            ...$this->leaveRequestTypeOptions(),
            ['value' => 'overtime', 'label' => 'Pengajuan Lembur'],
            ['value' => 'attendance_correction', 'label' => 'Koreksi Presensi'],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function correctionTypeOptions(): array
    {
        return [
            ['value' => AttendanceCorrectionRequest::TYPE_MISSED_CHECK_IN, 'label' => 'Lupa Check-In'],
            ['value' => AttendanceCorrectionRequest::TYPE_MISSED_CHECK_OUT, 'label' => 'Lupa Check-Out'],
            ['value' => AttendanceCorrectionRequest::TYPE_TIME_ADJUSTMENT, 'label' => 'Perbaikan Jam Masuk / Pulang'],
            ['value' => AttendanceCorrectionRequest::TYPE_STATUS_CORRECTION, 'label' => 'Perbaikan Status Kehadiran'],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function overtimeTypeOptions(): array
    {
        return [
            ['value' => OvertimeRequest::TYPE_WORKDAY, 'label' => 'Hari Kerja'],
            ['value' => OvertimeRequest::TYPE_WEEKEND, 'label' => 'Akhir Pekan'],
            ['value' => OvertimeRequest::TYPE_HOLIDAY, 'label' => 'Hari Libur Nasional'],
        ];
    }
}
