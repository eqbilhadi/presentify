<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

class PolicyEvaluatorService
{
    public function __construct(
        private readonly PolicyManagementService $policyManagementService,
    ) {}

    public function resolveForMember(Member $member): ?AttendancePolicy
    {
        return $this->policyManagementService->resolvePolicyForMember($member);
    }

    public function isWorkingDay(
        AttendancePolicy $policy,
        CarbonInterface $date,
        ?ResolvedDaySchedule $resolvedSchedule = null,
    ): bool {
        if ($resolvedSchedule instanceof ResolvedDaySchedule) {
            return $resolvedSchedule->isWorkingDay;
        }

        $workingDays = $policy->rules_json['working_days'] ?? [1, 2, 3, 4, 5];

        if (! is_array($workingDays)) {
            return false;
        }

        $normalized = array_map(static fn (mixed $day): int => (int) $day, $workingDays);
        $localizedDate = CarbonImmutable::instance($date)->setTimezone($policy->timezone());

        return in_array($localizedDate->dayOfWeekIso, $normalized, true);
    }

    public function isMethodAllowed(AttendancePolicy $policy, string $method): bool
    {
        return in_array($method, $policy->allowedMethods(), true);
    }

    public function isIpAllowed(AttendancePolicy $policy, string $ip): bool
    {
        $allowedIps = $policy->rules_json['allowed_ips'] ?? [];

        if (! is_array($allowedIps) || $allowedIps === []) {
            return false;
        }

        $candidates = array_values(array_filter(
            array_map(static fn (mixed $item): string => trim((string) $item), $allowedIps),
            static fn (string $item): bool => $item !== '',
        ));

        if ($candidates === []) {
            return false;
        }

        return IpUtils::checkIp($ip, $candidates);
    }

    /**
     * @return array{within: bool, distance_meters: float|null, radius_meters: int|null}
     */
    public function evaluateGeofence(AttendancePolicy $policy, ?float $latitude, ?float $longitude): array
    {
        /** @var array<string, mixed> $geofence */
        $geofence = is_array($policy->rules_json['geofence'] ?? null)
            ? $policy->rules_json['geofence']
            : [];

        $enabled = (bool) ($geofence['enabled'] ?? false);
        /** @var array<int, array{latitude: float, longitude: float, radius_meters: int}> $zones */
        $zones = [];

        $primaryLat = is_numeric($geofence['latitude'] ?? null) ? (float) $geofence['latitude'] : null;
        $primaryLng = is_numeric($geofence['longitude'] ?? null) ? (float) $geofence['longitude'] : null;
        $primaryRadius = is_numeric($geofence['radius_meters'] ?? null) ? (int) $geofence['radius_meters'] : null;

        if ($primaryLat !== null && $primaryLng !== null && $primaryRadius !== null) {
            $zones[] = [
                'latitude' => $primaryLat,
                'longitude' => $primaryLng,
                'radius_meters' => $primaryRadius,
            ];
        }

        if (is_array($policy->rules_json['geofences'] ?? null)) {
            foreach ($policy->rules_json['geofences'] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $lat = is_numeric($entry['latitude'] ?? null) ? (float) $entry['latitude'] : null;
                $lng = is_numeric($entry['longitude'] ?? null) ? (float) $entry['longitude'] : null;
                $rad = is_numeric($entry['radius_meters'] ?? null) ? (int) $entry['radius_meters'] : ($primaryRadius ?? 150);

                if ($lat !== null && $lng !== null && $rad > 0) {
                    $zones[] = [
                        'latitude' => $lat,
                        'longitude' => $lng,
                        'radius_meters' => $rad,
                    ];
                }
            }
        }

        if (! $enabled) {
            return [
                'within' => true,
                'distance_meters' => null,
                'radius_meters' => $zones[0]['radius_meters'] ?? $primaryRadius,
            ];
        }

        if ($zones === []) {
            return [
                'within' => false,
                'distance_meters' => null,
                'radius_meters' => $primaryRadius,
            ];
        }

        if ($latitude === null || $longitude === null) {
            return [
                'within' => false,
                'distance_meters' => null,
                'radius_meters' => $zones[0]['radius_meters'],
            ];
        }

        $bestMatch = null;
        $nearestZone = null;

        foreach ($zones as $zone) {
            $distance = $this->haversineDistanceMeters(
                $zone['latitude'],
                $zone['longitude'],
                $latitude,
                $longitude,
            );
            $withinZone = $distance <= $zone['radius_meters'];

            if ($withinZone && ($bestMatch === null || $distance < $bestMatch['distance'])) {
                $bestMatch = [
                    'distance' => $distance,
                    'radius' => $zone['radius_meters'],
                ];
            }

            if ($nearestZone === null || $distance < $nearestZone['distance']) {
                $nearestZone = [
                    'distance' => $distance,
                    'radius' => $zone['radius_meters'],
                ];
            }
        }

        if ($bestMatch !== null) {
            return [
                'within' => true,
                'distance_meters' => round($bestMatch['distance'], 2),
                'radius_meters' => $bestMatch['radius'],
            ];
        }

        return [
            'within' => false,
            'distance_meters' => round((float) $nearestZone['distance'], 2),
            'radius_meters' => (int) $nearestZone['radius'],
        ];
    }

    /**
     * @return array{valid: bool, reasons: array<int, string>, distance_meters: float|null}
     */
    public function validateMethodAndLocation(
        AttendancePolicy $policy,
        string $method,
        ?string $ip = null,
        ?float $latitude = null,
        ?float $longitude = null,
    ): array {
        $reasons = [];
        $distanceMeters = null;

        if (! $this->isMethodAllowed($policy, $method)) {
            $reasons[] = "Metode presensi \"{$method}\" tidak diizinkan pada kebijakan \"{$policy->name}\".";
        }

        if ($method === AttendancePolicy::METHOD_WIFI_IP) {
            if ($ip === null || trim($ip) === '') {
                $reasons[] = 'Alamat IP perangkat tidak terdeteksi untuk presensi WiFi/IP kantor.';
            } elseif (! $this->isIpAllowed($policy, $ip)) {
                $reasons[] = "Alamat IP {$ip} berada di luar daftar jaringan kantor yang diizinkan.";
            }
        }

        /** @var array<string, mixed> $geofence */
        $geofence = is_array($policy->rules_json['geofence'] ?? null)
            ? $policy->rules_json['geofence']
            : [];
        $geofenceEnabled = (bool) ($geofence['enabled'] ?? false);

        if ($method === AttendancePolicy::METHOD_GPS_SELFIE && $geofenceEnabled) {
            $geoResult = $this->evaluateGeofence($policy, $latitude, $longitude);
            $distanceMeters = $geoResult['distance_meters'];

            if (! $geoResult['within']) {
                if ($geoResult['distance_meters'] === null) {
                    $reasons[] = 'Koordinat lokasi GPS wajib tersedia saat geofence aktif.';
                } else {
                    $reasons[] = sprintf(
                        'Lokasi berada di luar radius geofence (jarak %.0f m, batas %d m).',
                        $geoResult['distance_meters'],
                        (int) $geoResult['radius_meters'],
                    );
                }
            }
        }

        return [
            'valid' => $reasons === [],
            'reasons' => $reasons,
            'distance_meters' => $distanceMeters,
        ];
    }

    /**
     * Evaluates a check-in (and optional check-out) against fixed, shift, or flexi rules
     * along with daily & monthly cumulative late tolerance tracking.
     *
     * @return array{
     *     work_pattern: string,
     *     is_working_day: bool,
     *     status: string,
     *     matched_shift_code: string|null,
     *     matched_shift_name: string|null,
     *     scheduled_start_at: string|null,
     *     scheduled_end_at: string|null,
     *     raw_late_minutes: int,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     *     gross_worked_minutes: int|null,
     *     net_worked_minutes: int|null,
     *     required_daily_minutes: int|null,
     *     target_duration_met: bool|null,
     *     early_leave_minutes: int|null,
     *     overtime_minutes: int|null,
     * }
     */
    public function evaluate(
        AttendancePolicy $policy,
        CarbonInterface $checkInAt,
        ?CarbonInterface $checkOutAt = null,
        int $usedMonthlyLateMinutes = 0,
        ?string $shiftCode = null,
        ?ResolvedDaySchedule $resolvedSchedule = null,
    ): array {
        $timezone = $policy->timezone();
        $checkIn = CarbonImmutable::instance($checkInAt)->setTimezone($timezone);
        $checkOut = $checkOutAt instanceof CarbonInterface
            ? CarbonImmutable::instance($checkOutAt)->setTimezone($timezone)
            : null;

        if ($checkOut instanceof CarbonImmutable && $checkOut->lessThan($checkIn)) {
            throw new InvalidArgumentException('Waktu pulang tidak boleh lebih awal daripada waktu masuk.');
        }

        if (
            $resolvedSchedule instanceof ResolvedDaySchedule
            && $resolvedSchedule->source !== ResolvedDaySchedule::SOURCE_POLICY_FALLBACK
        ) {
            return $this->evaluateWithResolvedSchedule(
                policy: $policy,
                resolvedSchedule: $resolvedSchedule,
                checkIn: $checkIn,
                checkOut: $checkOut,
                usedMonthlyLateMinutes: $usedMonthlyLateMinutes,
                explicitShiftCode: $shiftCode,
            );
        }

        $isWorkingDay = $this->isWorkingDay($policy, $checkIn, $resolvedSchedule);

        return match ($policy->work_pattern) {
            AttendancePolicy::PATTERN_SHIFT => $this->evaluateShift(
                $policy,
                $checkIn,
                $checkOut,
                $usedMonthlyLateMinutes,
                $isWorkingDay,
                $shiftCode,
            ),
            AttendancePolicy::PATTERN_FLEXI => $this->evaluateFlexi(
                $policy,
                $checkIn,
                $checkOut,
                $usedMonthlyLateMinutes,
                $isWorkingDay,
            ),
            default => $this->evaluateFixed(
                $policy,
                $checkIn,
                $checkOut,
                $usedMonthlyLateMinutes,
                $isWorkingDay,
            ),
        };
    }

    /**
     * Evaluate attendance against a dynamic ResolvedDaySchedule (override, holiday, member/unit weekly schedule).
     *
     * @return array{
     *     work_pattern: string,
     *     is_working_day: bool,
     *     status: string,
     *     matched_shift_code: string|null,
     *     matched_shift_name: string|null,
     *     scheduled_start_at: string|null,
     *     scheduled_end_at: string|null,
     *     raw_late_minutes: int,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     *     gross_worked_minutes: int|null,
     *     net_worked_minutes: int|null,
     *     required_daily_minutes: int|null,
     *     target_duration_met: bool|null,
     *     early_leave_minutes: int|null,
     *     overtime_minutes: int|null,
     * }
     */
    private function evaluateWithResolvedSchedule(
        AttendancePolicy $policy,
        ResolvedDaySchedule $resolvedSchedule,
        CarbonImmutable $checkIn,
        ?CarbonImmutable $checkOut,
        int $usedMonthlyLateMinutes,
        ?string $explicitShiftCode,
    ): array {
        $toleranceOverride = $resolvedSchedule->lateToleranceMinutes;

        if (! $resolvedSchedule->isWorkingDay || $resolvedSchedule->isHoliday || $resolvedSchedule->workPattern === WorkSchedule::MODE_OFF) {
            $tolerance = $this->applyLateTolerance($policy, 0, $usedMonthlyLateMinutes, $toleranceOverride);
            $grossWorked = $checkOut instanceof CarbonImmutable
                ? max(0, (int) $checkIn->diffInMinutes($checkOut))
                : null;

            return $this->buildEvaluationResult(
                workPattern: $policy->work_pattern,
                isWorkingDay: false,
                tolerance: $tolerance,
                matchedShiftCode: null,
                matchedShiftName: $resolvedSchedule->holidayName,
                scheduledStart: null,
                scheduledEnd: null,
                rawLateMinutes: 0,
                grossWorkedMinutes: $grossWorked,
                netWorkedMinutes: $grossWorked,
                requiredDailyMinutes: 0,
                targetDurationMet: $grossWorked !== null ? true : null,
                earlyLeaveMinutes: $grossWorked !== null ? 0 : null,
                overtimeMinutes: $grossWorked,
            );
        }

        if ($resolvedSchedule->workPattern === WorkSchedule::MODE_FLEXI) {
            $requiredDaily = max(60, (int) ($resolvedSchedule->requiredDailyMinutes ?? 480));
            $earliestTime = $resolvedSchedule->earliestCheckIn ?? '06:30';
            $latestTime = $resolvedSchedule->latestCheckIn ?? '10:30';

            $earliestWindow = $this->combineDateAndTime($checkIn, $earliestTime);
            $latestWindow = $this->combineDateAndTime($checkIn, $latestTime);
            if ($latestWindow->lessThan($earliestWindow)) {
                $latestWindow = $latestWindow->addDay();
            }

            $rawLateMinutes = $checkIn->greaterThan($latestWindow)
                ? (int) $latestWindow->diffInMinutes($checkIn)
                : 0;
            $tolerance = $this->applyLateTolerance($policy, $rawLateMinutes, $usedMonthlyLateMinutes, $toleranceOverride);

            $grossWorked = null;
            $netWorked = null;
            $earlyLeave = null;
            $overtime = null;
            $targetMet = null;

            if ($checkOut instanceof CarbonImmutable) {
                $grossWorked = max(0, (int) $checkIn->diffInMinutes($checkOut));
                $netWorked = $grossWorked;
                $targetMet = $grossWorked >= $requiredDaily;
                $earlyLeave = max(0, $requiredDaily - $grossWorked);
                $overtime = max(0, $grossWorked - $requiredDaily);
            }

            return $this->buildEvaluationResult(
                workPattern: AttendancePolicy::PATTERN_FLEXI,
                isWorkingDay: true,
                tolerance: $tolerance,
                matchedShiftCode: null,
                matchedShiftName: null,
                scheduledStart: $earliestWindow,
                scheduledEnd: $latestWindow,
                rawLateMinutes: $rawLateMinutes,
                grossWorkedMinutes: $grossWorked,
                netWorkedMinutes: $netWorked,
                requiredDailyMinutes: $requiredDaily,
                targetDurationMet: $targetMet,
                earlyLeaveMinutes: $earlyLeave,
                overtimeMinutes: $overtime,
            );
        }

        if ($resolvedSchedule->workPattern === WorkSchedule::MODE_SHIFT) {
            $hasExplicitDifferentShift = $explicitShiftCode !== null
                && trim($explicitShiftCode) !== ''
                && ($resolvedSchedule->shiftCode === null
                    || strtoupper(trim($explicitShiftCode)) !== strtoupper(trim($resolvedSchedule->shiftCode)));

            if ($hasExplicitDifferentShift) {
                return $this->evaluateShift(
                    $policy,
                    $checkIn,
                    $checkOut,
                    $usedMonthlyLateMinutes,
                    true,
                    $explicitShiftCode,
                );
            }

            if ($resolvedSchedule->startTime !== null && $resolvedSchedule->endTime !== null) {
                $shiftWindow = $this->pickBestAnchorForShift([
                    'code' => $resolvedSchedule->shiftCode ?? 'SHIFT',
                    'name' => $resolvedSchedule->shiftName ?? ($resolvedSchedule->shiftCode ?? 'Shift'),
                    'start_time' => $resolvedSchedule->startTime,
                    'end_time' => $resolvedSchedule->endTime,
                    'crosses_midnight' => $resolvedSchedule->crossesMidnight,
                ], $checkIn);

                $scheduledStart = $shiftWindow['start'];
                $scheduledEnd = $shiftWindow['end'];
                $breakMinutes = max(0, $resolvedSchedule->breakMinutes);
                $rawLateMinutes = $checkIn->greaterThan($scheduledStart)
                    ? (int) $scheduledStart->diffInMinutes($checkIn)
                    : 0;
                $tolerance = $this->applyLateTolerance($policy, $rawLateMinutes, $usedMonthlyLateMinutes, $toleranceOverride);

                $requiredDaily = max(0, (int) $scheduledStart->diffInMinutes($scheduledEnd) - $breakMinutes);
                $grossWorked = null;
                $netWorked = null;
                $earlyLeave = null;
                $overtime = null;
                $targetMet = null;

                if ($checkOut instanceof CarbonImmutable) {
                    $grossWorked = max(0, (int) $checkIn->diffInMinutes($checkOut));
                    $netWorked = max(0, $grossWorked - $breakMinutes);
                    $earlyLeave = $checkOut->lessThan($scheduledEnd)
                        ? (int) $checkOut->diffInMinutes($scheduledEnd)
                        : 0;
                    $overtime = $checkOut->greaterThan($scheduledEnd)
                        ? (int) $scheduledEnd->diffInMinutes($checkOut)
                        : 0;
                    $targetMet = $netWorked >= $requiredDaily;
                }

                return $this->buildEvaluationResult(
                    workPattern: AttendancePolicy::PATTERN_SHIFT,
                    isWorkingDay: true,
                    tolerance: $tolerance,
                    matchedShiftCode: $resolvedSchedule->shiftCode,
                    matchedShiftName: $resolvedSchedule->shiftName,
                    scheduledStart: $scheduledStart,
                    scheduledEnd: $scheduledEnd,
                    rawLateMinutes: $rawLateMinutes,
                    grossWorkedMinutes: $grossWorked,
                    netWorkedMinutes: $netWorked,
                    requiredDailyMinutes: $requiredDaily,
                    targetDurationMet: $targetMet,
                    earlyLeaveMinutes: $earlyLeave,
                    overtimeMinutes: $overtime,
                );
            }

            return $this->evaluateShift(
                $policy,
                $checkIn,
                $checkOut,
                $usedMonthlyLateMinutes,
                true,
                $resolvedSchedule->shiftCode,
            );
        }

        // Default resolved daily mode: fixed window using the day's configured start/end/break.
        $startTime = $resolvedSchedule->startTime ?? '08:00';
        $endTime = $resolvedSchedule->endTime ?? '16:30';
        $breakMinutes = max(0, $resolvedSchedule->breakMinutes);

        $scheduledStart = $this->combineDateAndTime($checkIn, $startTime);
        $scheduledEnd = $this->combineDateAndTime($checkIn, $endTime);

        if ($resolvedSchedule->crossesMidnight || $scheduledEnd->lessThanOrEqualTo($scheduledStart)) {
            $scheduledEnd = $scheduledEnd->addDay();
        }

        $rawLateMinutes = $checkIn->greaterThan($scheduledStart)
            ? (int) $scheduledStart->diffInMinutes($checkIn)
            : 0;
        $tolerance = $this->applyLateTolerance($policy, $rawLateMinutes, $usedMonthlyLateMinutes, $toleranceOverride);

        $grossWorked = null;
        $netWorked = null;
        $earlyLeave = null;
        $overtime = null;
        $requiredDaily = max(0, (int) $scheduledStart->diffInMinutes($scheduledEnd) - $breakMinutes);
        $targetMet = null;

        if ($checkOut instanceof CarbonImmutable) {
            $grossWorked = max(0, (int) $checkIn->diffInMinutes($checkOut));
            $netWorked = max(0, $grossWorked - $breakMinutes);
            $earlyLeave = $checkOut->lessThan($scheduledEnd)
                ? (int) $checkOut->diffInMinutes($scheduledEnd)
                : 0;
            $overtime = $checkOut->greaterThan($scheduledEnd)
                ? (int) $scheduledEnd->diffInMinutes($checkOut)
                : 0;
            $targetMet = $netWorked >= $requiredDaily;
        }

        return $this->buildEvaluationResult(
            workPattern: AttendancePolicy::PATTERN_FIXED,
            isWorkingDay: true,
            tolerance: $tolerance,
            matchedShiftCode: null,
            matchedShiftName: null,
            scheduledStart: $scheduledStart,
            scheduledEnd: $scheduledEnd,
            rawLateMinutes: $rawLateMinutes,
            grossWorkedMinutes: $grossWorked,
            netWorkedMinutes: $netWorked,
            requiredDailyMinutes: $requiredDaily,
            targetDurationMet: $targetMet,
            earlyLeaveMinutes: $earlyLeave,
            overtimeMinutes: $overtime,
        );
    }

    /**
     * @param  array<int, array{
     *     consumed_monthly_tolerance_minutes?: int,
     *     unexcused_late_minutes?: int,
     *     status?: string,
     * }>  $evaluations
     * @return array{
     *     quota_minutes: int,
     *     used_tolerance_minutes: int,
     *     remaining_tolerance_minutes: int,
     *     total_unexcused_late_minutes: int,
     *     within_tolerance_days: int,
     *     late_days: int,
     * }
     */
    public function summarizeMonthlyTolerance(AttendancePolicy $policy, array $evaluations): array
    {
        $quota = max(0, (int) ($policy->rules_json['monthly_late_tolerance_minutes'] ?? 0));
        $used = 0;
        $unexcused = 0;
        $withinToleranceDays = 0;
        $lateDays = 0;

        foreach ($evaluations as $entry) {
            $used += max(0, (int) ($entry['consumed_monthly_tolerance_minutes'] ?? 0));
            $unexcused += max(0, (int) ($entry['unexcused_late_minutes'] ?? 0));

            $status = (string) ($entry['status'] ?? '');
            if ($status === 'within_tolerance') {
                $withinToleranceDays++;
            } elseif ($status === 'late') {
                $lateDays++;
            }
        }

        return [
            'quota_minutes' => $quota,
            'used_tolerance_minutes' => $used,
            'remaining_tolerance_minutes' => max(0, $quota - $used),
            'total_unexcused_late_minutes' => $unexcused,
            'within_tolerance_days' => $withinToleranceDays,
            'late_days' => $lateDays,
        ];
    }

    /**
     * @return array{
     *     work_pattern: string,
     *     is_working_day: bool,
     *     status: string,
     *     matched_shift_code: string|null,
     *     matched_shift_name: string|null,
     *     scheduled_start_at: string|null,
     *     scheduled_end_at: string|null,
     *     raw_late_minutes: int,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     *     gross_worked_minutes: int|null,
     *     net_worked_minutes: int|null,
     *     required_daily_minutes: int|null,
     *     target_duration_met: bool|null,
     *     early_leave_minutes: int|null,
     *     overtime_minutes: int|null,
     * }
     */
    private function evaluateFixed(
        AttendancePolicy $policy,
        CarbonImmutable $checkIn,
        ?CarbonImmutable $checkOut,
        int $usedMonthlyLateMinutes,
        bool $isWorkingDay,
    ): array {
        /** @var array<string, mixed> $fixed */
        $fixed = is_array($policy->rules_json['fixed'] ?? null) ? $policy->rules_json['fixed'] : [];
        $startTime = (string) ($fixed['start_time'] ?? '08:00');
        $endTime = (string) ($fixed['end_time'] ?? '16:30');
        $breakMinutes = max(0, (int) ($fixed['break_minutes'] ?? 0));

        $scheduledStart = $this->combineDateAndTime($checkIn, $startTime);
        $scheduledEnd = $this->combineDateAndTime($checkIn, $endTime);

        if ($scheduledEnd->lessThanOrEqualTo($scheduledStart)) {
            $scheduledEnd = $scheduledEnd->addDay();
        }

        $rawLateMinutes = $checkIn->greaterThan($scheduledStart)
            ? (int) $scheduledStart->diffInMinutes($checkIn)
            : 0;

        $tolerance = $this->applyLateTolerance($policy, $rawLateMinutes, $usedMonthlyLateMinutes);

        $grossWorked = null;
        $netWorked = null;
        $earlyLeave = null;
        $overtime = null;
        $requiredDaily = max(0, (int) $scheduledStart->diffInMinutes($scheduledEnd) - $breakMinutes);
        $targetMet = null;

        if ($checkOut instanceof CarbonImmutable) {
            $grossWorked = max(0, (int) $checkIn->diffInMinutes($checkOut));
            $netWorked = max(0, $grossWorked - $breakMinutes);
            $earlyLeave = $checkOut->lessThan($scheduledEnd)
                ? (int) $checkOut->diffInMinutes($scheduledEnd)
                : 0;
            $overtime = $checkOut->greaterThan($scheduledEnd)
                ? (int) $scheduledEnd->diffInMinutes($checkOut)
                : 0;
            $targetMet = $netWorked >= $requiredDaily;
        }

        return $this->buildEvaluationResult(
            workPattern: AttendancePolicy::PATTERN_FIXED,
            isWorkingDay: $isWorkingDay,
            tolerance: $tolerance,
            matchedShiftCode: null,
            matchedShiftName: null,
            scheduledStart: $scheduledStart,
            scheduledEnd: $scheduledEnd,
            rawLateMinutes: $rawLateMinutes,
            grossWorkedMinutes: $grossWorked,
            netWorkedMinutes: $netWorked,
            requiredDailyMinutes: $requiredDaily,
            targetDurationMet: $targetMet,
            earlyLeaveMinutes: $earlyLeave,
            overtimeMinutes: $overtime,
        );
    }

    /**
     * @return array{
     *     work_pattern: string,
     *     is_working_day: bool,
     *     status: string,
     *     matched_shift_code: string|null,
     *     matched_shift_name: string|null,
     *     scheduled_start_at: string|null,
     *     scheduled_end_at: string|null,
     *     raw_late_minutes: int,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     *     gross_worked_minutes: int|null,
     *     net_worked_minutes: int|null,
     *     required_daily_minutes: int|null,
     *     target_duration_met: bool|null,
     *     early_leave_minutes: int|null,
     *     overtime_minutes: int|null,
     * }
     */
    private function evaluateShift(
        AttendancePolicy $policy,
        CarbonImmutable $checkIn,
        ?CarbonImmutable $checkOut,
        int $usedMonthlyLateMinutes,
        bool $isWorkingDay,
        ?string $shiftCode,
    ): array {
        /** @var array<int, array<string, mixed>> $shifts */
        $shifts = is_array($policy->rules_json['shifts'] ?? null) ? $policy->rules_json['shifts'] : [];

        if ($shifts === []) {
            throw new InvalidArgumentException('Kebijakan shift tidak memiliki jadwal shift aktif.');
        }

        $resolved = $this->resolveShiftWindow($shifts, $checkIn, $shiftCode);
        $shift = $resolved['shift'];
        $scheduledStart = $resolved['start'];
        $scheduledEnd = $resolved['end'];

        $rawLateMinutes = $checkIn->greaterThan($scheduledStart)
            ? (int) $scheduledStart->diffInMinutes($checkIn)
            : 0;

        $tolerance = $this->applyLateTolerance($policy, $rawLateMinutes, $usedMonthlyLateMinutes);

        $grossWorked = null;
        $netWorked = null;
        $earlyLeave = null;
        $overtime = null;
        $requiredDaily = (int) $scheduledStart->diffInMinutes($scheduledEnd);
        $targetMet = null;

        if ($checkOut instanceof CarbonImmutable) {
            $grossWorked = max(0, (int) $checkIn->diffInMinutes($checkOut));
            $netWorked = $grossWorked;
            $earlyLeave = $checkOut->lessThan($scheduledEnd)
                ? (int) $checkOut->diffInMinutes($scheduledEnd)
                : 0;
            $overtime = $checkOut->greaterThan($scheduledEnd)
                ? (int) $scheduledEnd->diffInMinutes($checkOut)
                : 0;
            $targetMet = $grossWorked >= $requiredDaily;
        }

        return $this->buildEvaluationResult(
            workPattern: AttendancePolicy::PATTERN_SHIFT,
            isWorkingDay: $isWorkingDay,
            tolerance: $tolerance,
            matchedShiftCode: (string) ($shift['code'] ?? ''),
            matchedShiftName: (string) ($shift['name'] ?? ''),
            scheduledStart: $scheduledStart,
            scheduledEnd: $scheduledEnd,
            rawLateMinutes: $rawLateMinutes,
            grossWorkedMinutes: $grossWorked,
            netWorkedMinutes: $netWorked,
            requiredDailyMinutes: $requiredDaily,
            targetDurationMet: $targetMet,
            earlyLeaveMinutes: $earlyLeave,
            overtimeMinutes: $overtime,
        );
    }

    /**
     * @return array{
     *     work_pattern: string,
     *     is_working_day: bool,
     *     status: string,
     *     matched_shift_code: string|null,
     *     matched_shift_name: string|null,
     *     scheduled_start_at: string|null,
     *     scheduled_end_at: string|null,
     *     raw_late_minutes: int,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     *     gross_worked_minutes: int|null,
     *     net_worked_minutes: int|null,
     *     required_daily_minutes: int|null,
     *     target_duration_met: bool|null,
     *     early_leave_minutes: int|null,
     *     overtime_minutes: int|null,
     * }
     */
    private function evaluateFlexi(
        AttendancePolicy $policy,
        CarbonImmutable $checkIn,
        ?CarbonImmutable $checkOut,
        int $usedMonthlyLateMinutes,
        bool $isWorkingDay,
    ): array {
        /** @var array<string, mixed> $flexi */
        $flexi = is_array($policy->rules_json['flexi'] ?? null) ? $policy->rules_json['flexi'] : [];
        $requiredDaily = max(60, (int) ($flexi['required_daily_minutes'] ?? 480));
        $earliestCheckInTime = (string) ($flexi['earliest_check_in'] ?? '06:30');
        $latestCheckInTime = (string) ($flexi['latest_check_in'] ?? '10:30');

        $earliestWindow = $this->combineDateAndTime($checkIn, $earliestCheckInTime);
        $latestWindow = $this->combineDateAndTime($checkIn, $latestCheckInTime);

        if ($latestWindow->lessThan($earliestWindow)) {
            $latestWindow = $latestWindow->addDay();
        }

        $rawLateMinutes = $checkIn->greaterThan($latestWindow)
            ? (int) $latestWindow->diffInMinutes($checkIn)
            : 0;

        $tolerance = $this->applyLateTolerance($policy, $rawLateMinutes, $usedMonthlyLateMinutes);

        $grossWorked = null;
        $netWorked = null;
        $earlyLeave = null;
        $overtime = null;
        $targetMet = null;

        if ($checkOut instanceof CarbonImmutable) {
            $grossWorked = max(0, (int) $checkIn->diffInMinutes($checkOut));
            $netWorked = $grossWorked;
            $targetMet = $grossWorked >= $requiredDaily;
            $earlyLeave = max(0, $requiredDaily - $grossWorked);
            $overtime = max(0, $grossWorked - $requiredDaily);
        }

        return $this->buildEvaluationResult(
            workPattern: AttendancePolicy::PATTERN_FLEXI,
            isWorkingDay: $isWorkingDay,
            tolerance: $tolerance,
            matchedShiftCode: null,
            matchedShiftName: null,
            scheduledStart: $earliestWindow,
            scheduledEnd: $latestWindow,
            rawLateMinutes: $rawLateMinutes,
            grossWorkedMinutes: $grossWorked,
            netWorkedMinutes: $netWorked,
            requiredDailyMinutes: $requiredDaily,
            targetDurationMet: $targetMet,
            earlyLeaveMinutes: $earlyLeave,
            overtimeMinutes: $overtime,
        );
    }

    /**
     * @param  array{
     *     status: string,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     * }  $tolerance
     * @return array{
     *     work_pattern: string,
     *     is_working_day: bool,
     *     status: string,
     *     matched_shift_code: string|null,
     *     matched_shift_name: string|null,
     *     scheduled_start_at: string|null,
     *     scheduled_end_at: string|null,
     *     raw_late_minutes: int,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     *     gross_worked_minutes: int|null,
     *     net_worked_minutes: int|null,
     *     required_daily_minutes: int|null,
     *     target_duration_met: bool|null,
     *     early_leave_minutes: int|null,
     *     overtime_minutes: int|null,
     * }
     */
    private function buildEvaluationResult(
        string $workPattern,
        bool $isWorkingDay,
        array $tolerance,
        ?string $matchedShiftCode,
        ?string $matchedShiftName,
        ?CarbonImmutable $scheduledStart,
        ?CarbonImmutable $scheduledEnd,
        int $rawLateMinutes,
        ?int $grossWorkedMinutes,
        ?int $netWorkedMinutes,
        ?int $requiredDailyMinutes,
        ?bool $targetDurationMet,
        ?int $earlyLeaveMinutes,
        ?int $overtimeMinutes,
    ): array {
        return [
            'work_pattern' => $workPattern,
            'is_working_day' => $isWorkingDay,
            'status' => $tolerance['status'],
            'matched_shift_code' => $matchedShiftCode,
            'matched_shift_name' => $matchedShiftName,
            'scheduled_start_at' => $scheduledStart?->toIso8601String(),
            'scheduled_end_at' => $scheduledEnd?->toIso8601String(),
            'raw_late_minutes' => $rawLateMinutes,
            'tolerated_late_minutes' => $tolerance['tolerated_late_minutes'],
            'unexcused_late_minutes' => $tolerance['unexcused_late_minutes'],
            'consumed_monthly_tolerance_minutes' => $tolerance['consumed_monthly_tolerance_minutes'],
            'remaining_monthly_tolerance_minutes' => $tolerance['remaining_monthly_tolerance_minutes'],
            'monthly_quota_exceeded' => $tolerance['monthly_quota_exceeded'],
            'gross_worked_minutes' => $grossWorkedMinutes,
            'net_worked_minutes' => $netWorkedMinutes,
            'required_daily_minutes' => $requiredDailyMinutes,
            'target_duration_met' => $targetDurationMet,
            'early_leave_minutes' => $earlyLeaveMinutes,
            'overtime_minutes' => $overtimeMinutes,
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     tolerated_late_minutes: int,
     *     unexcused_late_minutes: int,
     *     consumed_monthly_tolerance_minutes: int,
     *     remaining_monthly_tolerance_minutes: int,
     *     monthly_quota_exceeded: bool,
     * }
     */
    private function applyLateTolerance(
        AttendancePolicy $policy,
        int $rawLateMinutes,
        int $usedMonthlyLateMinutes,
        ?int $dailyToleranceOverride = null,
    ): array {
        $dailyTolerance = $dailyToleranceOverride !== null
            ? max(0, $dailyToleranceOverride)
            : max(0, (int) ($policy->rules_json['late_tolerance_minutes'] ?? 0));
        $monthlyQuota = max(0, (int) ($policy->rules_json['monthly_late_tolerance_minutes'] ?? 0));
        $remainingBefore = max(0, $monthlyQuota - max(0, $usedMonthlyLateMinutes));

        if ($rawLateMinutes <= 0) {
            return [
                'status' => 'on_time',
                'tolerated_late_minutes' => 0,
                'unexcused_late_minutes' => 0,
                'consumed_monthly_tolerance_minutes' => 0,
                'remaining_monthly_tolerance_minutes' => $remainingBefore,
                'monthly_quota_exceeded' => false,
            ];
        }

        // Arriving past the daily grace limit disqualifies grace absorption for that day.
        if ($rawLateMinutes > $dailyTolerance) {
            return [
                'status' => 'late',
                'tolerated_late_minutes' => 0,
                'unexcused_late_minutes' => $rawLateMinutes,
                'consumed_monthly_tolerance_minutes' => 0,
                'remaining_monthly_tolerance_minutes' => $remainingBefore,
                'monthly_quota_exceeded' => false,
            ];
        }

        if ($remainingBefore >= $rawLateMinutes) {
            return [
                'status' => 'within_tolerance',
                'tolerated_late_minutes' => $rawLateMinutes,
                'unexcused_late_minutes' => 0,
                'consumed_monthly_tolerance_minutes' => $rawLateMinutes,
                'remaining_monthly_tolerance_minutes' => $remainingBefore - $rawLateMinutes,
                'monthly_quota_exceeded' => false,
            ];
        }

        $absorbed = $remainingBefore;

        return [
            'status' => 'late',
            'tolerated_late_minutes' => $absorbed,
            'unexcused_late_minutes' => $rawLateMinutes - $absorbed,
            'consumed_monthly_tolerance_minutes' => $absorbed,
            'remaining_monthly_tolerance_minutes' => 0,
            'monthly_quota_exceeded' => true,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $shifts
     * @return array{shift: array<string, mixed>, start: CarbonImmutable, end: CarbonImmutable}
     */
    private function resolveShiftWindow(
        array $shifts,
        CarbonImmutable $checkIn,
        ?string $shiftCode,
    ): array {
        if ($shiftCode !== null && trim($shiftCode) !== '') {
            $normalizedCode = strtoupper(trim($shiftCode));
            $matched = null;

            foreach ($shifts as $shift) {
                if (strtoupper(trim((string) ($shift['code'] ?? ''))) === $normalizedCode) {
                    $matched = $shift;
                    break;
                }
            }

            if ($matched === null) {
                throw new InvalidArgumentException("Kode shift \"{$shiftCode}\" tidak ditemukan dalam kebijakan.");
            }

            return $this->pickBestAnchorForShift($matched, $checkIn);
        }

        $best = null;
        $bestDiff = PHP_INT_MAX;

        foreach ($shifts as $shift) {
            $candidate = $this->pickBestAnchorForShift($shift, $checkIn);
            $diff = abs((int) $candidate['start']->diffInMinutes($checkIn));

            if ($diff < $bestDiff) {
                $bestDiff = $diff;
                $best = $candidate;
            }
        }

        if ($best === null) {
            throw new InvalidArgumentException('Tidak ada jadwal shift yang dapat dicocokkan.');
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $shift
     * @return array{shift: array<string, mixed>, start: CarbonImmutable, end: CarbonImmutable}
     */
    private function pickBestAnchorForShift(array $shift, CarbonImmutable $checkIn): array
    {
        $startTime = (string) ($shift['start_time'] ?? '07:00');
        $endTime = (string) ($shift['end_time'] ?? '15:00');
        $crossesMidnight = (bool) ($shift['crosses_midnight'] ?? false);

        $todayStart = $this->combineDateAndTime($checkIn, $startTime);
        $todayEnd = $this->combineDateAndTime($checkIn, $endTime);

        if ($crossesMidnight || $todayEnd->lessThanOrEqualTo($todayStart)) {
            $todayEnd = $todayEnd->addDay();

            // Check if check-in belongs to yesterday's overnight shift (e.g. 00:30 for a 21:00-07:00 shift).
            $yesterdayStart = $todayStart->subDay();
            $yesterdayEnd = $todayEnd->subDay();

            if ($checkIn->lessThanOrEqualTo($yesterdayEnd)) {
                return [
                    'shift' => $shift,
                    'start' => $yesterdayStart,
                    'end' => $yesterdayEnd,
                ];
            }
        }

        return [
            'shift' => $shift,
            'start' => $todayStart,
            'end' => $todayEnd,
        ];
    }

    private function combineDateAndTime(CarbonImmutable $reference, string $time): CarbonImmutable
    {
        $parts = explode(':', $time);
        $hour = (int) $parts[0];
        $minute = (int) ($parts[1] ?? 0);

        return $reference->setTime($hour, $minute, 0);
    }

    public function haversineDistanceMeters(
        float $latFrom,
        float $lngFrom,
        float $latTo,
        float $lngTo,
    ): float {
        $earthRadiusMeters = 6371000.0;

        $latDelta = deg2rad($latTo - $latFrom);
        $lngDelta = deg2rad($lngTo - $lngFrom);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($latFrom)) * cos(deg2rad($latTo)) * (sin($lngDelta / 2) ** 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadiusMeters * $c;
    }
}
