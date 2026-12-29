<?php

declare(strict_types=1);

namespace App\Services\Tenant\Dashboard;

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\OvertimeRequest;
use App\Models\Unit;
use App\Models\User;
use App\Services\Dashboard\DashboardCacheService;
use App\Services\Organization\DelegationService;
use App\Services\Organization\UnitHierarchyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class UnitAnalyticsDashboardService
{
    public const CACHE_SECTION = 'tenant.unit_analytics';

    public const SCOPE_ALL = 'all';

    public const SCOPE_UNIT = 'unit';

    /** @var array<int, int> */
    private const ALLOWED_MONTH_WINDOWS = [3, 6, 12];

    public function __construct(
        private readonly DelegationService $delegationService,
        private readonly UnitHierarchyService $unitHierarchyService,
        private readonly DashboardCacheService $dashboardCacheService,
    ) {}

    /**
     * Build multi-month attendance/punctuality trends, unit discipline comparison, overtime hours, and policy coverage.
     *
     * @return array{
     *     scope: string,
     *     scope_label: string,
     *     selected_month: string,
     *     date_from: string,
     *     date_to: string,
     *     months_window: int,
     *     selected_unit_id: int|null,
     *     timezone: string,
     *     metrics: array{
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *         avg_late_minutes: int,
     *         approved_overtime_hours: float,
     *         approved_overtime_requests_count: int,
     *         active_policies_count: int,
     *         scoped_units_count: int,
     *         total_records_in_month: int,
     *     },
     *     monthly_trend_series: array<int, array{
     *         period: string,
     *         label: string,
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *         total_records: int,
     *     }>,
     *     unit_discipline_comparison: array<int, array{
     *         unit_id: int,
     *         unit_name: string,
     *         on_time: int,
     *         late: int,
     *         leave_or_absent: int,
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *     }>,
     *     unit_overtime_series: array<int, array{
     *         unit_id: int,
     *         unit_name: string,
     *         overtime_hours: float,
     *         requests_count: int,
     *     }>,
     *     policy_coverage: array{
     *         total_active: int,
     *         has_default_policy: bool,
     *         default_policy_name: string|null,
     *         by_pattern: array<int, array{
     *             pattern: string,
     *             label: string,
     *             count: int,
     *         }>,
     *     },
     *     unit_summary_table: array<int, array{
     *         unit_id: int,
     *         unit_name: string,
     *         unit_code: string|null,
     *         depth: int,
     *         active_members_count: int,
     *         total_records: int,
     *         on_time_count: int,
     *         late_count: int,
     *         leave_count: int,
     *         absent_count: int,
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *         total_late_minutes: int,
     *         approved_overtime_hours: float,
     *         policy_name: string,
     *     }>,
     *     unit_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         depth: int,
     *     }>,
     *     generated_at: string,
     * }
     */
    public function getDashboardData(
        User $user,
        ?string $rawMonth = null,
        ?int $rawMonthsWindow = null,
        ?int $rawUnitId = null,
        bool $forceRefresh = false,
    ): array {
        $timezone = $this->resolveTenantTimezone();
        $now = CarbonImmutable::now($timezone);

        $selectedMonthStart = $this->resolveSelectedMonth($rawMonth, $now);
        $selectedMonth = $selectedMonthStart->format('Y-m');
        $monthsWindow = in_array($rawMonthsWindow, self::ALLOWED_MONTH_WINDOWS, true)
            ? $rawMonthsWindow
            : 6;

        $scopeContext = $this->resolveScopeContext($user, $now);

        return $this->dashboardCacheService->remember(
            section: self::CACHE_SECTION,
            params: [
                'scope' => $scopeContext['scope'],
                'unit_ids' => $scopeContext['unit_ids'],
                'month' => $selectedMonth,
                'months' => $monthsWindow,
                'unit_id' => $rawUnitId,
            ],
            ttlSeconds: DashboardCacheService::TTL_MULTI_MONTH,
            resolver: fn (): array => $this->computeDashboardData(
                scopeContext: $scopeContext,
                selectedMonthStart: $selectedMonthStart,
                monthsWindow: $monthsWindow,
                rawUnitId: $rawUnitId,
                timezone: $timezone,
                now: $now,
            ),
            forceRefresh: $forceRefresh,
        );
    }

    /**
     * @param  array{scope: string, scope_label: string, unit_ids: array<int, int>}  $scopeContext
     * @return array{
     *     scope: string,
     *     scope_label: string,
     *     selected_month: string,
     *     date_from: string,
     *     date_to: string,
     *     months_window: int,
     *     selected_unit_id: int|null,
     *     timezone: string,
     *     metrics: array{
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *         avg_late_minutes: int,
     *         approved_overtime_hours: float,
     *         approved_overtime_requests_count: int,
     *         active_policies_count: int,
     *         scoped_units_count: int,
     *         total_records_in_month: int,
     *     },
     *     monthly_trend_series: array<int, array{
     *         period: string,
     *         label: string,
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *         total_records: int,
     *     }>,
     *     unit_discipline_comparison: array<int, array{
     *         unit_id: int,
     *         unit_name: string,
     *         on_time: int,
     *         late: int,
     *         leave_or_absent: int,
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *     }>,
     *     unit_overtime_series: array<int, array{
     *         unit_id: int,
     *         unit_name: string,
     *         overtime_hours: float,
     *         requests_count: int,
     *     }>,
     *     policy_coverage: array{
     *         total_active: int,
     *         has_default_policy: bool,
     *         default_policy_name: string|null,
     *         by_pattern: array<int, array{
     *             pattern: string,
     *             label: string,
     *             count: int,
     *         }>,
     *     },
     *     unit_summary_table: array<int, array{
     *         unit_id: int,
     *         unit_name: string,
     *         unit_code: string|null,
     *         depth: int,
     *         active_members_count: int,
     *         total_records: int,
     *         on_time_count: int,
     *         late_count: int,
     *         leave_count: int,
     *         absent_count: int,
     *         attendance_rate: float,
     *         punctuality_rate: float,
     *         total_late_minutes: int,
     *         approved_overtime_hours: float,
     *         policy_name: string,
     *     }>,
     *     unit_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         depth: int,
     *     }>,
     *     generated_at: string,
     * }
     */
    private function computeDashboardData(
        array $scopeContext,
        CarbonImmutable $selectedMonthStart,
        int $monthsWindow,
        ?int $rawUnitId,
        string $timezone,
        CarbonImmutable $now,
    ): array {
        $selectedMonth = $selectedMonthStart->format('Y-m');
        $monthDateFrom = $selectedMonthStart->startOfMonth()->toDateString();
        $monthDateTo = $selectedMonthStart->endOfMonth()->toDateString();

        $scope = $scopeContext['scope'];
        $authorizedUnitIds = $scopeContext['unit_ids'];

        $allScopedUnits = Unit::query()
            ->active()
            ->when(
                $scope === self::SCOPE_UNIT,
                static fn ($query) => $authorizedUnitIds === []
                    ? $query->whereRaw('1 = 0')
                    : $query->whereIn('id', $authorizedUnitIds),
            )
            ->orderBy('path')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'depth', 'path']);

        $unitOptions = $allScopedUnits
            ->map(static fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => $unit->name,
                'code' => $unit->code,
                'depth' => $unit->depth,
            ])
            ->values()
            ->all();

        $selectedUnitId = null;
        $activeUnitIds = $allScopedUnits->pluck('id')->all();

        if ($rawUnitId !== null) {
            $targetUnit = $allScopedUnits->firstWhere('id', $rawUnitId);
            if ($targetUnit instanceof Unit) {
                $selectedUnitId = $targetUnit->id;
                $subtreeIds = $this->unitHierarchyService
                    ->descendantsQuery($targetUnit, true)
                    ->where('is_active', true)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                $activeUnitIds = array_values(array_intersect($activeUnitIds, $subtreeIds));
            }
        }

        $displayUnits = $allScopedUnits
            ->filter(static fn (Unit $unit): bool => in_array($unit->id, $activeUnitIds, true))
            ->values();

        $trendStart = $selectedMonthStart->subMonths($monthsWindow - 1)->startOfMonth();
        $trendStartDate = $trendStart->toDateString();

        $trendAttendances = $activeUnitIds === []
            ? collect()
            : Attendance::query()
                ->whereDate('attendance_date', '>=', $trendStartDate)
                ->whereDate('attendance_date', '<=', $monthDateTo)
                ->whereIn('unit_id', $activeUnitIds)
                ->get(['id', 'unit_id', 'attendance_date', 'status', 'late_minutes', 'check_in_at']);

        $monthlyTrendSeries = $this->buildMonthlyTrendSeries(
            trendStart: $trendStart,
            monthsWindow: $monthsWindow,
            attendances: $trendAttendances,
        );

        $monthAttendances = $trendAttendances
            ->filter(static function (Attendance $row) use ($monthDateFrom, $monthDateTo): bool {
                $dateStr = $row->attendance_date->toDateString();

                return $dateStr >= $monthDateFrom && $dateStr <= $monthDateTo;
            })
            ->values();

        $monthOvertimes = $activeUnitIds === []
            ? collect()
            : OvertimeRequest::query()
                ->where('status', OvertimeRequest::STATUS_APPROVED)
                ->whereDate('overtime_date', '>=', $monthDateFrom)
                ->whereDate('overtime_date', '<=', $monthDateTo)
                ->whereIn('unit_id', $activeUnitIds)
                ->get(['id', 'unit_id', 'duration_minutes', 'approved_minutes']);

        $memberCountsByUnit = $activeUnitIds === []
            ? []
            : Member::query()
                ->active()
                ->whereIn('unit_id', $activeUnitIds)
                ->selectRaw('unit_id, COUNT(*) as total')
                ->groupBy('unit_id')
                ->pluck('total', 'unit_id')
                ->map(static fn (mixed $count): int => (int) $count)
                ->all();

        $activePolicies = AttendancePolicy::query()
            ->active()
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get(['id', 'name', 'unit_id', 'work_pattern', 'is_default']);

        $defaultPolicy = $activePolicies->firstWhere('is_default', true);
        $policyByUnitId = [];
        foreach ($activePolicies as $policy) {
            if ($policy->unit_id !== null && ! isset($policyByUnitId[$policy->unit_id])) {
                $policyByUnitId[$policy->unit_id] = $policy->name;
            }
        }

        $policyCoverage = $this->buildPolicyCoverage($activePolicies, $defaultPolicy);

        /** @var array<int, array{on_time: int, late: int, leave: int, absent: int, holiday: int, total_late_minutes: int}> $unitStats */
        $unitStats = [];
        foreach ($displayUnits as $unit) {
            $unitStats[$unit->id] = [
                'on_time' => 0,
                'late' => 0,
                'leave' => 0,
                'absent' => 0,
                'holiday' => 0,
                'total_late_minutes' => 0,
            ];
        }

        $overallOnTime = 0;
        $overallLate = 0;
        $overallLeave = 0;
        $overallAbsent = 0;
        $overallLateMinutes = 0;

        foreach ($monthAttendances as $row) {
            $uId = $row->unit_id;
            $hasUnitBucket = $uId !== null && isset($unitStats[$uId]);

            if ($row->status === Attendance::STATUS_HOLIDAY) {
                if ($hasUnitBucket) {
                    $unitStats[$uId]['holiday']++;
                }

                continue;
            }

            if ($row->status === Attendance::STATUS_LEAVE) {
                $overallLeave++;
                if ($hasUnitBucket) {
                    $unitStats[$uId]['leave']++;
                }

                continue;
            }

            if ($row->status === Attendance::STATUS_ABSENT) {
                $overallAbsent++;
                if ($hasUnitBucket) {
                    $unitStats[$uId]['absent']++;
                }

                continue;
            }

            $isLate = $row->status === Attendance::STATUS_LATE || $row->late_minutes > 0;
            if ($isLate) {
                $overallLate++;
                $overallLateMinutes += $row->late_minutes;
                if ($hasUnitBucket) {
                    $unitStats[$uId]['late']++;
                    $unitStats[$uId]['total_late_minutes'] += $row->late_minutes;
                }
            } else {
                $overallOnTime++;
                if ($hasUnitBucket) {
                    $unitStats[$uId]['on_time']++;
                }
            }
        }

        /** @var array<int, array{minutes: int, count: int}> $overtimeByUnit */
        $overtimeByUnit = [];
        $totalOvertimeMinutes = 0;

        foreach ($monthOvertimes as $overtime) {
            $minutes = $overtime->approved_minutes ?? $overtime->duration_minutes;
            $totalOvertimeMinutes += $minutes;
            $uId = $overtime->unit_id;

            if ($uId !== null) {
                if (! isset($overtimeByUnit[$uId])) {
                    $overtimeByUnit[$uId] = ['minutes' => 0, 'count' => 0];
                }
                $overtimeByUnit[$uId]['minutes'] += $minutes;
                $overtimeByUnit[$uId]['count']++;
            }
        }

        $unitSummaryTable = [];
        $unitDisciplineComparison = [];
        $unitOvertimeSeries = [];

        foreach ($displayUnits as $unit) {
            $stats = $unitStats[$unit->id];
            $checkedIn = $stats['on_time'] + $stats['late'];
            $totalNonHoliday = $checkedIn + $stats['leave'] + $stats['absent'];
            $expected = $checkedIn + $stats['absent'];

            $attendanceRate = $expected > 0 ? round(($checkedIn / $expected) * 100, 1) : 0.0;
            $punctualityRate = $checkedIn > 0 ? round(($stats['on_time'] / $checkedIn) * 100, 1) : 0.0;
            $overtimeMinutes = $overtimeByUnit[$unit->id]['minutes'] ?? 0;
            $overtimeHours = round($overtimeMinutes / 60, 1);
            $overtimeCount = $overtimeByUnit[$unit->id]['count'] ?? 0;

            $policyName = $policyByUnitId[$unit->id]
                ?? ($defaultPolicy instanceof AttendancePolicy ? "{$defaultPolicy->name} (Default)" : 'Belum diatur');

            $unitSummaryTable[] = [
                'unit_id' => $unit->id,
                'unit_name' => $unit->name,
                'unit_code' => $unit->code,
                'depth' => $unit->depth,
                'active_members_count' => $memberCountsByUnit[$unit->id] ?? 0,
                'total_records' => $totalNonHoliday,
                'on_time_count' => $stats['on_time'],
                'late_count' => $stats['late'],
                'leave_count' => $stats['leave'],
                'absent_count' => $stats['absent'],
                'attendance_rate' => $attendanceRate,
                'punctuality_rate' => $punctualityRate,
                'total_late_minutes' => $stats['total_late_minutes'],
                'approved_overtime_hours' => $overtimeHours,
                'policy_name' => $policyName,
            ];

            if ($totalNonHoliday > 0) {
                $unitDisciplineComparison[] = [
                    'unit_id' => $unit->id,
                    'unit_name' => $unit->name,
                    'on_time' => $stats['on_time'],
                    'late' => $stats['late'],
                    'leave_or_absent' => $stats['leave'] + $stats['absent'],
                    'attendance_rate' => $attendanceRate,
                    'punctuality_rate' => $punctualityRate,
                ];
            }

            if ($overtimeMinutes > 0) {
                $unitOvertimeSeries[] = [
                    'unit_id' => $unit->id,
                    'unit_name' => $unit->name,
                    'overtime_hours' => $overtimeHours,
                    'requests_count' => $overtimeCount,
                ];
            }
        }

        usort($unitDisciplineComparison, static function (array $a, array $b): int {
            $totalA = $a['on_time'] + $a['late'] + $a['leave_or_absent'];
            $totalB = $b['on_time'] + $b['late'] + $b['leave_or_absent'];

            return $totalB <=> $totalA;
        });
        $unitDisciplineComparison = array_slice($unitDisciplineComparison, 0, 10);

        usort($unitOvertimeSeries, static fn (array $a, array $b): int => $b['overtime_hours'] <=> $a['overtime_hours']);
        $unitOvertimeSeries = array_slice($unitOvertimeSeries, 0, 10);

        $overallCheckedIn = $overallOnTime + $overallLate;
        $overallExpected = $overallCheckedIn + $overallAbsent;
        $overallAttendanceRate = $overallExpected > 0
            ? round(($overallCheckedIn / $overallExpected) * 100, 1)
            : 0.0;
        $overallPunctualityRate = $overallCheckedIn > 0
            ? round(($overallOnTime / $overallCheckedIn) * 100, 1)
            : 0.0;
        $overallAvgLateMinutes = $overallLate > 0
            ? (int) round($overallLateMinutes / $overallLate)
            : 0;

        return [
            'scope' => $scope,
            'scope_label' => $scopeContext['scope_label'],
            'selected_month' => $selectedMonth,
            'date_from' => $monthDateFrom,
            'date_to' => $monthDateTo,
            'months_window' => $monthsWindow,
            'selected_unit_id' => $selectedUnitId,
            'timezone' => $timezone,
            'metrics' => [
                'attendance_rate' => $overallAttendanceRate,
                'punctuality_rate' => $overallPunctualityRate,
                'avg_late_minutes' => $overallAvgLateMinutes,
                'approved_overtime_hours' => round($totalOvertimeMinutes / 60, 1),
                'approved_overtime_requests_count' => $monthOvertimes->count(),
                'active_policies_count' => $activePolicies->count(),
                'scoped_units_count' => $displayUnits->count(),
                'total_records_in_month' => $overallCheckedIn + $overallLeave + $overallAbsent,
            ],
            'monthly_trend_series' => $monthlyTrendSeries,
            'unit_discipline_comparison' => $unitDisciplineComparison,
            'unit_overtime_series' => $unitOvertimeSeries,
            'policy_coverage' => $policyCoverage,
            'unit_summary_table' => $unitSummaryTable,
            'unit_options' => $unitOptions,
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *     scope: string,
     *     scope_label: string,
     *     unit_ids: array<int, int>,
     * }
     */
    private function resolveScopeContext(User $user, CarbonImmutable $now): array
    {
        if ($user->hasAnyRole(['superadmin_saas', 'admin_tenant']) || $user->can('leave.approve_all_units')) {
            return [
                'scope' => self::SCOPE_ALL,
                'scope_label' => 'Seluruh unit aktif',
                'unit_ids' => [],
            ];
        }

        $actorMember = Member::findActiveForUser($user);
        if (! $actorMember instanceof Member) {
            return [
                'scope' => self::SCOPE_UNIT,
                'scope_label' => 'Profil pegawai belum terhubung',
                'unit_ids' => [],
            ];
        }

        $ids = [];

        foreach ($this->delegationService->getAuthorizedUnitIdsForMember($actorMember, $now) as $unitId) {
            $ids[$unitId] = $unitId;
        }

        if ($actorMember->unit_id !== null) {
            $ownUnit = Unit::query()->active()->find($actorMember->unit_id);
            if ($ownUnit instanceof Unit) {
                $descendantIds = $this->unitHierarchyService
                    ->descendantsQuery($ownUnit, true)
                    ->where('is_active', true)
                    ->pluck('id');

                foreach ($descendantIds as $unitId) {
                    $ids[(int) $unitId] = (int) $unitId;
                }
            }
        }

        $unitIds = array_values($ids);
        sort($unitIds);

        return [
            'scope' => self::SCOPE_UNIT,
            'scope_label' => count($unitIds) === 0
                ? 'Tidak ada unit dalam cakupan'
                : count($unitIds).' unit dalam cakupan analitik',
            'unit_ids' => $unitIds,
        ];
    }

    /**
     * @param  Collection<int, Attendance>  $attendances
     * @return array<int, array{period: string, label: string, attendance_rate: float, punctuality_rate: float, total_records: int}>
     */
    private function buildMonthlyTrendSeries(
        CarbonImmutable $trendStart,
        int $monthsWindow,
        Collection $attendances,
    ): array {
        /** @var array<string, array{on_time: int, late: int, absent: int, total: int}> $buckets */
        $buckets = [];

        for ($i = 0; $i < $monthsWindow; $i++) {
            $month = $trendStart->addMonths($i);
            $buckets[$month->format('Y-m')] = ['on_time' => 0, 'late' => 0, 'absent' => 0, 'total' => 0];
        }

        foreach ($attendances as $row) {
            if ($row->status === Attendance::STATUS_HOLIDAY) {
                continue;
            }

            $key = $row->attendance_date->format('Y-m');
            if (! isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['total']++;

            if ($row->status === Attendance::STATUS_LEAVE) {
                continue;
            }

            if ($row->status === Attendance::STATUS_ABSENT) {
                $buckets[$key]['absent']++;

                continue;
            }

            if ($row->status === Attendance::STATUS_LATE || $row->late_minutes > 0) {
                $buckets[$key]['late']++;
            } else {
                $buckets[$key]['on_time']++;
            }
        }

        $series = [];

        for ($i = 0; $i < $monthsWindow; $i++) {
            $month = $trendStart->addMonths($i);
            $key = $month->format('Y-m');
            $bucket = $buckets[$key];
            $checkedIn = $bucket['on_time'] + $bucket['late'];
            $expected = $checkedIn + $bucket['absent'];

            $series[] = [
                'period' => $key,
                'label' => $month->translatedFormat('M Y'),
                'attendance_rate' => $expected > 0 ? round(($checkedIn / $expected) * 100, 1) : 0.0,
                'punctuality_rate' => $checkedIn > 0 ? round(($bucket['on_time'] / $checkedIn) * 100, 1) : 0.0,
                'total_records' => $bucket['total'],
            ];
        }

        return $series;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, AttendancePolicy>  $activePolicies
     * @return array{
     *     total_active: int,
     *     has_default_policy: bool,
     *     default_policy_name: string|null,
     *     by_pattern: array<int, array{pattern: string, label: string, count: int}>,
     * }
     */
    private function buildPolicyCoverage(
        \Illuminate\Database\Eloquent\Collection $activePolicies,
        ?AttendancePolicy $defaultPolicy,
    ): array {
        $counts = [
            AttendancePolicy::PATTERN_FIXED => 0,
            AttendancePolicy::PATTERN_SHIFT => 0,
            AttendancePolicy::PATTERN_FLEXI => 0,
        ];

        foreach ($activePolicies as $policy) {
            if (array_key_exists($policy->work_pattern, $counts)) {
                $counts[$policy->work_pattern]++;
            }
        }

        return [
            'total_active' => $activePolicies->count(),
            'has_default_policy' => $defaultPolicy instanceof AttendancePolicy,
            'default_policy_name' => $defaultPolicy instanceof AttendancePolicy ? $defaultPolicy->name : null,
            'by_pattern' => [
                ['pattern' => AttendancePolicy::PATTERN_FIXED, 'label' => 'Jam Tetap (Fixed)', 'count' => $counts[AttendancePolicy::PATTERN_FIXED]],
                ['pattern' => AttendancePolicy::PATTERN_SHIFT, 'label' => 'Bergilir (Shift)', 'count' => $counts[AttendancePolicy::PATTERN_SHIFT]],
                ['pattern' => AttendancePolicy::PATTERN_FLEXI, 'label' => 'Fleksibel (Flexi)', 'count' => $counts[AttendancePolicy::PATTERN_FLEXI]],
            ],
        ];
    }

    private function resolveTenantTimezone(): string
    {
        $defaultPolicy = AttendancePolicy::query()
            ->active()
            ->default()
            ->first(['id', 'rules_json']);

        if ($defaultPolicy instanceof AttendancePolicy) {
            return $defaultPolicy->timezone();
        }

        return AttendancePolicy::resolveTimezone();
    }

    private function resolveSelectedMonth(?string $rawMonth, CarbonImmutable $now): CarbonImmutable
    {
        if ($rawMonth !== null && preg_match('/^\d{4}-\d{2}$/', $rawMonth) === 1) {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d', $rawMonth.'-01', $now->getTimezone());
            if ($parsed instanceof CarbonImmutable && $parsed->format('Y-m') === $rawMonth) {
                return $parsed->startOfMonth();
            }
        }

        return $now->startOfMonth();
    }
}
