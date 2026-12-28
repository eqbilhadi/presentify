<?php

declare(strict_types=1);

namespace App\Services\Tenant\Dashboard;

use App\Models\Approval;
use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendancePolicy;
use App\Models\Delegation;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\OvertimeRequest;
use App\Models\Unit;
use App\Models\User;
use App\Services\Organization\DelegationService;
use App\Services\Organization\UnitHierarchyService;
use App\Services\Workflow\ApprovalExecutionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

class ApprovalsDashboardService
{
    public const SCOPE_ALL = 'all';

    public const SCOPE_UNIT = 'unit';

    /** @var array<string, int> */
    private const RANGE_DAYS = [
        '7d' => 7,
        '14d' => 14,
        '30d' => 30,
    ];

    /** @var array<string, string> */
    private const LEAVE_TYPE_LABELS = [
        LeaveRequest::TYPE_LEAVE => 'Cuti',
        LeaveRequest::TYPE_SICK => 'Sakit',
        LeaveRequest::TYPE_OFFICIAL_TRAVEL => 'Dinas Luar',
        LeaveRequest::TYPE_PERMIT => 'Izin',
    ];

    /** @var array<string, string> */
    private const OVERTIME_TYPE_LABELS = [
        OvertimeRequest::TYPE_WORKDAY => 'Lembur Hari Kerja',
        OvertimeRequest::TYPE_WEEKEND => 'Lembur Akhir Pekan',
        OvertimeRequest::TYPE_HOLIDAY => 'Lembur Hari Libur',
    ];

    /** @var array<string, string> */
    private const CORRECTION_TYPE_LABELS = [
        AttendanceCorrectionRequest::TYPE_MISSED_CHECK_IN => 'Lupa Check-In',
        AttendanceCorrectionRequest::TYPE_MISSED_CHECK_OUT => 'Lupa Check-Out',
        AttendanceCorrectionRequest::TYPE_TIME_ADJUSTMENT => 'Penyesuaian Jam',
        AttendanceCorrectionRequest::TYPE_STATUS_CORRECTION => 'Koreksi Status',
    ];

    /** @var array<int, string> */
    private const TRACKED_APPROVABLE_TYPES = [
        LeaveRequest::class,
        OvertimeRequest::class,
        AttendanceCorrectionRequest::class,
    ];

    public function __construct(
        private readonly DelegationService $delegationService,
        private readonly UnitHierarchyService $unitHierarchyService,
        private readonly ApprovalExecutionService $approvalExecutionService,
    ) {}

    /**
     * Build role-scoped approvals, request volume, SLA, and active delegation metrics.
     *
     * @return array{
     *     scope: string,
     *     scope_label: string,
     *     range: string,
     *     request_type: string,
     *     delegation_scope: string,
     *     has_member_profile: bool,
     *     timezone: string,
     *     metrics: array{
     *         pending_count: int,
     *         actionable_by_me_count: int,
     *         overdue_24h_count: int,
     *         decided_in_range_count: int,
     *         avg_sla_hours: float,
     *         ocr_flagged_count: int,
     *         ocr_completed_in_range_count: int,
     *         active_delegations_count: int,
     *         delegated_pending_count: int,
     *     },
     *     request_volume_series: array<int, array{
     *         date: string,
     *         label: string,
     *         leave: int,
     *         overtime: int,
     *         correction: int,
     *         total: int,
     *     }>,
     *     sla_trend_series: array<int, array{
     *         date: string,
     *         label: string,
     *         avg_hours: float,
     *         decided_count: int,
     *     }>,
     *     priority_inbox: array<int, array{
     *         approval_id: int,
     *         approvable_id: int,
     *         category: string,
     *         category_label: string,
     *         sub_type_label: string,
     *         requester_name: string,
     *         requester_nip: string|null,
     *         unit_name: string|null,
     *         step_name: string,
     *         step_order: int,
     *         submitted_at: string,
     *         waiting_hours: float,
     *         is_overdue: bool,
     *         ocr_status: string,
     *         ocr_note: string|null,
     *         summary_period: string,
     *         reason: string|null,
     *         can_act: bool,
     *         via_delegation: bool,
     *     }>,
     *     priority_inbox_total: int,
     *     active_delegations: array<int, array{
     *         id: int,
     *         from_member_name: string,
     *         from_member_nip: string|null,
     *         to_member_name: string,
     *         to_member_nip: string|null,
     *         unit_name: string,
     *         starts_at: string,
     *         ends_at: string,
     *         remaining_hours: float,
     *         notes: string|null,
     *         is_mine: bool,
     *     }>,
     *     generated_at: string,
     * }
     */
    public function getDashboardData(
        User $user,
        ?string $rawRange = null,
        ?string $rawRequestType = null,
        ?string $rawDelegationScope = null,
    ): array {
        $timezone = $this->resolveTenantTimezone();
        $now = CarbonImmutable::now($timezone);
        $range = $this->normalizeRange($rawRange);
        $days = self::RANGE_DAYS[$range];
        $requestType = $this->normalizeRequestType($rawRequestType);
        $delegationScope = $rawDelegationScope === 'mine' ? 'mine' : 'all';

        $scopeContext = $this->resolveScopeContext($user, $now);
        $scope = $scopeContext['scope'];
        $unitIds = $scopeContext['unit_ids'];
        $actorMember = $scopeContext['actor_member'];
        $canApproveAllUnits = $actorMember instanceof Member
            && $this->approvalExecutionService->memberCanApproveAllUnits($actorMember, $user);

        $appTimezone = is_string(config('app.timezone')) && config('app.timezone') !== ''
            ? config('app.timezone')
            : 'UTC';
        $windowStart = $now->subDays($days - 1)->startOfDay();
        $windowStartDb = $windowStart->setTimezone($appTimezone);
        $windowEndDb = $now->endOfDay()->setTimezone($appTimezone);

        $leaveRequests = LeaveRequest::query()
            ->where(static function ($query) use ($windowStartDb, $windowEndDb): void {
                $query->whereBetween('submitted_at', [$windowStartDb, $windowEndDb])
                    ->orWhere(static function ($fallback) use ($windowStartDb, $windowEndDb): void {
                        $fallback->whereNull('submitted_at')
                            ->whereBetween('created_at', [$windowStartDb, $windowEndDb]);
                    });
            })
            ->where('status', '!=', LeaveRequest::STATUS_DRAFT)
            ->when(
                $scope === self::SCOPE_UNIT,
                static fn ($query) => $unitIds === []
                    ? $query->whereRaw('1 = 0')
                    : $query->whereIn('unit_id', $unitIds),
            )
            ->get(['id', 'unit_id', 'status', 'submitted_at', 'created_at', 'attachment_path', 'ocr_payload']);

        $overtimeRequests = OvertimeRequest::query()
            ->where(static function ($query) use ($windowStartDb, $windowEndDb): void {
                $query->whereBetween('submitted_at', [$windowStartDb, $windowEndDb])
                    ->orWhere(static function ($fallback) use ($windowStartDb, $windowEndDb): void {
                        $fallback->whereNull('submitted_at')
                            ->whereBetween('created_at', [$windowStartDb, $windowEndDb]);
                    });
            })
            ->where('status', '!=', OvertimeRequest::STATUS_DRAFT)
            ->when(
                $scope === self::SCOPE_UNIT,
                static fn ($query) => $unitIds === []
                    ? $query->whereRaw('1 = 0')
                    : $query->whereIn('unit_id', $unitIds),
            )
            ->get(['id', 'unit_id', 'status', 'submitted_at', 'created_at']);

        $correctionRequests = AttendanceCorrectionRequest::query()
            ->where(static function ($query) use ($windowStartDb, $windowEndDb): void {
                $query->whereBetween('submitted_at', [$windowStartDb, $windowEndDb])
                    ->orWhere(static function ($fallback) use ($windowStartDb, $windowEndDb): void {
                        $fallback->whereNull('submitted_at')
                            ->whereBetween('created_at', [$windowStartDb, $windowEndDb]);
                    });
            })
            ->where('status', '!=', AttendanceCorrectionRequest::STATUS_DRAFT)
            ->when(
                $scope === self::SCOPE_UNIT,
                static fn ($query) => $unitIds === []
                    ? $query->whereRaw('1 = 0')
                    : $query->whereIn('unit_id', $unitIds),
            )
            ->get(['id', 'unit_id', 'status', 'submitted_at', 'created_at']);

        $volumeSeries = $this->buildRequestVolumeSeries(
            windowStart: $windowStart,
            days: $days,
            timezone: $timezone,
            leaveRequests: $leaveRequests,
            overtimeRequests: $overtimeRequests,
            correctionRequests: $correctionRequests,
        );

        $ocrCompletedInRange = $leaveRequests->filter(static function (LeaveRequest $leave): bool {
            $payload = $leave->ocr_payload;

            return is_array($payload) && ($payload['status'] ?? null) === 'completed';
        })->count();

        $decidedApprovals = Approval::query()
            ->whereIn('status', [Approval::STATUS_APPROVED, Approval::STATUS_REJECTED])
            ->whereIn('approvable_type', self::TRACKED_APPROVABLE_TYPES)
            ->whereNotNull('acted_at')
            ->whereBetween('acted_at', [$windowStartDb, $windowEndDb])
            ->with(['approvable'])
            ->get();

        $scopedDecidedApprovals = $decidedApprovals->filter(
            fn (Approval $approval): bool => $this->isApprovalInScope($approval, $scope, $unitIds, $actorMember),
        )->values();

        [$slaTrendSeries, $avgSlaHours] = $this->buildSlaTrendAndAverage(
            windowStart: $windowStart,
            days: $days,
            timezone: $timezone,
            decidedApprovals: $scopedDecidedApprovals,
        );

        $pendingCandidates = Approval::query()
            ->where('status', Approval::STATUS_PENDING)
            ->whereIn('approvable_type', self::TRACKED_APPROVABLE_TYPES)
            ->with(['approvable'])
            ->orderBy('created_at')
            ->get();

        $this->eagerLoadApprovableDetails($pendingCandidates);

        $allPriorityRows = [];
        $actionableByMeCount = 0;
        $overdue24hCount = 0;
        $ocrFlaggedCount = 0;
        $delegatedPendingCount = 0;

        foreach ($pendingCandidates as $approval) {
            $approvable = $approval->approvable;
            if (! $this->isActivePendingApprovable($approvable, $approval->step_order)) {
                continue;
            }

            if (! $this->isApprovalInScope($approval, $scope, $unitIds, $actorMember)) {
                continue;
            }

            $canAct = false;
            $viaDelegation = false;

            if ($actorMember instanceof Member) {
                $auth = $this->approvalExecutionService->canMemberActOnApproval(
                    $actorMember,
                    $approval,
                    $now,
                    $canApproveAllUnits,
                );
                $canAct = $auth['authorized'];
                $viaDelegation = $auth['via_delegation'];
            }

            if ($canAct) {
                $actionableByMeCount++;
                if ($viaDelegation) {
                    $delegatedPendingCount++;
                }
            }

            $formatted = $this->formatPriorityRow(
                approval: $approval,
                now: $now,
                timezone: $timezone,
                canAct: $canAct,
                viaDelegation: $viaDelegation,
            );

            if ($formatted === null) {
                continue;
            }

            if ($formatted['is_overdue']) {
                $overdue24hCount++;
            }

            if (in_array($formatted['ocr_status'], ['mismatch', 'failed'], true)) {
                $ocrFlaggedCount++;
            }

            $allPriorityRows[] = $formatted;
        }

        $filteredPriorityRows = $requestType === 'all'
            ? $allPriorityRows
            : array_values(array_filter(
                $allPriorityRows,
                static fn (array $row): bool => $row['category'] === $requestType,
            ));

        $priorityInboxTotal = count($filteredPriorityRows);
        $limitedPriorityInbox = array_slice($filteredPriorityRows, 0, 15);

        $activeDelegationsQuery = Delegation::query()
            ->activeAt($now)
            ->with([
                'fromMember:id,name,nip',
                'toMember:id,name,nip',
                'unit:id,name,code',
            ])
            ->orderBy('ends_at');

        if ($scope === self::SCOPE_UNIT) {
            $activeDelegationsQuery->where(static function ($query) use ($unitIds, $actorMember): void {
                if ($unitIds !== []) {
                    $query->whereIn('unit_id', $unitIds);
                } else {
                    $query->whereRaw('1 = 0');
                }

                if ($actorMember instanceof Member) {
                    $query->orWhere('from_member_id', $actorMember->id)
                        ->orWhere('to_member_id', $actorMember->id);
                }
            });
        }

        $allActiveDelegations = $activeDelegationsQuery->get();

        $formattedDelegations = $allActiveDelegations
            ->map(static function (Delegation $delegation) use ($now, $timezone, $actorMember): array {
                $startsAtLocal = CarbonImmutable::instance($delegation->starts_at)->setTimezone($timezone);
                $endsAtLocal = CarbonImmutable::instance($delegation->ends_at)->setTimezone($timezone);
                $remainingHours = max(0.0, round($now->diffInMinutes($endsAtLocal, false) / 60, 1));
                $isMine = $actorMember instanceof Member
                    && ($delegation->from_member_id === $actorMember->id || $delegation->to_member_id === $actorMember->id);

                return [
                    'id' => $delegation->id,
                    'from_member_name' => $delegation->fromMember->name,
                    'from_member_nip' => $delegation->fromMember->nip,
                    'to_member_name' => $delegation->toMember->name,
                    'to_member_nip' => $delegation->toMember->nip,
                    'unit_name' => $delegation->unit->name,
                    'starts_at' => $startsAtLocal->toIso8601String(),
                    'ends_at' => $endsAtLocal->toIso8601String(),
                    'remaining_hours' => $remainingHours,
                    'notes' => $delegation->notes,
                    'is_mine' => $isMine,
                ];
            })
            ->values()
            ->all();

        $activeDelegationsCount = count($formattedDelegations);

        $visibleDelegations = ($delegationScope === 'mine' && $actorMember instanceof Member)
            ? array_values(array_filter(
                $formattedDelegations,
                static fn (array $item): bool => $item['is_mine'],
            ))
            : $formattedDelegations;

        return [
            'scope' => $scope,
            'scope_label' => $scopeContext['scope_label'],
            'range' => $range,
            'request_type' => $requestType,
            'delegation_scope' => $actorMember instanceof Member ? $delegationScope : 'all',
            'has_member_profile' => $actorMember instanceof Member,
            'timezone' => $timezone,
            'metrics' => [
                'pending_count' => count($allPriorityRows),
                'actionable_by_me_count' => $actionableByMeCount,
                'overdue_24h_count' => $overdue24hCount,
                'decided_in_range_count' => $scopedDecidedApprovals->count(),
                'avg_sla_hours' => $avgSlaHours,
                'ocr_flagged_count' => $ocrFlaggedCount,
                'ocr_completed_in_range_count' => $ocrCompletedInRange,
                'active_delegations_count' => $activeDelegationsCount,
                'delegated_pending_count' => $delegatedPendingCount,
            ],
            'request_volume_series' => $volumeSeries,
            'sla_trend_series' => $slaTrendSeries,
            'priority_inbox' => $limitedPriorityInbox,
            'priority_inbox_total' => $priorityInboxTotal,
            'active_delegations' => $visibleDelegations,
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *     scope: string,
     *     scope_label: string,
     *     unit_ids: array<int, int>,
     *     actor_member: Member|null,
     * }
     */
    private function resolveScopeContext(User $user, CarbonImmutable $now): array
    {
        $actorMember = Member::findActiveForUser($user);

        if ($user->hasAnyRole(['superadmin_saas', 'admin_tenant']) || $user->can('leave.approve_all_units')) {
            return [
                'scope' => self::SCOPE_ALL,
                'scope_label' => 'Seluruh unit aktif',
                'unit_ids' => [],
                'actor_member' => $actorMember,
            ];
        }

        if (! $actorMember instanceof Member) {
            return [
                'scope' => self::SCOPE_UNIT,
                'scope_label' => 'Profil pegawai belum terhubung',
                'unit_ids' => [],
                'actor_member' => null,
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

        $unitNames = $unitIds === []
            ? []
            : Unit::query()->whereIn('id', $unitIds)->orderBy('name')->pluck('name')->values()->all();

        $scopeLabel = match (count($unitNames)) {
            0 => 'Tidak ada unit dalam cakupan',
            1 => "Unit {$unitNames[0]}",
            default => count($unitNames).' unit dalam cakupan persetujuan',
        };

        return [
            'scope' => self::SCOPE_UNIT,
            'scope_label' => $scopeLabel,
            'unit_ids' => $unitIds,
            'actor_member' => $actorMember,
        ];
    }

    /**
     * @param  array<int, int>  $unitIds
     */
    private function isApprovalInScope(
        Approval $approval,
        string $scope,
        array $unitIds,
        ?Member $actorMember,
    ): bool {
        if ($scope === self::SCOPE_ALL) {
            return true;
        }

        if ($actorMember instanceof Member && (
            $approval->assigned_member_id === $actorMember->id
            || $approval->acted_by_member_id === $actorMember->id
        )) {
            return true;
        }

        if ($unitIds === []) {
            return false;
        }

        $approvable = $approval->approvable;

        if (
            $approvable instanceof LeaveRequest
            || $approvable instanceof OvertimeRequest
            || $approvable instanceof AttendanceCorrectionRequest
        ) {
            $targetUnitId = $approvable->unit_id;
            if ($targetUnitId === null) {
                $approvable->loadMissing('member:id,unit_id');
                $targetUnitId = $approvable->member->unit_id;
            }

            return $targetUnitId !== null && in_array($targetUnitId, $unitIds, true);
        }

        return false;
    }

    private function isActivePendingApprovable(mixed $approvable, int $stepOrder): bool
    {
        if (
            $approvable instanceof LeaveRequest
            || $approvable instanceof OvertimeRequest
            || $approvable instanceof AttendanceCorrectionRequest
        ) {
            return $approvable->status === LeaveRequest::STATUS_PENDING
                && $approvable->current_step === $stepOrder;
        }

        return false;
    }

    /**
     * @param  Collection<int, Approval>  $approvals
     */
    private function eagerLoadApprovableDetails(Collection $approvals): void
    {
        $leaveIds = [];
        $overtimeIds = [];
        $correctionIds = [];

        foreach ($approvals as $approval) {
            if ($approval->approvable_type === LeaveRequest::class) {
                $leaveIds[] = $approval->approvable_id;
            } elseif ($approval->approvable_type === OvertimeRequest::class) {
                $overtimeIds[] = $approval->approvable_id;
            } elseif ($approval->approvable_type === AttendanceCorrectionRequest::class) {
                $correctionIds[] = $approval->approvable_id;
            }
        }

        $leavesById = $leaveIds === []
            ? collect()
            : LeaveRequest::query()
                ->with(['member:id,name,nip,unit_id', 'unit:id,name,code'])
                ->whereIn('id', array_values(array_unique($leaveIds)))
                ->get()
                ->keyBy('id');

        $overtimesById = $overtimeIds === []
            ? collect()
            : OvertimeRequest::query()
                ->with(['member:id,name,nip,unit_id', 'unit:id,name,code'])
                ->whereIn('id', array_values(array_unique($overtimeIds)))
                ->get()
                ->keyBy('id');

        $correctionsById = $correctionIds === []
            ? collect()
            : AttendanceCorrectionRequest::query()
                ->with(['member:id,name,nip,unit_id', 'unit:id,name,code'])
                ->whereIn('id', array_values(array_unique($correctionIds)))
                ->get()
                ->keyBy('id');

        foreach ($approvals as $approval) {
            if ($approval->approvable_type === LeaveRequest::class && $leavesById->has($approval->approvable_id)) {
                $approval->setRelation('approvable', $leavesById->get($approval->approvable_id));
            } elseif ($approval->approvable_type === OvertimeRequest::class && $overtimesById->has($approval->approvable_id)) {
                $approval->setRelation('approvable', $overtimesById->get($approval->approvable_id));
            } elseif ($approval->approvable_type === AttendanceCorrectionRequest::class && $correctionsById->has($approval->approvable_id)) {
                $approval->setRelation('approvable', $correctionsById->get($approval->approvable_id));
            }
        }
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaveRequests
     * @param  Collection<int, OvertimeRequest>  $overtimeRequests
     * @param  Collection<int, AttendanceCorrectionRequest>  $correctionRequests
     * @return array<int, array{date: string, label: string, leave: int, overtime: int, correction: int, total: int}>
     */
    private function buildRequestVolumeSeries(
        CarbonImmutable $windowStart,
        int $days,
        string $timezone,
        Collection $leaveRequests,
        Collection $overtimeRequests,
        Collection $correctionRequests,
    ): array {
        /** @var array<string, array{leave: int, overtime: int, correction: int}> $buckets */
        $buckets = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $windowStart->addDays($i);
            $buckets[$day->toDateString()] = ['leave' => 0, 'overtime' => 0, 'correction' => 0];
        }

        foreach ($leaveRequests as $item) {
            $ts = $item->submitted_at ?? $item->created_at;
            if ($ts === null) {
                continue;
            }
            $key = CarbonImmutable::instance($ts)->setTimezone($timezone)->toDateString();
            if (isset($buckets[$key])) {
                $buckets[$key]['leave']++;
            }
        }

        foreach ($overtimeRequests as $item) {
            $ts = $item->submitted_at ?? $item->created_at;
            if ($ts === null) {
                continue;
            }
            $key = CarbonImmutable::instance($ts)->setTimezone($timezone)->toDateString();
            if (isset($buckets[$key])) {
                $buckets[$key]['overtime']++;
            }
        }

        foreach ($correctionRequests as $item) {
            $ts = $item->submitted_at ?? $item->created_at;
            if ($ts === null) {
                continue;
            }
            $key = CarbonImmutable::instance($ts)->setTimezone($timezone)->toDateString();
            if (isset($buckets[$key])) {
                $buckets[$key]['correction']++;
            }
        }

        $series = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $windowStart->addDays($i);
            $key = $day->toDateString();
            $counts = $buckets[$key];

            $series[] = [
                'date' => $key,
                'label' => $day->format('d/m'),
                'leave' => $counts['leave'],
                'overtime' => $counts['overtime'],
                'correction' => $counts['correction'],
                'total' => $counts['leave'] + $counts['overtime'] + $counts['correction'],
            ];
        }

        return $series;
    }

    /**
     * @param  SupportCollection<int, Approval>  $decidedApprovals
     * @return array{
     *     0: array<int, array{date: string, label: string, avg_hours: float, decided_count: int}>,
     *     1: float,
     * }
     */
    private function buildSlaTrendAndAverage(
        CarbonImmutable $windowStart,
        int $days,
        string $timezone,
        SupportCollection $decidedApprovals,
    ): array {
        /** @var array<string, array{total_minutes: float, count: int}> $buckets */
        $buckets = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $windowStart->addDays($i);
            $buckets[$day->toDateString()] = ['total_minutes' => 0.0, 'count' => 0];
        }

        $grandMinutes = 0.0;
        $grandCount = 0;

        foreach ($decidedApprovals as $approval) {
            if ($approval->acted_at === null || $approval->created_at === null) {
                continue;
            }

            $createdAt = CarbonImmutable::instance($approval->created_at);
            $actedAt = CarbonImmutable::instance($approval->acted_at);
            $turnaroundMinutes = max(0.0, $createdAt->diffInMinutes($actedAt, false));

            $grandMinutes += $turnaroundMinutes;
            $grandCount++;

            $dayKey = $actedAt->setTimezone($timezone)->toDateString();
            if (isset($buckets[$dayKey])) {
                $buckets[$dayKey]['total_minutes'] += $turnaroundMinutes;
                $buckets[$dayKey]['count']++;
            }
        }

        $series = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $windowStart->addDays($i);
            $key = $day->toDateString();
            $bucket = $buckets[$key];
            $avgHours = $bucket['count'] > 0
                ? round(($bucket['total_minutes'] / $bucket['count']) / 60, 1)
                : 0.0;

            $series[] = [
                'date' => $key,
                'label' => $day->format('d/m'),
                'avg_hours' => $avgHours,
                'decided_count' => $bucket['count'],
            ];
        }

        $overallAvgHours = $grandCount > 0
            ? round(($grandMinutes / $grandCount) / 60, 1)
            : 0.0;

        return [$series, $overallAvgHours];
    }

    /**
     * @return array{
     *     approval_id: int,
     *     approvable_id: int,
     *     category: string,
     *     category_label: string,
     *     sub_type_label: string,
     *     requester_name: string,
     *     requester_nip: string|null,
     *     unit_name: string|null,
     *     step_name: string,
     *     step_order: int,
     *     submitted_at: string,
     *     waiting_hours: float,
     *     is_overdue: bool,
     *     ocr_status: string,
     *     ocr_note: string|null,
     *     summary_period: string,
     *     reason: string|null,
     *     can_act: bool,
     *     via_delegation: bool,
     * }|null
     */
    private function formatPriorityRow(
        Approval $approval,
        CarbonImmutable $now,
        string $timezone,
        bool $canAct,
        bool $viaDelegation,
    ): ?array {
        $approvable = $approval->approvable;
        $createdAt = $approval->created_at !== null
            ? CarbonImmutable::instance($approval->created_at)->setTimezone($timezone)
            : $now;
        $waitingHours = max(0.0, round($createdAt->diffInMinutes($now, false) / 60, 1));

        if ($approvable instanceof LeaveRequest) {
            [$ocrStatus, $ocrNote] = $this->resolveLeaveOcrState($approvable);
            $start = $approvable->start_date->format('d/m/Y');
            $end = $approvable->end_date->format('d/m/Y');
            $period = $start === $end
                ? "{$start} ({$approvable->total_days} hari)"
                : "{$start} s.d. {$end} ({$approvable->total_days} hari)";

            return [
                'approval_id' => $approval->id,
                'approvable_id' => $approvable->id,
                'category' => 'leave',
                'category_label' => 'Izin & Cuti',
                'sub_type_label' => self::LEAVE_TYPE_LABELS[$approvable->request_type] ?? ucfirst($approvable->request_type),
                'requester_name' => $approvable->member->name,
                'requester_nip' => $approvable->member->nip,
                'unit_name' => $approvable->unit?->name,
                'step_name' => $approval->step_name,
                'step_order' => $approval->step_order,
                'submitted_at' => $createdAt->toIso8601String(),
                'waiting_hours' => $waitingHours,
                'is_overdue' => $waitingHours >= 24.0,
                'ocr_status' => $ocrStatus,
                'ocr_note' => $ocrNote,
                'summary_period' => $period,
                'reason' => $approvable->reason,
                'can_act' => $canAct,
                'via_delegation' => $viaDelegation,
            ];
        }

        if ($approvable instanceof OvertimeRequest) {
            $dateStr = $approvable->overtime_date->format('d/m/Y');
            $period = sprintf(
                '%s (%s-%s, %d mnt)',
                $dateStr,
                substr($approvable->start_time, 0, 5),
                substr($approvable->end_time, 0, 5),
                $approvable->duration_minutes,
            );

            return [
                'approval_id' => $approval->id,
                'approvable_id' => $approvable->id,
                'category' => 'overtime',
                'category_label' => 'Lembur',
                'sub_type_label' => self::OVERTIME_TYPE_LABELS[$approvable->overtime_type] ?? ucfirst($approvable->overtime_type),
                'requester_name' => $approvable->member->name,
                'requester_nip' => $approvable->member->nip,
                'unit_name' => $approvable->unit?->name,
                'step_name' => $approval->step_name,
                'step_order' => $approval->step_order,
                'submitted_at' => $createdAt->toIso8601String(),
                'waiting_hours' => $waitingHours,
                'is_overdue' => $waitingHours >= 24.0,
                'ocr_status' => 'none',
                'ocr_note' => null,
                'summary_period' => $period,
                'reason' => $approvable->reason,
                'can_act' => $canAct,
                'via_delegation' => $viaDelegation,
            ];
        }

        if ($approvable instanceof AttendanceCorrectionRequest) {
            $dateStr = $approvable->attendance_date->format('d/m/Y');

            return [
                'approval_id' => $approval->id,
                'approvable_id' => $approvable->id,
                'category' => 'correction',
                'category_label' => 'Koreksi Presensi',
                'sub_type_label' => self::CORRECTION_TYPE_LABELS[$approvable->correction_type] ?? ucfirst($approvable->correction_type),
                'requester_name' => $approvable->member->name,
                'requester_nip' => $approvable->member->nip,
                'unit_name' => $approvable->unit?->name,
                'step_name' => $approval->step_name,
                'step_order' => $approval->step_order,
                'submitted_at' => $createdAt->toIso8601String(),
                'waiting_hours' => $waitingHours,
                'is_overdue' => $waitingHours >= 24.0,
                'ocr_status' => 'none',
                'ocr_note' => null,
                'summary_period' => $dateStr,
                'reason' => $approvable->reason,
                'can_act' => $canAct,
                'via_delegation' => $viaDelegation,
            ];
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function resolveLeaveOcrState(LeaveRequest $leave): array
    {
        $payload = $leave->ocr_payload;

        if (! is_array($payload)) {
            if (is_string($leave->attachment_path) && trim($leave->attachment_path) !== '') {
                return ['pending', 'Lampiran menunggu ekstraksi OCR'];
            }

            return ['none', null];
        }

        $status = is_string($payload['status'] ?? null) ? $payload['status'] : '';

        if ($status === 'failed') {
            $error = is_string($payload['error'] ?? null) ? $payload['error'] : 'Ekstraksi OCR gagal';

            return ['failed', $error];
        }

        if ((bool) ($payload['date_mismatch'] ?? false)) {
            $reason = is_string($payload['date_mismatch_reason'] ?? null)
                ? $payload['date_mismatch_reason']
                : 'Tanggal surat tidak cocok dengan rentang pengajuan';

            return ['mismatch', $reason];
        }

        if ($status === 'completed') {
            return ['completed', 'Dokumen terverifikasi OCR'];
        }

        return ['pending', 'OCR sedang diproses'];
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

    private function normalizeRange(?string $rawRange): string
    {
        return is_string($rawRange) && array_key_exists($rawRange, self::RANGE_DAYS)
            ? $rawRange
            : '14d';
    }

    private function normalizeRequestType(?string $rawRequestType): string
    {
        return in_array($rawRequestType, ['leave', 'overtime', 'correction'], true)
            ? $rawRequestType
            : 'all';
    }
}
