<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Services\Audit\AuditTrailService;
use App\Services\Schedule\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class AttendanceAbsenceService
{
    /** @var array<string, string> */
    private const LEAVE_TYPE_LABELS = [
        LeaveRequest::TYPE_LEAVE => 'Cuti',
        LeaveRequest::TYPE_SICK => 'Sakit',
        LeaveRequest::TYPE_OFFICIAL_TRAVEL => 'Dinas Luar',
        LeaveRequest::TYPE_PERMIT => 'Izin',
    ];

    public function __construct(
        private readonly PolicyManagementService $policyManagementService,
        private readonly AuditTrailService $auditTrailService,
        private readonly ScheduleResolverService $scheduleResolverService,
    ) {}

    /**
     * Synchronizes an approved LeaveRequest into att_attendances rows with status = 'leave'.
     */
    public function syncApprovedLeaveRequest(LeaveRequest $leaveRequest): int
    {
        if ($leaveRequest->status !== LeaveRequest::STATUS_APPROVED) {
            return 0;
        }

        $leaveRequest->loadMissing(['policy']);
        $member = Member::query()->find($leaveRequest->member_id);

        if (! $member instanceof Member) {
            return 0;
        }

        $policy = $leaveRequest->policy instanceof AttendancePolicy
            ? $leaveRequest->policy
            : $this->policyManagementService->resolvePolicyForMember($member);

        $startDate = CarbonImmutable::instance($leaveRequest->start_date)->startOfDay();
        $endDate = CarbonImmutable::instance($leaveRequest->end_date)->startOfDay();

        if ($endDate->lessThan($startDate)) {
            return 0;
        }

        $typeLabel = self::LEAVE_TYPE_LABELS[$leaveRequest->request_type] ?? ucfirst($leaveRequest->request_type);
        $note = "Izin/Cuti disetujui ({$typeLabel})";
        $syncedCount = 0;

        for ($cursor = $startDate; $cursor->lessThanOrEqualTo($endDate); $cursor = $cursor->addDay()) {
            $dateString = $cursor->toDateString();

            $existing = Attendance::query()
                ->where('member_id', $member->id)
                ->whereDate('attendance_date', $dateString)
                ->first();

            $leaveFlag = [
                'leave_request_id' => $leaveRequest->id,
                'request_type' => $leaveRequest->request_type,
                'synced_at' => CarbonImmutable::now()->toIso8601String(),
            ];

            if ($existing instanceof Attendance) {
                if ($existing->check_in_at !== null || $existing->status === Attendance::STATUS_LEAVE) {
                    continue;
                }

                if ($existing->status === Attendance::STATUS_ABSENT) {
                    $flags = is_array($existing->integrity_flags) ? $existing->integrity_flags : [];
                    $flags['leave_sync'] = $leaveFlag;

                    Attendance::withoutAuditing(function () use ($existing, $note, $flags): void {
                        $existing->update([
                            'status' => Attendance::STATUS_LEAVE,
                            'notes' => $note,
                            'integrity_flags' => $flags,
                        ]);
                    });
                    $syncedCount++;
                }

                continue;
            }

            Attendance::withoutAuditing(function () use ($member, $leaveRequest, $policy, $dateString, $note, $leaveFlag): void {
                Attendance::query()->create([
                    'member_id' => $member->id,
                    'unit_id' => $leaveRequest->unit_id ?? $member->unit_id,
                    'policy_id' => $policy?->id,
                    'attendance_date' => $dateString,
                    'work_pattern' => $policy instanceof AttendancePolicy
                        ? $policy->work_pattern
                        : AttendancePolicy::PATTERN_FIXED,
                    'status' => Attendance::STATUS_LEAVE,
                    'late_minutes' => 0,
                    'early_leave_minutes' => 0,
                    'worked_minutes' => 0,
                    'is_offline_sync' => false,
                    'integrity_flags' => [
                        'leave_sync' => $leaveFlag,
                    ],
                    'notes' => $note,
                ]);
            });

            $syncedCount++;
        }

        return $syncedCount;
    }

    /**
     * Marks active members without any attendance/leave record on the given date as 'absent',
     * respecting per-member resolved daily schedules (overrides, holidays, weekly schedules, and policy fallback).
     *
     * @return array{
     *     date: string,
     *     marked: int,
     *     leave_synced: int,
     *     holiday_skipped: int,
     *     off_skipped: int,
     *     skipped: int,
     * }
     */
    public function markAbsentForDate(
        CarbonInterface $date,
        bool $skipWeekends = false,
    ): array {
        $targetDate = CarbonImmutable::instance($date)
            ->setTimezone(AttendancePolicy::resolveTimezone())
            ->startOfDay();
        $dateString = $targetDate->toDateString();

        $activeMembers = Member::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->get();

        if ($activeMembers->isEmpty()) {
            return [
                'date' => $dateString,
                'marked' => 0,
                'leave_synced' => 0,
                'holiday_skipped' => 0,
                'off_skipped' => 0,
                'skipped' => 0,
            ];
        }

        $resolvedSchedulesByMember = $this->scheduleResolverService->resolveForMembersInRange(
            $activeMembers,
            $targetDate,
            $targetDate,
        );

        /** @var array<int, int> $existingMemberIds */
        $existingMemberIds = Attendance::query()
            ->whereDate('attendance_date', $dateString)
            ->pluck('member_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        $existingLookup = array_flip($existingMemberIds);

        $approvedLeavesByMember = LeaveRequest::query()
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $dateString)
            ->whereDate('end_date', '>=', $dateString)
            ->get()
            ->keyBy('member_id');

        $marked = 0;
        $leaveSynced = 0;
        $holidaySkipped = 0;
        $offSkipped = 0;
        $skipped = 0;
        $markedAtIso = CarbonImmutable::now()->toIso8601String();
        $isWeekend = $targetDate->isWeekend();

        foreach ($activeMembers as $member) {
            if (isset($existingLookup[$member->id])) {
                $skipped++;

                continue;
            }

            $approvedLeave = $approvedLeavesByMember->get($member->id);
            if ($approvedLeave instanceof LeaveRequest) {
                $leaveSynced += $this->syncApprovedLeaveRequest($approvedLeave);

                continue;
            }

            $resolved = $resolvedSchedulesByMember[$member->id][$dateString] ?? null;

            if ($resolved instanceof ResolvedDaySchedule) {
                if ($resolved->isHoliday) {
                    $holidaySkipped++;
                    $skipped++;

                    continue;
                }

                if (! $resolved->isWorkingDay) {
                    $offSkipped++;
                    $skipped++;

                    continue;
                }

                if ($skipWeekends && $isWeekend && $resolved->source === ResolvedDaySchedule::SOURCE_POLICY_FALLBACK) {
                    $offSkipped++;
                    $skipped++;

                    continue;
                }
            } elseif ($skipWeekends && $isWeekend) {
                $offSkipped++;
                $skipped++;

                continue;
            }

            $policy = $resolved instanceof ResolvedDaySchedule && $resolved->policy instanceof AttendancePolicy
                ? $resolved->policy
                : $this->policyManagementService->resolvePolicyForMember($member);

            $resolvedPattern = $resolved instanceof ResolvedDaySchedule
                && in_array($resolved->workPattern, [
                    AttendancePolicy::PATTERN_FIXED,
                    AttendancePolicy::PATTERN_SHIFT,
                    AttendancePolicy::PATTERN_FLEXI,
                ], true)
                ? $resolved->workPattern
                : ($policy instanceof AttendancePolicy ? $policy->work_pattern : AttendancePolicy::PATTERN_FIXED);

            $shiftCode = $resolved instanceof ResolvedDaySchedule ? $resolved->shiftCode : null;
            $scheduleSource = $resolved instanceof ResolvedDaySchedule
                ? $resolved->source
                : ResolvedDaySchedule::SOURCE_POLICY_FALLBACK;

            Attendance::withoutAuditing(function () use (
                $member,
                $policy,
                $dateString,
                $markedAtIso,
                $resolvedPattern,
                $shiftCode,
                $scheduleSource,
            ): void {
                Attendance::query()->create([
                    'member_id' => $member->id,
                    'unit_id' => $member->unit_id,
                    'policy_id' => $policy?->id,
                    'attendance_date' => $dateString,
                    'work_pattern' => $resolvedPattern,
                    'shift_code' => $shiftCode,
                    'status' => Attendance::STATUS_ABSENT,
                    'late_minutes' => 0,
                    'early_leave_minutes' => 0,
                    'worked_minutes' => 0,
                    'is_offline_sync' => false,
                    'integrity_flags' => [
                        'auto_absent' => [
                            'marked_at' => $markedAtIso,
                            'schedule_source' => $scheduleSource,
                        ],
                    ],
                    'notes' => 'Ditandai alpa otomatis karena tidak ada catatan kehadiran.',
                ]);
            });

            $marked++;
        }

        if ($marked > 0) {
            $this->auditTrailService->record(
                action: 'auto_absent_marked',
                auditableType: Attendance::class,
                auditableLabel: "Penandaan Alpa {$dateString}",
                summary: "{$marked} pegawai ditandai alpa otomatis untuk tanggal {$dateString}.",
                metadata: [
                    'date' => $dateString,
                    'marked_count' => $marked,
                    'leave_synced_count' => $leaveSynced,
                    'holiday_skipped_count' => $holidaySkipped,
                    'off_skipped_count' => $offSkipped,
                    'skipped_count' => $skipped,
                ],
            );
        }

        return [
            'date' => $dateString,
            'marked' => $marked,
            'leave_synced' => $leaveSynced,
            'holiday_skipped' => $holidaySkipped,
            'off_skipped' => $offSkipped,
            'skipped' => $skipped,
        ];
    }
}
