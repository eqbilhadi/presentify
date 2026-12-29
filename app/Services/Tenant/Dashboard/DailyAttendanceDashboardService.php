<?php

declare(strict_types=1);

namespace App\Services\Tenant\Dashboard;

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\Unit;
use App\Models\User;
use App\Services\Organization\DelegationService;
use App\Services\Organization\UnitHierarchyService;
use App\Services\Schedule\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DailyAttendanceDashboardService
{
    public const SCOPE_ALL = 'all';

    public const SCOPE_UNIT = 'unit';

    public const SCOPE_SELF = 'self';

    public const SCOPE_NONE = 'none';

    /** @var array<string, string> */
    private const STATUS_LABELS = [
        Attendance::STATUS_PRESENT => 'Tepat Waktu',
        Attendance::STATUS_LATE => 'Terlambat',
        Attendance::STATUS_EARLY_LEAVE => 'Pulang Cepat',
        Attendance::STATUS_ABSENT => 'Tanpa Keterangan',
        Attendance::STATUS_LEAVE => 'Izin / Cuti',
        Attendance::STATUS_HOLIDAY => 'Hari Libur',
    ];

    /** @var array<string, string> */
    private const METHOD_LABELS = [
        AttendancePolicy::METHOD_GPS_SELFIE => 'GPS + Selfie',
        AttendancePolicy::METHOD_WIFI_IP => 'WiFi / IP Kantor',
        AttendancePolicy::METHOD_QR_KIOSK => 'QR Kiosk',
        AttendancePolicy::METHOD_BROWSER_REMOTE => 'Browser Remote',
    ];

    /** @var array<string, string> */
    private const LEAVE_TYPE_LABELS = [
        LeaveRequest::TYPE_LEAVE => 'Cuti',
        LeaveRequest::TYPE_SICK => 'Sakit',
        LeaveRequest::TYPE_OFFICIAL_TRAVEL => 'Dinas Luar',
        LeaveRequest::TYPE_PERMIT => 'Izin',
    ];

    public function __construct(
        private readonly DelegationService $delegationService,
        private readonly UnitHierarchyService $unitHierarchyService,
        private readonly ScheduleResolverService $scheduleResolverService,
    ) {}

    /**
     * Build role-scoped daily attendance dashboard data for the active tenant.
     *
     * @return array{
     *     has_access: bool,
     *     scope: string,
     *     scope_label: string,
     *     scoped_unit_names: array<int, string>,
     *     selected_date: string,
     *     is_today: bool,
     *     timezone: string,
     *     metrics: array{
     *         total_members: int,
     *         present_count: int,
     *         on_time_count: int,
     *         late_count: int,
     *         leave_count: int,
     *         holiday_count: int,
     *         scheduled_off_count: int,
     *         absent_count: int,
     *         not_checked_in_count: int,
     *         attendance_rate: float,
     *         avg_late_minutes: int,
     *     }|null,
     *     hourly_check_ins: array<int, array{
     *         hour: string,
     *         label: string,
     *         on_time: int,
     *         late: int,
     *         total: int,
     *     }>,
     *     status_distribution: array<int, array{
     *         status: string,
     *         label: string,
     *         count: int,
     *         percentage: float,
     *     }>,
     *     live_feed: array<int, array{
     *         id: int,
     *         member_id: int,
     *         member_name: string,
     *         member_nip: string|null,
     *         unit_name: string|null,
     *         check_in_at: string|null,
     *         check_in_time: string,
     *         check_out_time: string|null,
     *         check_in_method: string|null,
     *         check_in_method_label: string,
     *         status: string,
     *         status_label: string,
     *         late_minutes: int,
     *         is_offline_sync: bool,
     *     }>,
     *     not_checked_in: array<int, array{
     *         member_id: int,
     *         name: string,
     *         nip: string|null,
     *         position: string|null,
     *         unit_name: string|null,
     *         status: string,
     *         status_label: string,
     *     }>,
     *     not_checked_in_total: int,
     *     personal_today: array{
     *         member_name: string,
     *         member_nip: string|null,
     *         position: string|null,
     *         unit_name: string|null,
     *         status: string,
     *         status_label: string,
     *         check_in_time: string|null,
     *         check_out_time: string|null,
     *         check_in_method_label: string|null,
     *         late_minutes: int,
     *         worked_minutes: int,
     *         leave_label: string|null,
     *     }|null,
     *     personal_recent: array<int, array{
     *         id: int,
     *         attendance_date: string,
     *         check_in_time: string|null,
     *         check_out_time: string|null,
     *         status: string,
     *         status_label: string,
     *         late_minutes: int,
     *         worked_minutes: int,
     *         check_in_method_label: string|null,
     *     }>,
     *     generated_at: string,
     * }
     */
    public function getDailyData(User $user, ?string $rawDate = null): array
    {
        $timezone = $this->resolveTenantTimezone();
        $now = CarbonImmutable::now($timezone);
        $selectedDate = $this->resolveSelectedDate($rawDate, $now);
        $dateString = $selectedDate->toDateString();
        $isToday = $dateString === $now->toDateString();

        $scopeContext = $this->resolveScopeContext($user, $now);
        $scope = $scopeContext['scope'];

        if ($scope === self::SCOPE_NONE) {
            return $this->emptyPayload(
                hasAccess: false,
                scope: self::SCOPE_NONE,
                scopeLabel: 'Akses terbatas',
                selectedDate: $dateString,
                isToday: $isToday,
                timezone: $timezone,
                generatedAt: $now->toIso8601String(),
            );
        }

        if ($scope === self::SCOPE_SELF) {
            $member = $scopeContext['self_member'];

            return $this->buildSelfPayload(
                member: $member,
                selectedDate: $selectedDate,
                isToday: $isToday,
                timezone: $timezone,
                generatedAt: $now->toIso8601String(),
            );
        }

        $members = $this->loadScopedMembers($scope, $scopeContext['unit_ids']);
        $memberIds = $members->pluck('id')->all();

        $attendances = $memberIds === []
            ? collect()
            : Attendance::query()
                ->with(['member:id,name,nip,position,unit_id', 'unit:id,name,code'])
                ->whereIn('member_id', $memberIds)
                ->whereDate('attendance_date', $dateString)
                ->get();

        $approvedLeaves = $memberIds === []
            ? collect()
            : LeaveRequest::query()
                ->whereIn('member_id', $memberIds)
                ->where('status', LeaveRequest::STATUS_APPROVED)
                ->whereDate('start_date', '<=', $dateString)
                ->whereDate('end_date', '>=', $dateString)
                ->get(['id', 'member_id', 'request_type']);

        $attendanceByMember = $attendances->keyBy('member_id');
        $leaveByMember = $approvedLeaves->keyBy('member_id');
        $resolvedSchedulesByMember = $members->isEmpty()
            ? []
            : $this->scheduleResolverService->resolveForMembersInRange($members, $selectedDate, $selectedDate);

        $onTimeCount = 0;
        $lateCount = 0;
        $leaveCount = 0;
        $holidayCount = 0;
        $scheduledOffCount = 0;
        $absentCount = 0;
        $totalLateMinutes = 0;

        /** @var array<int, array{member_id: int, name: string, nip: string|null, position: string|null, unit_name: string|null, status: string, status_label: string}> $notCheckedIn */
        $notCheckedIn = [];

        foreach ($members as $member) {
            /** @var Attendance|null $attendance */
            $attendance = $attendanceByMember->get($member->id);
            /** @var LeaveRequest|null $leave */
            $leave = $leaveByMember->get($member->id);
            $resolvedSchedule = $resolvedSchedulesByMember[$member->id][$dateString] ?? null;

            if ($attendance instanceof Attendance && $attendance->check_in_at !== null) {
                $isLate = $attendance->status === Attendance::STATUS_LATE || $attendance->late_minutes > 0;
                if ($isLate) {
                    $lateCount++;
                    $totalLateMinutes += $attendance->late_minutes;
                } else {
                    $onTimeCount++;
                }

                continue;
            }

            if ($attendance instanceof Attendance && $attendance->status === Attendance::STATUS_HOLIDAY) {
                $holidayCount++;

                continue;
            }

            if (
                ($attendance instanceof Attendance && $attendance->status === Attendance::STATUS_LEAVE)
                || $leave instanceof LeaveRequest
            ) {
                $leaveCount++;

                continue;
            }

            if ($attendance instanceof Attendance && $attendance->status === Attendance::STATUS_ABSENT) {
                $absentCount++;
                $notCheckedIn[] = [
                    'member_id' => $member->id,
                    'name' => $member->name,
                    'nip' => $member->nip,
                    'position' => $member->position,
                    'unit_name' => $member->unit?->name,
                    'status' => Attendance::STATUS_ABSENT,
                    'status_label' => 'Tanpa Keterangan',
                ];

                continue;
            }

            if ($resolvedSchedule instanceof ResolvedDaySchedule) {
                if ($resolvedSchedule->isHoliday) {
                    $holidayCount++;

                    continue;
                }

                if (! $resolvedSchedule->isWorkingDay) {
                    $scheduledOffCount++;

                    continue;
                }
            }

            $notCheckedIn[] = [
                'member_id' => $member->id,
                'name' => $member->name,
                'nip' => $member->nip,
                'position' => $member->position,
                'unit_name' => $member->unit?->name,
                'status' => 'pending',
                'status_label' => $isToday ? 'Belum Hadir' : 'Belum Tercatat',
            ];
        }

        $totalMembers = $members->count();
        $presentCount = $onTimeCount + $lateCount;
        $notCheckedInCount = count($notCheckedIn);
        $nonWorkingCount = $holidayCount + $scheduledOffCount;
        $expectedCount = max(0, $totalMembers - $leaveCount - $nonWorkingCount);
        $attendanceRate = $expectedCount > 0
            ? round(($presentCount / $expectedCount) * 100, 1)
            : 0.0;
        $avgLateMinutes = $lateCount > 0
            ? (int) round($totalLateMinutes / $lateCount)
            : 0;

        $checkedInRows = $attendances
            ->filter(static fn (Attendance $row): bool => $row->check_in_at !== null)
            ->sortByDesc(static fn (Attendance $row): int => $row->check_in_at?->getTimestamp() ?? 0)
            ->values();

        $hourlySeries = $this->buildHourlyDistribution($checkedInRows, $timezone);
        $statusDistribution = $this->buildStatusDistribution(
            onTimeCount: $onTimeCount,
            lateCount: $lateCount,
            leaveCount: $leaveCount,
            notCheckedInCount: $notCheckedInCount,
            totalMembers: max(1, $totalMembers - $nonWorkingCount),
        );

        $liveFeed = $checkedInRows
            ->take(20)
            ->map(fn (Attendance $row): array => $this->formatFeedRow($row, $timezone))
            ->values()
            ->all();

        usort($notCheckedIn, static function (array $a, array $b): int {
            $unitCmp = strcmp((string) ($a['unit_name'] ?? 'zzz'), (string) ($b['unit_name'] ?? 'zzz'));
            if ($unitCmp !== 0) {
                return $unitCmp;
            }

            return strcmp($a['name'], $b['name']);
        });

        $notCheckedInTotal = count($notCheckedIn);
        $limitedNotCheckedIn = array_slice($notCheckedIn, 0, 25);

        return [
            'has_access' => true,
            'scope' => $scope,
            'scope_label' => $scopeContext['scope_label'],
            'scoped_unit_names' => $scopeContext['unit_names'],
            'selected_date' => $dateString,
            'is_today' => $isToday,
            'timezone' => $timezone,
            'metrics' => [
                'total_members' => $totalMembers,
                'present_count' => $presentCount,
                'on_time_count' => $onTimeCount,
                'late_count' => $lateCount,
                'leave_count' => $leaveCount,
                'holiday_count' => $holidayCount,
                'scheduled_off_count' => $scheduledOffCount,
                'absent_count' => $absentCount,
                'not_checked_in_count' => $notCheckedInCount,
                'attendance_rate' => $attendanceRate,
                'avg_late_minutes' => $avgLateMinutes,
            ],
            'hourly_check_ins' => $hourlySeries,
            'status_distribution' => $statusDistribution,
            'live_feed' => $liveFeed,
            'not_checked_in' => $limitedNotCheckedIn,
            'not_checked_in_total' => $notCheckedInTotal,
            'personal_today' => null,
            'personal_recent' => [],
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *     scope: string,
     *     scope_label: string,
     *     unit_ids: array<int, int>,
     *     unit_names: array<int, string>,
     *     self_member: Member|null,
     * }
     */
    private function resolveScopeContext(User $user, CarbonImmutable $now): array
    {
        if (! $user->can('dashboard.daily.view')) {
            return [
                'scope' => self::SCOPE_NONE,
                'scope_label' => 'Akses terbatas',
                'unit_ids' => [],
                'unit_names' => [],
                'self_member' => null,
            ];
        }

        if ($user->hasAnyRole(['superadmin_saas', 'admin_tenant']) || $user->can('leave.approve_all_units')) {
            return [
                'scope' => self::SCOPE_ALL,
                'scope_label' => 'Seluruh unit aktif',
                'unit_ids' => [],
                'unit_names' => [],
                'self_member' => Member::findActiveForUser($user),
            ];
        }

        $member = Member::findActiveForUser($user);

        if ($user->hasRole('verifier') && $member instanceof Member) {
            $unitIds = $this->resolveVerifierUnitIds($member, $now);

            if ($unitIds !== []) {
                $unitNames = Unit::query()
                    ->whereIn('id', $unitIds)
                    ->orderBy('name')
                    ->pluck('name')
                    ->values()
                    ->all();

                return [
                    'scope' => self::SCOPE_UNIT,
                    'scope_label' => count($unitNames) === 1
                        ? "Unit {$unitNames[0]}"
                        : count($unitNames).' unit dalam cakupan verifikasi',
                    'unit_ids' => $unitIds,
                    'unit_names' => $unitNames,
                    'self_member' => $member,
                ];
            }
        }

        return [
            'scope' => self::SCOPE_SELF,
            'scope_label' => 'Ringkasan pribadi',
            'unit_ids' => [],
            'unit_names' => [],
            'self_member' => $member,
        ];
    }

    /**
     * Combine delegated/led unit scope with the verifier's own unit subtree.
     *
     * @return array<int, int>
     */
    private function resolveVerifierUnitIds(Member $member, CarbonImmutable $now): array
    {
        $ids = [];

        foreach ($this->delegationService->getAuthorizedUnitIdsForMember($member, $now) as $unitId) {
            $ids[$unitId] = $unitId;
        }

        if ($member->unit_id !== null) {
            $ownUnit = Unit::query()->active()->find($member->unit_id);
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

        $result = array_values($ids);
        sort($result);

        return $result;
    }

    /**
     * @param  array<int, int>  $unitIds
     * @return Collection<int, Member>
     */
    private function loadScopedMembers(string $scope, array $unitIds): Collection
    {
        $query = Member::query()
            ->active()
            ->with(['unit:id,name,code']);

        if ($scope === self::SCOPE_UNIT) {
            if ($unitIds === []) {
                return collect();
            }

            $query->where(static function (Builder $sub) use ($unitIds): void {
                $sub->whereIn('unit_id', $unitIds);
            });
        }

        return $query->orderBy('name')->get([
            'id',
            'name',
            'nip',
            'position',
            'unit_id',
            'status',
            'is_active',
        ]);
    }

    /**
     * @param  Collection<int, Attendance>  $checkedInRows
     * @return array<int, array{hour: string, label: string, on_time: int, late: int, total: int}>
     */
    private function buildHourlyDistribution(Collection $checkedInRows, string $timezone): array
    {
        $minHour = 6;
        $maxHour = 18;

        /** @var array<int, array{on_time: int, late: int}> $buckets */
        $buckets = [];

        foreach ($checkedInRows as $row) {
            if ($row->check_in_at === null) {
                continue;
            }

            $hour = (int) CarbonImmutable::instance($row->check_in_at)->setTimezone($timezone)->format('G');
            $minHour = min($minHour, $hour);
            $maxHour = max($maxHour, $hour);

            if (! isset($buckets[$hour])) {
                $buckets[$hour] = ['on_time' => 0, 'late' => 0];
            }

            $isLate = $row->status === Attendance::STATUS_LATE || $row->late_minutes > 0;
            if ($isLate) {
                $buckets[$hour]['late']++;
            } else {
                $buckets[$hour]['on_time']++;
            }
        }

        $series = [];

        for ($hour = $minHour; $hour <= $maxHour; $hour++) {
            $onTime = $buckets[$hour]['on_time'] ?? 0;
            $late = $buckets[$hour]['late'] ?? 0;
            $formatted = sprintf('%02d:00', $hour);

            $series[] = [
                'hour' => $formatted,
                'label' => $formatted,
                'on_time' => $onTime,
                'late' => $late,
                'total' => $onTime + $late,
            ];
        }

        return $series;
    }

    /**
     * @return array<int, array{status: string, label: string, count: int, percentage: float}>
     */
    private function buildStatusDistribution(
        int $onTimeCount,
        int $lateCount,
        int $leaveCount,
        int $notCheckedInCount,
        int $totalMembers,
    ): array {
        $denominator = max(1, $totalMembers);

        return [
            [
                'status' => 'on_time',
                'label' => 'Tepat Waktu',
                'count' => $onTimeCount,
                'percentage' => round(($onTimeCount / $denominator) * 100, 1),
            ],
            [
                'status' => 'late',
                'label' => 'Terlambat',
                'count' => $lateCount,
                'percentage' => round(($lateCount / $denominator) * 100, 1),
            ],
            [
                'status' => 'leave',
                'label' => 'Izin / Cuti',
                'count' => $leaveCount,
                'percentage' => round(($leaveCount / $denominator) * 100, 1),
            ],
            [
                'status' => 'not_checked_in',
                'label' => 'Belum Hadir',
                'count' => $notCheckedInCount,
                'percentage' => round(($notCheckedInCount / $denominator) * 100, 1),
            ],
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     member_id: int,
     *     member_name: string,
     *     member_nip: string|null,
     *     unit_name: string|null,
     *     check_in_at: string|null,
     *     check_in_time: string,
     *     check_out_time: string|null,
     *     check_in_method: string|null,
     *     check_in_method_label: string,
     *     status: string,
     *     status_label: string,
     *     late_minutes: int,
     *     is_offline_sync: bool,
     * }
     */
    private function formatFeedRow(Attendance $row, string $timezone): array
    {
        $checkInLocal = $row->check_in_at !== null
            ? CarbonImmutable::instance($row->check_in_at)->setTimezone($timezone)
            : null;
        $checkOutLocal = $row->check_out_at !== null
            ? CarbonImmutable::instance($row->check_out_at)->setTimezone($timezone)
            : null;
        $isLate = $row->status === Attendance::STATUS_LATE || $row->late_minutes > 0;
        $displayStatus = $isLate && $row->status === Attendance::STATUS_EARLY_LEAVE
            ? Attendance::STATUS_LATE
            : $row->status;

        return [
            'id' => $row->id,
            'member_id' => $row->member_id,
            'member_name' => $row->member->name,
            'member_nip' => $row->member->nip,
            'unit_name' => $row->unit?->name,
            'check_in_at' => $checkInLocal?->toIso8601String(),
            'check_in_time' => $checkInLocal !== null ? $checkInLocal->format('H:i') : '-',
            'check_out_time' => $checkOutLocal?->format('H:i'),
            'check_in_method' => $row->check_in_method,
            'check_in_method_label' => $row->check_in_method !== null
                ? (self::METHOD_LABELS[$row->check_in_method] ?? $row->check_in_method)
                : '-',
            'status' => $displayStatus,
            'status_label' => self::STATUS_LABELS[$displayStatus] ?? $displayStatus,
            'late_minutes' => $row->late_minutes,
            'is_offline_sync' => $row->is_offline_sync,
        ];
    }

    /**
     * @return array{
     *     has_access: bool,
     *     scope: string,
     *     scope_label: string,
     *     scoped_unit_names: array<int, string>,
     *     selected_date: string,
     *     is_today: bool,
     *     timezone: string,
     *     metrics: array{
     *         total_members: int,
     *         present_count: int,
     *         on_time_count: int,
     *         late_count: int,
     *         leave_count: int,
     *         holiday_count: int,
     *         scheduled_off_count: int,
     *         absent_count: int,
     *         not_checked_in_count: int,
     *         attendance_rate: float,
     *         avg_late_minutes: int,
     *     }|null,
     *     hourly_check_ins: array<int, array{hour: string, label: string, on_time: int, late: int, total: int}>,
     *     status_distribution: array<int, array{status: string, label: string, count: int, percentage: float}>,
     *     live_feed: array<int, array{id: int, member_id: int, member_name: string, member_nip: string|null, unit_name: string|null, check_in_at: string|null, check_in_time: string, check_out_time: string|null, check_in_method: string|null, check_in_method_label: string, status: string, status_label: string, late_minutes: int, is_offline_sync: bool}>,
     *     not_checked_in: array<int, array{member_id: int, name: string, nip: string|null, position: string|null, unit_name: string|null, status: string, status_label: string}>,
     *     not_checked_in_total: int,
     *     personal_today: array{
     *         member_name: string,
     *         member_nip: string|null,
     *         position: string|null,
     *         unit_name: string|null,
     *         status: string,
     *         status_label: string,
     *         check_in_time: string|null,
     *         check_out_time: string|null,
     *         check_in_method_label: string|null,
     *         late_minutes: int,
     *         worked_minutes: int,
     *         leave_label: string|null,
     *     }|null,
     *     personal_recent: array<int, array{
     *         id: int,
     *         attendance_date: string,
     *         check_in_time: string|null,
     *         check_out_time: string|null,
     *         status: string,
     *         status_label: string,
     *         late_minutes: int,
     *         worked_minutes: int,
     *         check_in_method_label: string|null,
     *     }>,
     *     generated_at: string,
     * }
     */
    private function buildSelfPayload(
        ?Member $member,
        CarbonImmutable $selectedDate,
        bool $isToday,
        string $timezone,
        string $generatedAt,
    ): array {
        $dateString = $selectedDate->toDateString();

        if (! $member instanceof Member) {
            return $this->emptyPayload(
                hasAccess: true,
                scope: self::SCOPE_SELF,
                scopeLabel: 'Ringkasan pribadi',
                selectedDate: $dateString,
                isToday: $isToday,
                timezone: $timezone,
                generatedAt: $generatedAt,
            );
        }

        $member->loadMissing(['unit:id,name']);

        $todayAttendance = Attendance::query()
            ->where('member_id', $member->id)
            ->whereDate('attendance_date', $dateString)
            ->first();

        $activeLeave = LeaveRequest::query()
            ->where('member_id', $member->id)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $dateString)
            ->whereDate('end_date', '>=', $dateString)
            ->first();

        $leaveLabel = $activeLeave instanceof LeaveRequest
            ? (self::LEAVE_TYPE_LABELS[$activeLeave->request_type] ?? ucfirst($activeLeave->request_type))
            : null;

        $resolvedSchedule = $this->scheduleResolverService->resolveForMemberOnDate($member, $selectedDate);

        $status = 'pending';
        $statusLabel = $isToday ? 'Belum Check-In' : 'Belum Tercatat';

        if ($todayAttendance instanceof Attendance) {
            $status = $todayAttendance->status;
            $statusLabel = self::STATUS_LABELS[$todayAttendance->status] ?? $todayAttendance->status;
        } elseif ($activeLeave instanceof LeaveRequest) {
            $status = Attendance::STATUS_LEAVE;
            $statusLabel = "Izin / Cuti ({$leaveLabel})";
        } elseif ($resolvedSchedule->isHoliday) {
            $status = Attendance::STATUS_HOLIDAY;
            $statusLabel = $resolvedSchedule->holidayName !== null
                ? "Hari Libur ({$resolvedSchedule->holidayName})"
                : 'Hari Libur';
        } elseif (! $resolvedSchedule->isWorkingDay) {
            $status = 'scheduled_off';
            $statusLabel = 'Hari Libur Jadwal';
        }

        $checkInLocal = $todayAttendance?->check_in_at !== null
            ? CarbonImmutable::instance($todayAttendance->check_in_at)->setTimezone($timezone)
            : null;
        $checkOutLocal = $todayAttendance?->check_out_at !== null
            ? CarbonImmutable::instance($todayAttendance->check_out_at)->setTimezone($timezone)
            : null;

        $recentRows = Attendance::query()
            ->where('member_id', $member->id)
            ->whereDate('attendance_date', '<=', $dateString)
            ->whereDate('attendance_date', '>=', $selectedDate->subDays(6)->toDateString())
            ->orderByDesc('attendance_date')
            ->get()
            ->map(static function (Attendance $row) use ($timezone): array {
                $inLocal = $row->check_in_at !== null
                    ? CarbonImmutable::instance($row->check_in_at)->setTimezone($timezone)
                    : null;
                $outLocal = $row->check_out_at !== null
                    ? CarbonImmutable::instance($row->check_out_at)->setTimezone($timezone)
                    : null;

                return [
                    'id' => $row->id,
                    'attendance_date' => $row->attendance_date->toDateString(),
                    'check_in_time' => $inLocal?->format('H:i'),
                    'check_out_time' => $outLocal?->format('H:i'),
                    'status' => $row->status,
                    'status_label' => self::STATUS_LABELS[$row->status] ?? $row->status,
                    'late_minutes' => $row->late_minutes,
                    'worked_minutes' => $row->worked_minutes,
                    'check_in_method_label' => $row->check_in_method !== null
                        ? (self::METHOD_LABELS[$row->check_in_method] ?? $row->check_in_method)
                        : null,
                ];
            })
            ->values()
            ->all();

        $presentCount = $todayAttendance instanceof Attendance && $todayAttendance->check_in_at !== null ? 1 : 0;
        $lateMinutes = $todayAttendance instanceof Attendance ? $todayAttendance->late_minutes : 0;
        $workedMinutes = $todayAttendance instanceof Attendance ? $todayAttendance->worked_minutes : 0;
        $isLateToday = $todayAttendance instanceof Attendance
            && $todayAttendance->check_in_at !== null
            && ($todayAttendance->status === Attendance::STATUS_LATE || $lateMinutes > 0);
        $lateCount = $isLateToday ? 1 : 0;
        $onTimeCount = $presentCount - $lateCount;
        $leaveCount = $status === Attendance::STATUS_LEAVE ? 1 : 0;
        $holidayCount = $status === Attendance::STATUS_HOLIDAY ? 1 : 0;
        $scheduledOffCount = $status === 'scheduled_off' ? 1 : 0;
        $notCheckedInCount = $presentCount === 0
            && $leaveCount === 0
            && $holidayCount === 0
            && $scheduledOffCount === 0
            ? 1
            : 0;

        return [
            'has_access' => true,
            'scope' => self::SCOPE_SELF,
            'scope_label' => 'Ringkasan pribadi',
            'scoped_unit_names' => $member->unit !== null ? [$member->unit->name] : [],
            'selected_date' => $dateString,
            'is_today' => $isToday,
            'timezone' => $timezone,
            'metrics' => [
                'total_members' => 1,
                'present_count' => $presentCount,
                'on_time_count' => $onTimeCount,
                'late_count' => $lateCount,
                'leave_count' => $leaveCount,
                'holiday_count' => $holidayCount,
                'scheduled_off_count' => $scheduledOffCount,
                'absent_count' => $status === Attendance::STATUS_ABSENT ? 1 : 0,
                'not_checked_in_count' => $notCheckedInCount,
                'attendance_rate' => $presentCount > 0 ? 100.0 : 0.0,
                'avg_late_minutes' => $lateMinutes,
            ],
            'hourly_check_ins' => [],
            'status_distribution' => [],
            'live_feed' => [],
            'not_checked_in' => [],
            'not_checked_in_total' => 0,
            'personal_today' => [
                'member_name' => $member->name,
                'member_nip' => $member->nip,
                'position' => $member->position,
                'unit_name' => $member->unit?->name,
                'status' => $status,
                'status_label' => $statusLabel,
                'check_in_time' => $checkInLocal?->format('H:i'),
                'check_out_time' => $checkOutLocal?->format('H:i'),
                'check_in_method_label' => $todayAttendance?->check_in_method !== null
                    ? (self::METHOD_LABELS[$todayAttendance->check_in_method] ?? $todayAttendance->check_in_method)
                    : null,
                'late_minutes' => $lateMinutes,
                'worked_minutes' => $workedMinutes,
                'leave_label' => $leaveLabel,
            ],
            'personal_recent' => $recentRows,
            'generated_at' => $generatedAt,
        ];
    }

    /**
     * @return array{
     *     has_access: bool,
     *     scope: string,
     *     scope_label: string,
     *     scoped_unit_names: array<int, string>,
     *     selected_date: string,
     *     is_today: bool,
     *     timezone: string,
     *     metrics: null,
     *     hourly_check_ins: array<int, never>,
     *     status_distribution: array<int, never>,
     *     live_feed: array<int, never>,
     *     not_checked_in: array<int, never>,
     *     not_checked_in_total: int,
     *     personal_today: null,
     *     personal_recent: array<int, never>,
     *     generated_at: string,
     * }
     */
    private function emptyPayload(
        bool $hasAccess,
        string $scope,
        string $scopeLabel,
        string $selectedDate,
        bool $isToday,
        string $timezone,
        string $generatedAt,
    ): array {
        return [
            'has_access' => $hasAccess,
            'scope' => $scope,
            'scope_label' => $scopeLabel,
            'scoped_unit_names' => [],
            'selected_date' => $selectedDate,
            'is_today' => $isToday,
            'timezone' => $timezone,
            'metrics' => null,
            'hourly_check_ins' => [],
            'status_distribution' => [],
            'live_feed' => [],
            'not_checked_in' => [],
            'not_checked_in_total' => 0,
            'personal_today' => null,
            'personal_recent' => [],
            'generated_at' => $generatedAt,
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

    private function resolveSelectedDate(?string $rawDate, CarbonImmutable $now): CarbonImmutable
    {
        if ($rawDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) === 1) {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d', $rawDate, $now->getTimezone());
            if ($parsed instanceof CarbonImmutable && $parsed->toDateString() === $rawDate) {
                return $parsed->startOfDay();
            }
        }

        return $now->startOfDay();
    }
}
