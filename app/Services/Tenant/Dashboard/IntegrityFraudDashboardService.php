<?php

declare(strict_types=1);

namespace App\Services\Tenant\Dashboard;

use App\Models\Attendance;
use App\Models\AttendanceFraudAssessment;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\LocationAnomaly;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\Unit;
use App\Services\Dashboard\DashboardCacheService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

class IntegrityFraudDashboardService
{
    public const CACHE_SECTION = 'tenant.integrity_fraud';

    /** @var array<string, int> */
    private const RANGE_DAYS = [
        '7d' => 7,
        '14d' => 14,
        '30d' => 30,
    ];

    /** @var array<string, string> */
    private const RISK_LABELS = [
        AttendanceFraudAssessment::RISK_LOW => 'Rendah',
        AttendanceFraudAssessment::RISK_MEDIUM => 'Sedang',
        AttendanceFraudAssessment::RISK_HIGH => 'Tinggi',
        AttendanceFraudAssessment::RISK_CRITICAL => 'Kritis',
    ];

    /** @var array<string, string> */
    private const ATTENDANCE_STATUS_LABELS = [
        Attendance::STATUS_PRESENT => 'Hadir',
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
    private const SIGNAL_LABELS = [
        'mechanical_timing' => 'Jam Mekanis',
        'location_anomalies' => 'Anomali Lokasi',
        'uniform_liveness' => 'Liveness Seragam',
        'vision' => 'Visual Swafoto',
    ];

    public function __construct(
        private readonly DashboardCacheService $dashboardCacheService,
    ) {}

    /**
     * Build integrity, fraud risk, location anomaly, device reset, and manual override metrics.
     *
     * @return array{
     *     range: string,
     *     risk_level: string,
     *     review_status: string,
     *     timezone: string,
     *     metrics: array{
     *         pending_review_count: int,
     *         high_critical_pending_count: int,
     *         total_assessed_in_range: int,
     *         high_critical_in_range_count: int,
     *         confirmed_fraud_in_range_count: int,
     *         location_anomalies_in_range_count: int,
     *         unresolved_anomalies_count: int,
     *         device_resets_in_range_count: int,
     *         manual_overrides_in_range_count: int,
     *     },
     *     risk_distribution: array<int, array{
     *         risk_level: string,
     *         label: string,
     *         count: int,
     *         percentage: float,
     *     }>,
     *     anomaly_trend_series: array<int, array{
     *         date: string,
     *         label: string,
     *         outside_geofence: int,
     *         invalid_ip: int,
     *         impossible_travel: int,
     *         mock_location: int,
     *         total: int,
     *     }>,
     *     review_queue: array<int, array<string, mixed>>,
     *     review_queue_total: int,
     *     top_repeat_offenders: array<int, array{
     *         member_id: int,
     *         member_name: string,
     *         member_nip: string|null,
     *         unit_name: string,
     *         max_risk_score: float,
     *         high_critical_count: int,
     *         confirmed_fraud_count: int,
     *         anomaly_count: int,
     *         device_reset_count: int,
     *         total_incidents: int,
     *         last_incident_at: string|null,
     *     }>,
     *     generated_at: string,
     * }
     */
    public function getDashboardData(
        ?string $rawRange = null,
        ?string $rawRiskLevel = null,
        ?string $rawReviewStatus = null,
        bool $forceRefresh = false,
    ): array {
        $range = $this->normalizeRange($rawRange);
        $riskLevel = $this->normalizeRiskLevel($rawRiskLevel);
        $reviewStatus = $this->normalizeReviewStatus($rawReviewStatus);

        return $this->dashboardCacheService->remember(
            section: self::CACHE_SECTION,
            params: [
                'range' => $range,
                'risk_level' => $riskLevel,
                'review_status' => $reviewStatus,
            ],
            ttlSeconds: DashboardCacheService::TTL_MEDIUM,
            resolver: fn (): array => $this->computeDashboardData($range, $riskLevel, $reviewStatus),
            forceRefresh: $forceRefresh,
        );
    }

    /**
     * @return array{
     *     range: string,
     *     risk_level: string,
     *     review_status: string,
     *     timezone: string,
     *     metrics: array{
     *         pending_review_count: int,
     *         high_critical_pending_count: int,
     *         total_assessed_in_range: int,
     *         high_critical_in_range_count: int,
     *         confirmed_fraud_in_range_count: int,
     *         location_anomalies_in_range_count: int,
     *         unresolved_anomalies_count: int,
     *         device_resets_in_range_count: int,
     *         manual_overrides_in_range_count: int,
     *     },
     *     risk_distribution: array<int, array{
     *         risk_level: string,
     *         label: string,
     *         count: int,
     *         percentage: float,
     *     }>,
     *     anomaly_trend_series: array<int, array{
     *         date: string,
     *         label: string,
     *         outside_geofence: int,
     *         invalid_ip: int,
     *         impossible_travel: int,
     *         mock_location: int,
     *         total: int,
     *     }>,
     *     review_queue: array<int, array<string, mixed>>,
     *     review_queue_total: int,
     *     top_repeat_offenders: array<int, array{
     *         member_id: int,
     *         member_name: string,
     *         member_nip: string|null,
     *         unit_name: string,
     *         max_risk_score: float,
     *         high_critical_count: int,
     *         confirmed_fraud_count: int,
     *         anomaly_count: int,
     *         device_reset_count: int,
     *         total_incidents: int,
     *         last_incident_at: string|null,
     *     }>,
     *     generated_at: string,
     * }
     */
    private function computeDashboardData(
        string $range,
        string $riskLevel,
        string $reviewStatus,
    ): array {
        $timezone = $this->resolveTenantTimezone();
        $now = CarbonImmutable::now($timezone);
        $days = self::RANGE_DAYS[$range];

        $appTimezone = is_string(config('app.timezone')) && config('app.timezone') !== ''
            ? config('app.timezone')
            : 'UTC';
        $windowStart = $now->subDays($days - 1)->startOfDay();
        $windowStartDb = $windowStart->setTimezone($appTimezone);
        $windowEndDb = $now->endOfDay()->setTimezone($appTimezone);

        $pendingReviewCount = AttendanceFraudAssessment::query()
            ->where('review_status', AttendanceFraudAssessment::REVIEW_PENDING)
            ->count();

        $highCriticalPendingCount = AttendanceFraudAssessment::query()
            ->where('review_status', AttendanceFraudAssessment::REVIEW_PENDING)
            ->whereIn('risk_level', [
                AttendanceFraudAssessment::RISK_HIGH,
                AttendanceFraudAssessment::RISK_CRITICAL,
            ])
            ->count();

        $assessmentsInRange = AttendanceFraudAssessment::query()
            ->where(static function ($query) use ($windowStartDb, $windowEndDb): void {
                $query->whereBetween('analyzed_at', [$windowStartDb, $windowEndDb])
                    ->orWhere(static function ($fallback) use ($windowStartDb, $windowEndDb): void {
                        $fallback->whereNull('analyzed_at')
                            ->whereBetween('created_at', [$windowStartDb, $windowEndDb]);
                    });
            })
            ->with(['member:id,name,nip,unit_id', 'member.unit:id,name'])
            ->get();

        $riskCounts = [
            AttendanceFraudAssessment::RISK_LOW => 0,
            AttendanceFraudAssessment::RISK_MEDIUM => 0,
            AttendanceFraudAssessment::RISK_HIGH => 0,
            AttendanceFraudAssessment::RISK_CRITICAL => 0,
        ];
        $confirmedFraudInRange = 0;

        foreach ($assessmentsInRange as $assessment) {
            if (array_key_exists($assessment->risk_level, $riskCounts)) {
                $riskCounts[$assessment->risk_level]++;
            }

            if ($assessment->review_status === AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD) {
                $confirmedFraudInRange++;
            }
        }

        $totalAssessedInRange = $assessmentsInRange->count();
        $riskDistribution = $this->buildRiskDistribution($riskCounts, $totalAssessedInRange);

        $anomaliesInRange = LocationAnomaly::query()
            ->whereBetween('created_at', [$windowStartDb, $windowEndDb])
            ->with(['member:id,name,nip,unit_id', 'member.unit:id,name'])
            ->get();

        $unresolvedAnomaliesCount = LocationAnomaly::query()
            ->whereNull('resolved_at')
            ->count();

        $anomalyTrendSeries = $this->buildAnomalyTrendSeries(
            windowStart: $windowStart,
            days: $days,
            timezone: $timezone,
            anomalies: $anomaliesInRange,
        );

        $revokedDevicesInRange = MemberDevice::query()
            ->whereNotNull('revoked_at')
            ->whereBetween('revoked_at', [$windowStartDb, $windowEndDb])
            ->with(['member:id,name,nip,unit_id', 'member.unit:id,name'])
            ->get();

        $manualOverridesInRangeCount = AuditTrail::query()
            ->where('auditable_type', Attendance::class)
            ->whereBetween('created_at', [$windowStartDb, $windowEndDb])
            ->get(['id', 'metadata_json'])
            ->filter(static function (AuditTrail $trail): bool {
                $meta = $trail->metadata_json;

                return is_array($meta) && ($meta['event'] ?? null) === 'attendance_override';
            })
            ->count();

        $queueQuery = AttendanceFraudAssessment::query()
            ->with([
                'attendance:id,attendance_date,member_id,unit_id,policy_id,work_pattern,status,check_in_at,check_out_at,check_in_method,late_minutes,early_leave_minutes,worked_minutes,fraud_score,is_offline_sync,notes',
                'attendance.unit:id,name',
                'attendance.policy:id,name',
                'member:id,name,nip,unit_id',
                'member.unit:id,name',
                'reviewedByMember:id,name',
            ]);

        if ($reviewStatus !== 'all') {
            $queueQuery->where('review_status', $reviewStatus);
        }

        if ($riskLevel !== 'all') {
            $queueQuery->where('risk_level', $riskLevel);
        }

        $reviewQueueTotal = (clone $queueQuery)->count();
        $reviewQueueRows = $queueQuery
            ->orderByDesc('risk_score')
            ->orderByDesc('analyzed_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (AttendanceFraudAssessment $assessment): array => $this->formatReviewQueueRecord($assessment))
            ->values()
            ->all();

        $topRepeatOffenders = $this->buildTopRepeatOffenders(
            assessments: $assessmentsInRange,
            anomalies: $anomaliesInRange,
            revokedDevices: $revokedDevicesInRange,
        );

        return [
            'range' => $range,
            'risk_level' => $riskLevel,
            'review_status' => $reviewStatus,
            'timezone' => $timezone,
            'metrics' => [
                'pending_review_count' => $pendingReviewCount,
                'high_critical_pending_count' => $highCriticalPendingCount,
                'total_assessed_in_range' => $totalAssessedInRange,
                'high_critical_in_range_count' => $riskCounts[AttendanceFraudAssessment::RISK_HIGH] + $riskCounts[AttendanceFraudAssessment::RISK_CRITICAL],
                'confirmed_fraud_in_range_count' => $confirmedFraudInRange,
                'location_anomalies_in_range_count' => $anomaliesInRange->count(),
                'unresolved_anomalies_count' => $unresolvedAnomaliesCount,
                'device_resets_in_range_count' => $revokedDevicesInRange->count(),
                'manual_overrides_in_range_count' => $manualOverridesInRangeCount,
            ],
            'risk_distribution' => $riskDistribution,
            'anomaly_trend_series' => $anomalyTrendSeries,
            'review_queue' => $reviewQueueRows,
            'review_queue_total' => $reviewQueueTotal,
            'top_repeat_offenders' => $topRepeatOffenders,
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, int>  $riskCounts
     * @return array<int, array{risk_level: string, label: string, count: int, percentage: float}>
     */
    private function buildRiskDistribution(array $riskCounts, int $total): array
    {
        $denominator = max(1, $total);
        $distribution = [];

        foreach (AttendanceFraudAssessment::RISK_LEVELS as $level) {
            $count = $riskCounts[$level] ?? 0;
            $distribution[] = [
                'risk_level' => $level,
                'label' => self::RISK_LABELS[$level],
                'count' => $count,
                'percentage' => $total > 0 ? round(($count / $denominator) * 100, 1) : 0.0,
            ];
        }

        return $distribution;
    }

    /**
     * @param  Collection<int, LocationAnomaly>  $anomalies
     * @return array<int, array{
     *     date: string,
     *     label: string,
     *     outside_geofence: int,
     *     invalid_ip: int,
     *     impossible_travel: int,
     *     mock_location: int,
     *     total: int,
     * }>
     */
    private function buildAnomalyTrendSeries(
        CarbonImmutable $windowStart,
        int $days,
        string $timezone,
        Collection $anomalies,
    ): array {
        /** @var array<string, array{outside_geofence: int, invalid_ip: int, impossible_travel: int, mock_location: int}> $buckets */
        $buckets = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $windowStart->addDays($i);
            $buckets[$day->toDateString()] = [
                'outside_geofence' => 0,
                'invalid_ip' => 0,
                'impossible_travel' => 0,
                'mock_location' => 0,
            ];
        }

        foreach ($anomalies as $anomaly) {
            if ($anomaly->created_at === null) {
                continue;
            }

            $key = CarbonImmutable::instance($anomaly->created_at)->setTimezone($timezone)->toDateString();
            if (! isset($buckets[$key])) {
                continue;
            }

            if ($anomaly->anomaly_type === LocationAnomaly::TYPE_OUTSIDE_GEOFENCE) {
                $buckets[$key]['outside_geofence']++;
            } elseif ($anomaly->anomaly_type === LocationAnomaly::TYPE_INVALID_IP) {
                $buckets[$key]['invalid_ip']++;
            } elseif ($anomaly->anomaly_type === LocationAnomaly::TYPE_IMPOSSIBLE_TRAVEL) {
                $buckets[$key]['impossible_travel']++;
            } elseif ($anomaly->anomaly_type === LocationAnomaly::TYPE_MOCK_LOCATION) {
                $buckets[$key]['mock_location']++;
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
                'outside_geofence' => $counts['outside_geofence'],
                'invalid_ip' => $counts['invalid_ip'],
                'impossible_travel' => $counts['impossible_travel'],
                'mock_location' => $counts['mock_location'],
                'total' => $counts['outside_geofence']
                    + $counts['invalid_ip']
                    + $counts['impossible_travel']
                    + $counts['mock_location'],
            ];
        }

        return $series;
    }

    /**
     * Format an assessment as an AttendanceReportRecord-compatible payload for FraudAssessmentDialog.
     *
     * @return array<string, mixed>
     */
    private function formatReviewQueueRecord(AttendanceFraudAssessment $assessment): array
    {
        $attendance = $assessment->attendance;
        $signals = is_array($assessment->signals_json) ? $assessment->signals_json : [];

        $triggeredSignals = [];
        foreach (self::SIGNAL_LABELS as $signalKey => $signalLabel) {
            $entry = $signals[$signalKey] ?? null;
            if (is_array($entry) && (bool) ($entry['triggered'] ?? false)) {
                $triggeredSignals[] = $signalLabel;
            }
        }

        $unitName = $attendance->unit instanceof Unit
            ? $attendance->unit->name
            : ($assessment->member->unit instanceof Unit ? $assessment->member->unit->name : 'Tanpa Unit');
        $policyName = $attendance->policy instanceof AttendancePolicy
            ? $attendance->policy->name
            : 'Default';

        return [
            'id' => $attendance->id,
            'attendance_date' => $attendance->attendance_date->toDateString(),
            'member_id' => $assessment->member_id,
            'member_name' => $assessment->member->name,
            'member_nip' => $assessment->member->nip,
            'unit_name' => $unitName,
            'policy_name' => $policyName,
            'work_pattern' => $attendance->work_pattern,
            'status' => $attendance->status,
            'status_label' => self::ATTENDANCE_STATUS_LABELS[$attendance->status] ?? $attendance->status,
            'check_in_at' => $attendance->check_in_at?->toIso8601String(),
            'check_out_at' => $attendance->check_out_at?->toIso8601String(),
            'check_in_method' => $attendance->check_in_method,
            'check_in_method_label' => $attendance->check_in_method !== null
                ? (self::METHOD_LABELS[$attendance->check_in_method] ?? $attendance->check_in_method)
                : '-',
            'late_minutes' => $attendance->late_minutes,
            'early_leave_minutes' => $attendance->early_leave_minutes,
            'worked_minutes' => $attendance->worked_minutes,
            'fraud_score' => $assessment->risk_score,
            'is_offline_sync' => $attendance->is_offline_sync,
            'notes' => $attendance->notes,
            'triggered_signals' => $triggeredSignals,
            'fraud_assessment' => [
                'id' => $assessment->id,
                'risk_score' => $assessment->risk_score,
                'risk_level' => $assessment->risk_level,
                'signals' => $signals,
                'model_name' => $assessment->model_name,
                'analyzed_at' => $assessment->analyzed_at?->toIso8601String(),
                'review_status' => $assessment->review_status,
                'reviewed_by_name' => $assessment->reviewedByMember?->name,
                'reviewed_at' => $assessment->reviewed_at?->toIso8601String(),
                'review_notes' => $assessment->review_notes,
            ],
        ];
    }

    /**
     * @param  Collection<int, AttendanceFraudAssessment>  $assessments
     * @param  Collection<int, LocationAnomaly>  $anomalies
     * @param  Collection<int, MemberDevice>  $revokedDevices
     * @return array<int, array{
     *     member_id: int,
     *     member_name: string,
     *     member_nip: string|null,
     *     unit_name: string,
     *     max_risk_score: float,
     *     high_critical_count: int,
     *     confirmed_fraud_count: int,
     *     anomaly_count: int,
     *     device_reset_count: int,
     *     total_incidents: int,
     *     last_incident_at: string|null,
     * }>
     */
    private function buildTopRepeatOffenders(
        Collection $assessments,
        Collection $anomalies,
        Collection $revokedDevices,
    ): array {
        /**
         * @var array<int, array{
         *     member_id: int,
         *     member_name: string,
         *     member_nip: string|null,
         *     unit_name: string,
         *     max_risk_score: float,
         *     high_critical_count: int,
         *     confirmed_fraud_count: int,
         *     anomaly_count: int,
         *     device_reset_count: int,
         *     total_incidents: int,
         *     last_incident_at: CarbonImmutable|null,
         * }> $byMember
         */
        $byMember = [];

        foreach ($assessments as $assessment) {
            $isFlagged = in_array($assessment->risk_level, [
                AttendanceFraudAssessment::RISK_HIGH,
                AttendanceFraudAssessment::RISK_CRITICAL,
            ], true) || $assessment->review_status === AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD;

            if (! $isFlagged) {
                continue;
            }

            if (! isset($byMember[$assessment->member_id])) {
                $byMember[$assessment->member_id] = $this->initOffenderEntry($assessment->member);
            }

            $byMember[$assessment->member_id]['max_risk_score'] = max(
                $byMember[$assessment->member_id]['max_risk_score'],
                $assessment->risk_score,
            );

            if (in_array($assessment->risk_level, [
                AttendanceFraudAssessment::RISK_HIGH,
                AttendanceFraudAssessment::RISK_CRITICAL,
            ], true)) {
                $byMember[$assessment->member_id]['high_critical_count']++;
            }

            if ($assessment->review_status === AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD) {
                $byMember[$assessment->member_id]['confirmed_fraud_count']++;
            }

            $byMember[$assessment->member_id]['total_incidents']++;

            $ts = $assessment->analyzed_at ?? $assessment->created_at;
            if ($ts !== null) {
                $candidate = CarbonImmutable::instance($ts);
                $existing = $byMember[$assessment->member_id]['last_incident_at'];
                if (! $existing instanceof CarbonImmutable || $candidate->greaterThan($existing)) {
                    $byMember[$assessment->member_id]['last_incident_at'] = $candidate;
                }
            }
        }

        foreach ($anomalies as $anomaly) {
            if (! isset($byMember[$anomaly->member_id])) {
                $byMember[$anomaly->member_id] = $this->initOffenderEntry($anomaly->member);
            }

            $byMember[$anomaly->member_id]['anomaly_count']++;
            $byMember[$anomaly->member_id]['total_incidents']++;

            if ($anomaly->created_at !== null) {
                $candidate = CarbonImmutable::instance($anomaly->created_at);
                $existing = $byMember[$anomaly->member_id]['last_incident_at'];
                if (! $existing instanceof CarbonImmutable || $candidate->greaterThan($existing)) {
                    $byMember[$anomaly->member_id]['last_incident_at'] = $candidate;
                }
            }
        }

        foreach ($revokedDevices as $device) {
            if (! isset($byMember[$device->member_id])) {
                $byMember[$device->member_id] = $this->initOffenderEntry($device->member);
            }

            $byMember[$device->member_id]['device_reset_count']++;
            $byMember[$device->member_id]['total_incidents']++;

            if ($device->revoked_at !== null) {
                $candidate = CarbonImmutable::instance($device->revoked_at);
                $existing = $byMember[$device->member_id]['last_incident_at'];
                if (! $existing instanceof CarbonImmutable || $candidate->greaterThan($existing)) {
                    $byMember[$device->member_id]['last_incident_at'] = $candidate;
                }
            }
        }

        $entries = array_values($byMember);

        usort($entries, static function (array $a, array $b): int {
            $weightA = ($a['confirmed_fraud_count'] * 3) + ($a['high_critical_count'] * 2) + $a['anomaly_count'] + $a['device_reset_count'];
            $weightB = ($b['confirmed_fraud_count'] * 3) + ($b['high_critical_count'] * 2) + $b['anomaly_count'] + $b['device_reset_count'];

            if ($weightA !== $weightB) {
                return $weightB <=> $weightA;
            }

            if ($a['max_risk_score'] !== $b['max_risk_score']) {
                return $b['max_risk_score'] <=> $a['max_risk_score'];
            }

            return strcmp($a['member_name'], $b['member_name']);
        });

        return array_map(
            static fn (array $item): array => [
                'member_id' => $item['member_id'],
                'member_name' => $item['member_name'],
                'member_nip' => $item['member_nip'],
                'unit_name' => $item['unit_name'],
                'max_risk_score' => round($item['max_risk_score'], 1),
                'high_critical_count' => $item['high_critical_count'],
                'confirmed_fraud_count' => $item['confirmed_fraud_count'],
                'anomaly_count' => $item['anomaly_count'],
                'device_reset_count' => $item['device_reset_count'],
                'total_incidents' => $item['total_incidents'],
                'last_incident_at' => $item['last_incident_at']?->toIso8601String(),
            ],
            array_slice($entries, 0, 10),
        );
    }

    /**
     * @return array{
     *     member_id: int,
     *     member_name: string,
     *     member_nip: string|null,
     *     unit_name: string,
     *     max_risk_score: float,
     *     high_critical_count: int,
     *     confirmed_fraud_count: int,
     *     anomaly_count: int,
     *     device_reset_count: int,
     *     total_incidents: int,
     *     last_incident_at: CarbonImmutable|null,
     * }
     */
    private function initOffenderEntry(Member $member): array
    {
        return [
            'member_id' => $member->id,
            'member_name' => $member->name,
            'member_nip' => $member->nip,
            'unit_name' => $member->unit instanceof Unit ? $member->unit->name : 'Tanpa Unit',
            'max_risk_score' => 0.0,
            'high_critical_count' => 0,
            'confirmed_fraud_count' => 0,
            'anomaly_count' => 0,
            'device_reset_count' => 0,
            'total_incidents' => 0,
            'last_incident_at' => null,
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

    private function normalizeRange(?string $rawRange): string
    {
        return is_string($rawRange) && array_key_exists($rawRange, self::RANGE_DAYS)
            ? $rawRange
            : '30d';
    }

    private function normalizeRiskLevel(?string $rawRiskLevel): string
    {
        return is_string($rawRiskLevel) && in_array($rawRiskLevel, AttendanceFraudAssessment::RISK_LEVELS, true)
            ? $rawRiskLevel
            : 'all';
    }

    private function normalizeReviewStatus(?string $rawReviewStatus): string
    {
        if ($rawReviewStatus === 'all') {
            return 'all';
        }

        return is_string($rawReviewStatus) && in_array($rawReviewStatus, AttendanceFraudAssessment::REVIEW_STATUSES, true)
            ? $rawReviewStatus
            : AttendanceFraudAssessment::REVIEW_PENDING;
    }
}
