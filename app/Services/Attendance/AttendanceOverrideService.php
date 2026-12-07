<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceOverrideService
{
    public function __construct(
        private readonly PolicyManagementService $policyManagementService,
        private readonly PolicyEvaluatorService $policyEvaluatorService,
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * Manually corrects (or creates) an attendance record with mandatory reason and before/after audit log.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    public function override(
        array $payload,
        ?User $actorUser = null,
        ?Member $actorMember = null,
    ): Attendance {
        $reason = is_string($payload['reason'] ?? null) ? trim($payload['reason']) : '';
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan koreksi presensi wajib diisi.',
            ]);
        }

        $attendance = null;
        $isNew = false;

        if (is_numeric($payload['attendance_id'] ?? null)) {
            $attendance = Attendance::query()
                ->with(['member', 'policy'])
                ->findOrFail((int) $payload['attendance_id']);
            $member = $attendance->member;
        } else {
            $member = Member::query()->findOrFail((int) $payload['member_id']);
            $targetDate = CarbonImmutable::parse((string) $payload['attendance_date'])->toDateString();

            $attendance = Attendance::query()
                ->with('policy')
                ->where('member_id', $member->id)
                ->whereDate('attendance_date', $targetDate)
                ->first();

            if (! $attendance instanceof Attendance) {
                $isNew = true;
                $attendance = new Attendance([
                    'member_id' => $member->id,
                    'unit_id' => $member->unit_id,
                    'attendance_date' => $targetDate,
                ]);
            }
        }

        $policy = $attendance->policy instanceof AttendancePolicy
            ? $attendance->policy
            : $this->policyManagementService->resolvePolicyForMember($member);

        $timezone = $policy instanceof AttendancePolicy
            ? $policy->timezone()
            : AttendancePolicy::resolveTimezone();

        $attendanceDate = $attendance->attendance_date->toDateString();

        $checkInAt = $this->resolveOverriddenTimestamp(
            existing: $attendance->check_in_at,
            timeInput: is_string($payload['check_in_time'] ?? null) ? $payload['check_in_time'] : null,
            shouldClear: (bool) ($payload['clear_check_in'] ?? false),
            dateString: $attendanceDate,
            timezone: $timezone,
        );

        $checkOutAt = $this->resolveOverriddenTimestamp(
            existing: $attendance->check_out_at,
            timeInput: is_string($payload['check_out_time'] ?? null) ? $payload['check_out_time'] : null,
            shouldClear: (bool) ($payload['clear_check_out'] ?? false),
            dateString: $attendanceDate,
            timezone: $timezone,
        );

        if ($checkInAt instanceof CarbonImmutable && $checkOutAt instanceof CarbonImmutable && $checkOutAt->lessThan($checkInAt)) {
            throw ValidationException::withMessages([
                'check_out_time' => 'Jam pulang tidak boleh lebih awal daripada jam masuk.',
            ]);
        }

        $status = (string) $payload['status'];
        $notes = array_key_exists('notes', $payload)
            ? (is_string($payload['notes']) && trim($payload['notes']) !== '' ? trim($payload['notes']) : null)
            : $attendance->notes;

        $calculated = $this->recalculateMetrics(
            policy: $policy,
            status: $status,
            checkInAt: $checkInAt,
            checkOutAt: $checkOutAt,
            attendance: $attendance,
            member: $member,
        );

        $resolvedActorMember = $actorMember;
        if (! $resolvedActorMember instanceof Member && $actorUser instanceof User) {
            $resolvedActorMember = Member::findActiveForUser($actorUser);
        }

        $actorName = 'Admin';
        if ($resolvedActorMember instanceof Member) {
            $actorName = $resolvedActorMember->name;
        } elseif ($actorUser instanceof User) {
            $actorName = $actorUser->name;
        }
        $now = CarbonImmutable::now($timezone);

        return DB::transaction(function () use (
            $attendance,
            $isNew,
            $member,
            $policy,
            $status,
            $checkInAt,
            $checkOutAt,
            $notes,
            $reason,
            $calculated,
            $resolvedActorMember,
            $actorUser,
            $actorName,
            $attendanceDate,
            $now,
        ): Attendance {
            $before = $isNew ? null : [
                'status' => $attendance->status,
                'check_in_at' => $attendance->check_in_at?->toIso8601String(),
                'check_out_at' => $attendance->check_out_at?->toIso8601String(),
                'late_minutes' => $attendance->late_minutes,
                'early_leave_minutes' => $attendance->early_leave_minutes,
                'worked_minutes' => $attendance->worked_minutes,
                'notes' => $attendance->notes,
            ];

            $integrityFlags = is_array($attendance->integrity_flags) ? $attendance->integrity_flags : [];
            if ($calculated['evaluation'] !== null) {
                $integrityFlags['evaluation'] = $calculated['evaluation'];
            }
            $integrityFlags['override'] = [
                'reason' => $reason,
                'overridden_at' => $now->toIso8601String(),
                'overridden_by_member_id' => $resolvedActorMember?->id,
                'overridden_by_name' => $actorName,
            ];

            $attributes = [
                'unit_id' => $attendance->unit_id ?? $member->unit_id,
                'policy_id' => $attendance->policy_id ?? $policy?->id,
                'work_pattern' => $attendance->work_pattern ?: ($policy instanceof AttendancePolicy ? $policy->work_pattern : AttendancePolicy::PATTERN_FIXED),
                'status' => $status,
                'check_in_at' => $checkInAt,
                'check_out_at' => $checkOutAt,
                'late_minutes' => $calculated['late_minutes'],
                'early_leave_minutes' => $calculated['early_leave_minutes'],
                'worked_minutes' => $calculated['worked_minutes'],
                'integrity_flags' => $integrityFlags,
                'notes' => $notes,
            ];

            /** @var Attendance $saved */
            $saved = Attendance::withoutAuditing(function () use ($attendance, $isNew, $attributes): Attendance {
                if ($isNew) {
                    $attendance->fill($attributes);
                    $attendance->save();

                    return $attendance->refresh();
                }

                $attendance->update($attributes);

                return $attendance->refresh();
            });

            $this->auditTrailService->record(
                action: $isNew ? AuditTrail::ACTION_CREATED : AuditTrail::ACTION_UPDATED,
                auditableType: Attendance::class,
                auditableId: $saved->id,
                auditableLabel: $saved->auditLabel(),
                summary: "Koreksi manual presensi {$member->name} ({$attendanceDate}, status: {$status}) — {$reason}.",
                before: $before,
                after: [
                    'status' => $saved->status,
                    'check_in_at' => $saved->check_in_at?->toIso8601String(),
                    'check_out_at' => $saved->check_out_at?->toIso8601String(),
                    'late_minutes' => $saved->late_minutes,
                    'early_leave_minutes' => $saved->early_leave_minutes,
                    'worked_minutes' => $saved->worked_minutes,
                    'notes' => $saved->notes,
                ],
                metadata: [
                    'event' => 'attendance_override',
                    'permission' => 'attendance.override',
                    'reason' => $reason,
                ],
                actorUser: $actorUser,
                actorMember: $resolvedActorMember,
            );

            return $saved;
        });
    }

    private function resolveOverriddenTimestamp(
        ?CarbonInterface $existing,
        ?string $timeInput,
        bool $shouldClear,
        string $dateString,
        string $timezone,
    ): ?CarbonImmutable {
        if ($shouldClear) {
            return null;
        }

        if ($timeInput !== null && trim($timeInput) !== '') {
            $normalizedTime = strlen(trim($timeInput)) === 5
                ? trim($timeInput).':00'
                : trim($timeInput);

            return CarbonImmutable::parse("{$dateString} {$normalizedTime}", $timezone);
        }

        return $existing instanceof CarbonInterface
            ? CarbonImmutable::instance($existing)->setTimezone($timezone)
            : null;
    }

    /**
     * @return array{
     *     late_minutes: int,
     *     early_leave_minutes: int,
     *     worked_minutes: int,
     *     evaluation: array<string, mixed>|null,
     * }
     */
    private function recalculateMetrics(
        ?AttendancePolicy $policy,
        string $status,
        ?CarbonImmutable $checkInAt,
        ?CarbonImmutable $checkOutAt,
        Attendance $attendance,
        Member $member,
    ): array {
        if (in_array($status, [Attendance::STATUS_ABSENT, Attendance::STATUS_LEAVE, Attendance::STATUS_HOLIDAY], true)) {
            return [
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
                'worked_minutes' => 0,
                'evaluation' => null,
            ];
        }

        if (! $checkInAt instanceof CarbonImmutable) {
            return [
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
                'worked_minutes' => 0,
                'evaluation' => null,
            ];
        }

        if ($policy instanceof AttendancePolicy) {
            $usedMonthly = $this->getMonthlyUsedTolerance($member, $checkInAt, $attendance->exists ? $attendance->id : null);
            $eval = $this->policyEvaluatorService->evaluate(
                policy: $policy,
                checkInAt: $checkInAt,
                checkOutAt: $checkOutAt,
                usedMonthlyLateMinutes: $usedMonthly,
                shiftCode: $attendance->shift_code,
            );

            $workedMinutes = $eval['net_worked_minutes'] ?? $eval['gross_worked_minutes'] ?? 0;
            $lateMinutes = $status === Attendance::STATUS_LATE
                ? max($eval['unexcused_late_minutes'], $eval['raw_late_minutes'])
                : 0;
            $earlyLeaveMinutes = $status === Attendance::STATUS_EARLY_LEAVE
                ? ($eval['early_leave_minutes'] ?? 0)
                : 0;

            return [
                'late_minutes' => $lateMinutes,
                'early_leave_minutes' => $earlyLeaveMinutes,
                'worked_minutes' => $workedMinutes,
                'evaluation' => $eval,
            ];
        }

        $workedMinutes = $checkOutAt instanceof CarbonImmutable
            ? max(0, (int) $checkInAt->diffInMinutes($checkOutAt))
            : 0;

        return [
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => $workedMinutes,
            'evaluation' => null,
        ];
    }

    private function getMonthlyUsedTolerance(
        Member $member,
        CarbonImmutable $reference,
        ?int $excludeAttendanceId = null,
    ): int {
        $query = Attendance::query()
            ->where('member_id', $member->id)
            ->whereYear('attendance_date', $reference->year)
            ->whereMonth('attendance_date', $reference->month);

        if ($excludeAttendanceId !== null) {
            $query->where('id', '!=', $excludeAttendanceId);
        }

        $used = 0;

        foreach ($query->get(['integrity_flags']) as $record) {
            $flags = $record->integrity_flags;
            if (! is_array($flags)) {
                continue;
            }

            $evaluation = $flags['evaluation'] ?? null;
            if (is_array($evaluation)) {
                $used += max(0, (int) ($evaluation['consumed_monthly_tolerance_minutes'] ?? 0));
            }
        }

        return $used;
    }
}
