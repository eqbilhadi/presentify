<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\AttendancePolicy;
use App\Models\Holiday;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\ScheduleOverride;
use App\Models\Unit;
use App\Models\WorkSchedule;
use App\Services\Organization\UnitHierarchyService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ScheduleResolverService
{
    public function __construct(
        private readonly UnitHierarchyService $unitHierarchyService,
    ) {}

    public function resolveForMemberOnDate(Member $member, CarbonInterface $date): ResolvedDaySchedule
    {
        $target = CarbonImmutable::instance($date)->startOfDay();
        $batch = $this->resolveForMembersInRange(collect([$member]), $target, $target);
        $dateString = $target->toDateString();

        return $batch[$member->id][$dateString];
    }

    /**
     * Resolve daily schedules for multiple members across an inclusive date range without N+1 queries.
     *
     * Priority order:
     * 1. Date roster override (att_schedule_overrides)
     * 2. Holiday calendar (att_holidays, exact date or recurring month-day, unit-scoped or global)
     * 3. Individual weekly schedule (att_member_schedules effective on date)
     * 4. Unit weekly schedule template (att_work_schedules nearest ancestor, then global default)
     * 5. Attendance policy fallback (att_policies)
     *
     * @param  Collection<int, Member>  $members
     * @return array<int, array<string, ResolvedDaySchedule>>
     */
    public function resolveForMembersInRange(
        Collection $members,
        CarbonInterface $from,
        CarbonInterface $to,
    ): array {
        if ($members->isEmpty()) {
            return [];
        }

        $startDate = CarbonImmutable::instance($from)->startOfDay();
        $endDate = CarbonImmutable::instance($to)->startOfDay();

        if ($endDate->lessThan($startDate)) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $startString = $startDate->toDateString();
        $endString = $endDate->toDateString();

        /** @var array<int, int> $memberIds */
        $memberIds = $members->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();

        $overridesByKey = $this->loadOverridesMap($memberIds, $startString, $endString);
        $holidays = $this->loadCandidateHolidays($startString, $endString);
        $memberSchedulesByMember = $this->loadMemberSchedulesMap($memberIds, $startString, $endString);
        $activeWorkSchedules = WorkSchedule::query()
            ->active()
            ->with('policy')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $workSchedulesByUnitId = [];
        $defaultWorkSchedule = null;

        foreach ($activeWorkSchedules as $schedule) {
            if ($schedule->unit_id !== null && ! isset($workSchedulesByUnitId[$schedule->unit_id])) {
                $workSchedulesByUnitId[$schedule->unit_id] = $schedule;
            } elseif ($schedule->unit_id === null && $schedule->is_default && $defaultWorkSchedule === null) {
                $defaultWorkSchedule = $schedule;
            }
        }

        $unitsById = Unit::query()
            ->get(['id', 'parent_id', 'path', 'depth', 'name', 'is_active'])
            ->keyBy('id');

        $activePolicies = AttendancePolicy::query()
            ->active()
            ->orderBy('priority')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        /** @var array<int, array<int, int>> $lineageByMember */
        $lineageByMember = [];
        /** @var array<int, AttendancePolicy|null> $fallbackPolicyByMember */
        $fallbackPolicyByMember = [];

        foreach ($members as $member) {
            $lineage = [];
            if ($member->unit_id !== null) {
                $unit = $unitsById->get($member->unit_id);
                if ($unit instanceof Unit) {
                    // Nearest unit first, walking up toward root.
                    $lineage = array_reverse($this->unitHierarchyService->ancestorIds($unit, true));
                }
            }

            $lineageByMember[$member->id] = $lineage;
            $fallbackPolicyByMember[$member->id] = $this->resolveFallbackPolicyFromPreloaded(
                $member,
                $lineage,
                $activePolicies,
            );
        }

        /** @var array<int, array<string, ResolvedDaySchedule>> $result */
        $result = [];

        foreach ($members as $member) {
            $result[$member->id] = [];
            $lineage = $lineageByMember[$member->id];
            $fallbackPolicy = $fallbackPolicyByMember[$member->id];
            $memberSchedules = $memberSchedulesByMember[$member->id] ?? [];

            for ($cursor = $startDate; $cursor->lessThanOrEqualTo($endDate); $cursor = $cursor->addDay()) {
                $dateString = $cursor->toDateString();
                $dayIso = $cursor->dayOfWeekIso;
                $overrideKey = "{$member->id}:{$dateString}";

                if (isset($overridesByKey[$overrideKey])) {
                    $result[$member->id][$dateString] = $this->buildFromOverride(
                        override: $overridesByKey[$overrideKey],
                        dateString: $dateString,
                        dayIso: $dayIso,
                        fallbackPolicy: $fallbackPolicy,
                    );

                    continue;
                }

                $holiday = $this->matchHoliday($holidays, $cursor, $lineage);
                if ($holiday instanceof Holiday) {
                    $result[$member->id][$dateString] = $this->buildFromHoliday(
                        holiday: $holiday,
                        dateString: $dateString,
                        dayIso: $dayIso,
                        fallbackPolicy: $fallbackPolicy,
                    );

                    continue;
                }

                $effectiveMemberSchedule = $this->matchEffectiveMemberSchedule($memberSchedules, $dateString);
                if ($effectiveMemberSchedule instanceof MemberSchedule) {
                    $resolved = $this->buildFromMemberSchedule(
                        memberSchedule: $effectiveMemberSchedule,
                        dateString: $dateString,
                        dayIso: $dayIso,
                        fallbackPolicy: $fallbackPolicy,
                    );

                    if ($resolved instanceof ResolvedDaySchedule) {
                        $result[$member->id][$dateString] = $resolved;

                        continue;
                    }
                }

                $unitSchedule = $this->matchNearestUnitWorkSchedule($lineage, $workSchedulesByUnitId);
                if ($unitSchedule instanceof WorkSchedule) {
                    $result[$member->id][$dateString] = $this->buildFromWorkSchedule(
                        schedule: $unitSchedule,
                        source: ResolvedDaySchedule::SOURCE_UNIT_SCHEDULE,
                        dateString: $dateString,
                        dayIso: $dayIso,
                        fallbackPolicy: $fallbackPolicy,
                    );

                    continue;
                }

                if ($defaultWorkSchedule instanceof WorkSchedule) {
                    $result[$member->id][$dateString] = $this->buildFromWorkSchedule(
                        schedule: $defaultWorkSchedule,
                        source: ResolvedDaySchedule::SOURCE_DEFAULT_SCHEDULE,
                        dateString: $dateString,
                        dayIso: $dayIso,
                        fallbackPolicy: $fallbackPolicy,
                    );

                    continue;
                }

                $result[$member->id][$dateString] = $this->buildFromPolicyFallback(
                    policy: $fallbackPolicy,
                    dateString: $dateString,
                    dayIso: $dayIso,
                );
            }
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $memberIds
     * @return array<string, ScheduleOverride>
     */
    private function loadOverridesMap(array $memberIds, string $startString, string $endString): array
    {
        $overrides = ScheduleOverride::query()
            ->with('policy')
            ->whereIn('member_id', $memberIds)
            ->whereDate('schedule_date', '>=', $startString)
            ->whereDate('schedule_date', '<=', $endString)
            ->get();

        $map = [];
        foreach ($overrides as $override) {
            $key = "{$override->member_id}:{$override->schedule_date->toDateString()}";
            $map[$key] = $override;
        }

        return $map;
    }

    /**
     * @return Collection<int, Holiday>
     */
    private function loadCandidateHolidays(string $startString, string $endString): Collection
    {
        return Holiday::query()
            ->where(static function ($query) use ($startString, $endString): void {
                $query->where('is_recurring', true)
                    ->orWhere(static function ($exact) use ($startString, $endString): void {
                        $exact->whereDate('holiday_date', '>=', $startString)
                            ->whereDate('holiday_date', '<=', $endString);
                    });
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<int, int>  $memberIds
     * @return array<int, array<int, MemberSchedule>>
     */
    private function loadMemberSchedulesMap(array $memberIds, string $startString, string $endString): array
    {
        $rows = MemberSchedule::query()
            ->with(['workSchedule.policy'])
            ->whereIn('member_id', $memberIds)
            ->whereDate('effective_from', '<=', $endString)
            ->where(static function ($query) use ($startString): void {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $startString);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->member_id][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  Collection<int, Holiday>  $holidays
     * @param  array<int, int>  $unitLineageIds
     */
    private function matchHoliday(Collection $holidays, CarbonImmutable $date, array $unitLineageIds): ?Holiday
    {
        $dateString = $date->toDateString();
        $monthDay = $date->format('m-d');

        $bestMatch = null;
        $bestRank = PHP_INT_MAX;

        foreach ($holidays as $holiday) {
            $dateMatches = $holiday->holiday_date->toDateString() === $dateString
                || ($holiday->is_recurring && $holiday->holiday_date->format('m-d') === $monthDay);

            if (! $dateMatches) {
                continue;
            }

            if ($holiday->unit_id === null) {
                // Global holiday has lower specificity than any matched unit holiday.
                $rank = 1000;
            } else {
                $depthIndex = array_search($holiday->unit_id, $unitLineageIds, true);
                if ($depthIndex === false) {
                    continue;
                }
                $rank = (int) $depthIndex;
            }

            if ($rank < $bestRank) {
                $bestRank = $rank;
                $bestMatch = $holiday;
            }
        }

        return $bestMatch;
    }

    /**
     * @param  array<int, MemberSchedule>  $memberSchedules
     */
    private function matchEffectiveMemberSchedule(array $memberSchedules, string $dateString): ?MemberSchedule
    {
        foreach ($memberSchedules as $schedule) {
            $fromString = $schedule->effective_from->toDateString();
            $toString = $schedule->effective_to?->toDateString();

            if ($fromString <= $dateString && ($toString === null || $toString >= $dateString)) {
                return $schedule;
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>  $unitLineageIds
     * @param  array<int, WorkSchedule>  $workSchedulesByUnitId
     */
    private function matchNearestUnitWorkSchedule(array $unitLineageIds, array $workSchedulesByUnitId): ?WorkSchedule
    {
        foreach ($unitLineageIds as $unitId) {
            if (isset($workSchedulesByUnitId[$unitId])) {
                return $workSchedulesByUnitId[$unitId];
            }
        }

        return null;
    }

    private function buildFromOverride(
        ScheduleOverride $override,
        string $dateString,
        int $dayIso,
        ?AttendancePolicy $fallbackPolicy,
    ): ResolvedDaySchedule {
        $policy = $override->policy instanceof AttendancePolicy ? $override->policy : $fallbackPolicy;

        if ($override->override_type === ScheduleOverride::TYPE_OFF) {
            return new ResolvedDaySchedule(
                date: $dateString,
                dayOfWeekIso: $dayIso,
                source: ResolvedDaySchedule::SOURCE_OVERRIDE,
                isWorkingDay: false,
                isHoliday: false,
                holidayName: null,
                workPattern: WorkSchedule::MODE_OFF,
                shiftCode: null,
                shiftName: null,
                startTime: null,
                endTime: null,
                crossesMidnight: false,
                breakMinutes: 0,
                earliestCheckIn: null,
                latestCheckIn: null,
                requiredDailyMinutes: 0,
                lateToleranceMinutes: $this->extractPolicyLateTolerance($policy),
                policy: $policy,
                overrideId: $override->id,
                overrideReason: $override->reason,
            );
        }

        $isShift = $override->override_type === ScheduleOverride::TYPE_SHIFT;
        $shiftCode = $isShift ? $override->shift_code : null;
        $shiftDef = $isShift && is_string($shiftCode) && trim($shiftCode) !== ''
            ? $this->findShiftDefinition($policy, $shiftCode)
            : null;

        $startTime = $override->start_time
            ?? ($shiftDef !== null ? $shiftDef['start_time'] : $this->extractPolicyFixedStart($policy));
        $endTime = $override->end_time
            ?? ($shiftDef !== null ? $shiftDef['end_time'] : $this->extractPolicyFixedEnd($policy));
        $crossesMidnight = $override->crosses_midnight
            || ($shiftDef !== null && $shiftDef['crosses_midnight'])
            || $this->timesCrossMidnight($startTime, $endTime);
        $breakMinutes = max(0, $override->break_minutes);

        return new ResolvedDaySchedule(
            date: $dateString,
            dayOfWeekIso: $dayIso,
            source: ResolvedDaySchedule::SOURCE_OVERRIDE,
            isWorkingDay: true,
            isHoliday: false,
            holidayName: null,
            workPattern: $isShift ? WorkSchedule::MODE_SHIFT : WorkSchedule::MODE_FIXED,
            shiftCode: $shiftDef !== null ? $shiftDef['code'] : $shiftCode,
            shiftName: $shiftDef !== null ? $shiftDef['name'] : null,
            startTime: $startTime,
            endTime: $endTime,
            crossesMidnight: $crossesMidnight,
            breakMinutes: $breakMinutes,
            earliestCheckIn: null,
            latestCheckIn: null,
            requiredDailyMinutes: $this->computeDurationMinutes($startTime, $endTime, $crossesMidnight, $breakMinutes),
            lateToleranceMinutes: $this->extractPolicyLateTolerance($policy),
            policy: $policy,
            overrideId: $override->id,
            overrideReason: $override->reason,
        );
    }

    private function buildFromHoliday(
        Holiday $holiday,
        string $dateString,
        int $dayIso,
        ?AttendancePolicy $fallbackPolicy,
    ): ResolvedDaySchedule {
        return new ResolvedDaySchedule(
            date: $dateString,
            dayOfWeekIso: $dayIso,
            source: ResolvedDaySchedule::SOURCE_HOLIDAY,
            isWorkingDay: false,
            isHoliday: true,
            holidayName: $holiday->name,
            workPattern: WorkSchedule::MODE_OFF,
            shiftCode: null,
            shiftName: null,
            startTime: null,
            endTime: null,
            crossesMidnight: false,
            breakMinutes: 0,
            earliestCheckIn: null,
            latestCheckIn: null,
            requiredDailyMinutes: 0,
            lateToleranceMinutes: $this->extractPolicyLateTolerance($fallbackPolicy),
            policy: $fallbackPolicy,
        );
    }

    private function buildFromMemberSchedule(
        MemberSchedule $memberSchedule,
        string $dateString,
        int $dayIso,
        ?AttendancePolicy $fallbackPolicy,
    ): ?ResolvedDaySchedule {
        $template = $memberSchedule->workSchedule instanceof WorkSchedule
            ? $memberSchedule->workSchedule
            : null;
        $policy = $template instanceof WorkSchedule && $template->policy instanceof AttendancePolicy
            ? $template->policy
            : $fallbackPolicy;

        $customDays = $memberSchedule->custom_weekly_days_json;
        $templateDays = $template instanceof WorkSchedule
            ? $template->weekly_days_json
            : null;

        $dayConfig = null;

        if ($customDays !== null) {
            $dayConfig = $customDays[$dayIso] ?? $customDays[(string) $dayIso] ?? null;
        }

        if ($dayConfig === null && $templateDays !== null) {
            $dayConfig = $templateDays[$dayIso] ?? $templateDays[(string) $dayIso] ?? null;
        }

        if ($dayConfig === null) {
            return null;
        }

        return $this->buildFromDayConfig(
            dayConfig: $dayConfig,
            source: ResolvedDaySchedule::SOURCE_MEMBER_SCHEDULE,
            dateString: $dateString,
            dayIso: $dayIso,
            policy: $policy,
            workScheduleId: $template?->id,
            workScheduleName: $template?->name,
        );
    }

    private function buildFromWorkSchedule(
        WorkSchedule $schedule,
        string $source,
        string $dateString,
        int $dayIso,
        ?AttendancePolicy $fallbackPolicy,
    ): ResolvedDaySchedule {
        $policy = $schedule->policy instanceof AttendancePolicy ? $schedule->policy : $fallbackPolicy;
        $days = $schedule->weekly_days_json;
        $dayConfig = $days[$dayIso] ?? $days[(string) $dayIso] ?? [
            'is_working_day' => false,
            'mode' => WorkSchedule::MODE_OFF,
        ];

        return $this->buildFromDayConfig(
            dayConfig: $dayConfig,
            source: $source,
            dateString: $dateString,
            dayIso: $dayIso,
            policy: $policy,
            workScheduleId: $schedule->id,
            workScheduleName: $schedule->name,
        );
    }

    /**
     * @param  array<string, mixed>  $dayConfig
     */
    private function buildFromDayConfig(
        array $dayConfig,
        string $source,
        string $dateString,
        int $dayIso,
        ?AttendancePolicy $policy,
        ?int $workScheduleId = null,
        ?string $workScheduleName = null,
    ): ResolvedDaySchedule {
        $mode = is_string($dayConfig['mode'] ?? null) ? strtolower(trim($dayConfig['mode'])) : WorkSchedule::MODE_OFF;
        if (! in_array($mode, WorkSchedule::MODES, true)) {
            $mode = WorkSchedule::MODE_OFF;
        }

        $isWorkingDay = $mode !== WorkSchedule::MODE_OFF && (bool) ($dayConfig['is_working_day'] ?? true);
        $lateTolerance = is_numeric($dayConfig['late_tolerance_minutes'] ?? null)
            ? max(0, (int) $dayConfig['late_tolerance_minutes'])
            : $this->extractPolicyLateTolerance($policy);

        if (! $isWorkingDay) {
            return new ResolvedDaySchedule(
                date: $dateString,
                dayOfWeekIso: $dayIso,
                source: $source,
                isWorkingDay: false,
                isHoliday: false,
                holidayName: null,
                workPattern: WorkSchedule::MODE_OFF,
                shiftCode: null,
                shiftName: null,
                startTime: null,
                endTime: null,
                crossesMidnight: false,
                breakMinutes: 0,
                earliestCheckIn: null,
                latestCheckIn: null,
                requiredDailyMinutes: 0,
                lateToleranceMinutes: $lateTolerance,
                policy: $policy,
                workScheduleId: $workScheduleId,
                workScheduleName: $workScheduleName,
            );
        }

        if ($mode === WorkSchedule::MODE_FLEXI) {
            $flexiRules = $policy instanceof AttendancePolicy && is_array($policy->rules_json['flexi'] ?? null)
                ? $policy->rules_json['flexi']
                : [];
            $earliest = $this->normalizeTime($dayConfig['earliest_check_in'] ?? null)
                ?? $this->normalizeTime($flexiRules['earliest_check_in'] ?? null)
                ?? '06:30';
            $latest = $this->normalizeTime($dayConfig['latest_check_in'] ?? null)
                ?? $this->normalizeTime($flexiRules['latest_check_in'] ?? null)
                ?? '10:30';
            $requiredMinutes = is_numeric($dayConfig['required_daily_minutes'] ?? null)
                ? max(60, (int) $dayConfig['required_daily_minutes'])
                : max(60, (int) ($flexiRules['required_daily_minutes'] ?? 480));

            return new ResolvedDaySchedule(
                date: $dateString,
                dayOfWeekIso: $dayIso,
                source: $source,
                isWorkingDay: true,
                isHoliday: false,
                holidayName: null,
                workPattern: WorkSchedule::MODE_FLEXI,
                shiftCode: null,
                shiftName: null,
                startTime: $earliest,
                endTime: $latest,
                crossesMidnight: false,
                breakMinutes: 0,
                earliestCheckIn: $earliest,
                latestCheckIn: $latest,
                requiredDailyMinutes: $requiredMinutes,
                lateToleranceMinutes: $lateTolerance,
                policy: $policy,
                workScheduleId: $workScheduleId,
                workScheduleName: $workScheduleName,
            );
        }

        $isShift = $mode === WorkSchedule::MODE_SHIFT;
        $rawShiftCode = is_string($dayConfig['shift_code'] ?? null) && trim($dayConfig['shift_code']) !== ''
            ? trim($dayConfig['shift_code'])
            : null;
        $shiftDef = $isShift && $rawShiftCode !== null
            ? $this->findShiftDefinition($policy, $rawShiftCode)
            : null;

        $startTime = $this->normalizeTime($dayConfig['start_time'] ?? null)
            ?? ($shiftDef !== null ? $shiftDef['start_time'] : $this->extractPolicyFixedStart($policy));
        $endTime = $this->normalizeTime($dayConfig['end_time'] ?? null)
            ?? ($shiftDef !== null ? $shiftDef['end_time'] : $this->extractPolicyFixedEnd($policy));
        $breakMinutes = is_numeric($dayConfig['break_minutes'] ?? null)
            ? max(0, (int) $dayConfig['break_minutes'])
            : 0;
        $crossesMidnight = (bool) ($dayConfig['crosses_midnight'] ?? false)
            || ($shiftDef !== null && $shiftDef['crosses_midnight'])
            || $this->timesCrossMidnight($startTime, $endTime);
        $requiredMinutes = is_numeric($dayConfig['required_daily_minutes'] ?? null)
            ? max(0, (int) $dayConfig['required_daily_minutes'])
            : $this->computeDurationMinutes($startTime, $endTime, $crossesMidnight, $breakMinutes);

        return new ResolvedDaySchedule(
            date: $dateString,
            dayOfWeekIso: $dayIso,
            source: $source,
            isWorkingDay: true,
            isHoliday: false,
            holidayName: null,
            workPattern: $isShift ? WorkSchedule::MODE_SHIFT : WorkSchedule::MODE_FIXED,
            shiftCode: $shiftDef !== null ? $shiftDef['code'] : $rawShiftCode,
            shiftName: $shiftDef !== null ? $shiftDef['name'] : null,
            startTime: $startTime,
            endTime: $endTime,
            crossesMidnight: $crossesMidnight,
            breakMinutes: $breakMinutes,
            earliestCheckIn: null,
            latestCheckIn: null,
            requiredDailyMinutes: $requiredMinutes,
            lateToleranceMinutes: $lateTolerance,
            policy: $policy,
            workScheduleId: $workScheduleId,
            workScheduleName: $workScheduleName,
        );
    }

    private function buildFromPolicyFallback(
        ?AttendancePolicy $policy,
        string $dateString,
        int $dayIso,
    ): ResolvedDaySchedule {
        if (! $policy instanceof AttendancePolicy) {
            $isWeekday = $dayIso >= 1 && $dayIso <= 5;

            return new ResolvedDaySchedule(
                date: $dateString,
                dayOfWeekIso: $dayIso,
                source: ResolvedDaySchedule::SOURCE_POLICY_FALLBACK,
                isWorkingDay: $isWeekday,
                isHoliday: false,
                holidayName: null,
                workPattern: $isWeekday ? WorkSchedule::MODE_FIXED : WorkSchedule::MODE_OFF,
                shiftCode: null,
                shiftName: null,
                startTime: $isWeekday ? '08:00' : null,
                endTime: $isWeekday ? '16:30' : null,
                crossesMidnight: false,
                breakMinutes: $isWeekday ? 60 : 0,
                earliestCheckIn: null,
                latestCheckIn: null,
                requiredDailyMinutes: $isWeekday ? 450 : 0,
                lateToleranceMinutes: 0,
                policy: null,
            );
        }

        $workingDays = is_array($policy->rules_json['working_days'] ?? null)
            ? array_map(static fn (mixed $day): int => (int) $day, $policy->rules_json['working_days'])
            : [1, 2, 3, 4, 5];

        $isWorkingDay = in_array($dayIso, $workingDays, true);
        $lateTolerance = $this->extractPolicyLateTolerance($policy);

        if (! $isWorkingDay) {
            return new ResolvedDaySchedule(
                date: $dateString,
                dayOfWeekIso: $dayIso,
                source: ResolvedDaySchedule::SOURCE_POLICY_FALLBACK,
                isWorkingDay: false,
                isHoliday: false,
                holidayName: null,
                workPattern: WorkSchedule::MODE_OFF,
                shiftCode: null,
                shiftName: null,
                startTime: null,
                endTime: null,
                crossesMidnight: false,
                breakMinutes: 0,
                earliestCheckIn: null,
                latestCheckIn: null,
                requiredDailyMinutes: 0,
                lateToleranceMinutes: $lateTolerance,
                policy: $policy,
            );
        }

        if ($policy->work_pattern === AttendancePolicy::PATTERN_FLEXI) {
            $flexi = is_array($policy->rules_json['flexi'] ?? null) ? $policy->rules_json['flexi'] : [];
            $earliest = $this->normalizeTime($flexi['earliest_check_in'] ?? null) ?? '06:30';
            $latest = $this->normalizeTime($flexi['latest_check_in'] ?? null) ?? '10:30';
            $required = max(60, (int) ($flexi['required_daily_minutes'] ?? 480));

            return new ResolvedDaySchedule(
                date: $dateString,
                dayOfWeekIso: $dayIso,
                source: ResolvedDaySchedule::SOURCE_POLICY_FALLBACK,
                isWorkingDay: true,
                isHoliday: false,
                holidayName: null,
                workPattern: WorkSchedule::MODE_FLEXI,
                shiftCode: null,
                shiftName: null,
                startTime: $earliest,
                endTime: $latest,
                crossesMidnight: false,
                breakMinutes: 0,
                earliestCheckIn: $earliest,
                latestCheckIn: $latest,
                requiredDailyMinutes: $required,
                lateToleranceMinutes: $lateTolerance,
                policy: $policy,
            );
        }

        if ($policy->work_pattern === AttendancePolicy::PATTERN_SHIFT) {
            $shifts = is_array($policy->rules_json['shifts'] ?? null) ? $policy->rules_json['shifts'] : [];
            $firstShift = is_array($shifts[0] ?? null) ? $shifts[0] : null;
            $shiftCode = is_array($firstShift) && is_string($firstShift['code'] ?? null) ? $firstShift['code'] : null;
            $shiftName = is_array($firstShift) && is_string($firstShift['name'] ?? null) ? $firstShift['name'] : null;
            $startTime = is_array($firstShift) ? $this->normalizeTime($firstShift['start_time'] ?? null) : null;
            $endTime = is_array($firstShift) ? $this->normalizeTime($firstShift['end_time'] ?? null) : null;
            $crossesMidnight = is_array($firstShift)
                && ((bool) ($firstShift['crosses_midnight'] ?? false) || $this->timesCrossMidnight($startTime, $endTime));

            return new ResolvedDaySchedule(
                date: $dateString,
                dayOfWeekIso: $dayIso,
                source: ResolvedDaySchedule::SOURCE_POLICY_FALLBACK,
                isWorkingDay: true,
                isHoliday: false,
                holidayName: null,
                workPattern: WorkSchedule::MODE_SHIFT,
                shiftCode: $shiftCode,
                shiftName: $shiftName,
                startTime: $startTime,
                endTime: $endTime,
                crossesMidnight: $crossesMidnight,
                breakMinutes: 0,
                earliestCheckIn: null,
                latestCheckIn: null,
                requiredDailyMinutes: $this->computeDurationMinutes($startTime, $endTime, $crossesMidnight, 0),
                lateToleranceMinutes: $lateTolerance,
                policy: $policy,
            );
        }

        $fixed = is_array($policy->rules_json['fixed'] ?? null) ? $policy->rules_json['fixed'] : [];
        $startTime = $this->normalizeTime($fixed['start_time'] ?? null) ?? '08:00';
        $endTime = $this->normalizeTime($fixed['end_time'] ?? null) ?? '16:30';
        $breakMinutes = max(0, (int) ($fixed['break_minutes'] ?? 0));
        $crossesMidnight = $this->timesCrossMidnight($startTime, $endTime);

        return new ResolvedDaySchedule(
            date: $dateString,
            dayOfWeekIso: $dayIso,
            source: ResolvedDaySchedule::SOURCE_POLICY_FALLBACK,
            isWorkingDay: true,
            isHoliday: false,
            holidayName: null,
            workPattern: WorkSchedule::MODE_FIXED,
            shiftCode: null,
            shiftName: null,
            startTime: $startTime,
            endTime: $endTime,
            crossesMidnight: $crossesMidnight,
            breakMinutes: $breakMinutes,
            earliestCheckIn: null,
            latestCheckIn: null,
            requiredDailyMinutes: $this->computeDurationMinutes($startTime, $endTime, $crossesMidnight, $breakMinutes),
            lateToleranceMinutes: $lateTolerance,
            policy: $policy,
        );
    }

    /**
     * Mirror PolicyManagementService::resolvePolicyForMember() using preloaded policies to avoid N+1 queries.
     *
     * @param  array<int, int>  $unitLineageIds
     * @param  Collection<int, AttendancePolicy>  $activePolicies
     */
    private function resolveFallbackPolicyFromPreloaded(
        Member $member,
        array $unitLineageIds,
        Collection $activePolicies,
    ): ?AttendancePolicy {
        if ($activePolicies->isEmpty()) {
            return null;
        }

        $memberPosition = is_string($member->position) ? strtolower(trim($member->position)) : null;

        /** @var array<int, array{score: int, priority: int, policy: AttendancePolicy}> $candidates */
        $candidates = [];

        foreach ($activePolicies as $policy) {
            $unitMatchDepth = null;

            if ($policy->unit_id !== null) {
                $idx = array_search($policy->unit_id, $unitLineageIds, true);
                if ($idx === false) {
                    continue;
                }
                $unitMatchDepth = (int) $idx;
            }

            $positionMatch = false;
            if ($policy->target_position !== null && trim($policy->target_position) !== '') {
                if ($memberPosition === null || $memberPosition !== strtolower(trim($policy->target_position))) {
                    continue;
                }
                $positionMatch = true;
            }

            $score = 0;
            if ($positionMatch) {
                $score += 1000;
            }
            if ($unitMatchDepth !== null) {
                $score += max(100, 500 - ($unitMatchDepth * 50));
            }
            if ($policy->is_default) {
                $score += 10;
            }

            $candidates[] = [
                'score' => $score,
                'priority' => $policy->priority,
                'policy' => $policy,
            ];
        }

        if ($candidates === []) {
            return $activePolicies->firstWhere('is_default', true) ?? $activePolicies->first();
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            if ($a['priority'] !== $b['priority']) {
                return $a['priority'] <=> $b['priority'];
            }

            return $a['policy']->id <=> $b['policy']->id;
        });

        return $candidates[0]['policy'];
    }

    /**
     * @return array{code: string, name: string|null, start_time: string|null, end_time: string|null, crosses_midnight: bool}|null
     */
    private function findShiftDefinition(?AttendancePolicy $policy, string $shiftCode): ?array
    {
        if (! $policy instanceof AttendancePolicy) {
            return null;
        }

        $shifts = is_array($policy->rules_json['shifts'] ?? null) ? $policy->rules_json['shifts'] : [];
        $needle = strtoupper(trim($shiftCode));

        foreach ($shifts as $shift) {
            if (! is_array($shift)) {
                continue;
            }

            $code = is_string($shift['code'] ?? null) ? strtoupper(trim($shift['code'])) : '';
            if ($code === $needle) {
                return [
                    'code' => (string) ($shift['code'] ?? $shiftCode),
                    'name' => is_string($shift['name'] ?? null) ? $shift['name'] : null,
                    'start_time' => $this->normalizeTime($shift['start_time'] ?? null),
                    'end_time' => $this->normalizeTime($shift['end_time'] ?? null),
                    'crosses_midnight' => (bool) ($shift['crosses_midnight'] ?? false),
                ];
            }
        }

        return null;
    }

    private function extractPolicyLateTolerance(?AttendancePolicy $policy): ?int
    {
        if (! $policy instanceof AttendancePolicy) {
            return null;
        }

        return max(0, (int) ($policy->rules_json['late_tolerance_minutes'] ?? 0));
    }

    private function extractPolicyFixedStart(?AttendancePolicy $policy): string
    {
        if ($policy instanceof AttendancePolicy && is_array($policy->rules_json['fixed'] ?? null)) {
            return $this->normalizeTime($policy->rules_json['fixed']['start_time'] ?? null) ?? '08:00';
        }

        return '08:00';
    }

    private function extractPolicyFixedEnd(?AttendancePolicy $policy): string
    {
        if ($policy instanceof AttendancePolicy && is_array($policy->rules_json['fixed'] ?? null)) {
            return $this->normalizeTime($policy->rules_json['fixed']['end_time'] ?? null) ?? '16:30';
        }

        return '16:30';
    }

    private function normalizeTime(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if (preg_match('/^(\d{2}:\d{2})(?::\d{2})?$/', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function timesCrossMidnight(?string $startTime, ?string $endTime): bool
    {
        if ($startTime === null || $endTime === null) {
            return false;
        }

        return $endTime <= $startTime;
    }

    private function computeDurationMinutes(
        ?string $startTime,
        ?string $endTime,
        bool $crossesMidnight,
        int $breakMinutes,
    ): ?int {
        if ($startTime === null || $endTime === null) {
            return null;
        }

        $base = CarbonImmutable::parse('2026-01-01 '.$startTime);
        $end = CarbonImmutable::parse('2026-01-01 '.$endTime);

        if ($crossesMidnight || $end->lessThanOrEqualTo($base)) {
            $end = $end->addDay();
        }

        return max(0, (int) $base->diffInMinutes($end) - max(0, $breakMinutes));
    }
}
