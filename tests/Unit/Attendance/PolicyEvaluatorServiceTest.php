<?php

declare(strict_types=1);

use App\Models\AttendancePolicy;
use App\Services\Attendance\PolicyEvaluatorService;
use App\Services\Attendance\PolicyManagementService;
use App\Services\Organization\UnitHierarchyService;
use Carbon\CarbonImmutable;

function makeEvaluator(): PolicyEvaluatorService
{
    return new PolicyEvaluatorService(
        new PolicyManagementService(new UnitHierarchyService),
    );
}

it('validates working days, allowed methods, office IP CIDR, and GPS geofence radius', function () {
    $evaluator = makeEvaluator();

    $policy = new AttendancePolicy([
        'name' => 'Kebijakan Kantor Pusat',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => ['gps_selfie', 'wifi_ip'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
            'geofence' => [
                'enabled' => true,
                'latitude' => -6.200000,
                'longitude' => 106.816666,
                'radius_meters' => 150,
            ],
            'allowed_ips' => ['192.168.1.0/24', '203.0.113.10'],
        ],
    ]);

    expect($evaluator->isWorkingDay($policy, CarbonImmutable::parse('2026-11-30')))->toBeTrue() // Monday
        ->and($evaluator->isWorkingDay($policy, CarbonImmutable::parse('2026-11-29')))->toBeFalse() // Sunday
        ->and($evaluator->isMethodAllowed($policy, 'gps_selfie'))->toBeTrue()
        ->and($evaluator->isMethodAllowed($policy, 'qr_kiosk'))->toBeFalse();

    // IP validation.
    expect($evaluator->validateMethodAndLocation($policy, 'wifi_ip', '192.168.1.55')['valid'])->toBeTrue()
        ->and($evaluator->validateMethodAndLocation($policy, 'wifi_ip', '203.0.113.10')['valid'])->toBeTrue()
        ->and($evaluator->validateMethodAndLocation($policy, 'wifi_ip', '10.0.0.5')['valid'])->toBeFalse();

    // Geofence validation: ~55m away passes, ~2km away fails, missing coordinates fails.
    $insideGeo = $evaluator->validateMethodAndLocation($policy, 'gps_selfie', null, -6.200450, 106.816666);
    $outsideGeo = $evaluator->validateMethodAndLocation($policy, 'gps_selfie', null, -6.220000, 106.816666);
    $missingGeo = $evaluator->validateMethodAndLocation($policy, 'gps_selfie');

    expect($insideGeo['valid'])->toBeTrue()
        ->and($insideGeo['distance_meters'])->toBeLessThan(150.0)
        ->and($outsideGeo['valid'])->toBeFalse()
        ->and($outsideGeo['distance_meters'])->toBeGreaterThan(150.0)
        ->and($missingGeo['valid'])->toBeFalse();
});

it('evaluates fixed schedule on-time, daily tolerance, late penalty, early leave, and overtime', function () {
    $evaluator = makeEvaluator();

    $policy = new AttendancePolicy([
        'name' => 'Jam Tetap Standar',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => ['gps_selfie'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => [
                'start_time' => '08:00',
                'end_time' => '16:30',
                'break_minutes' => 60,
            ],
        ],
    ]);

    // On time + 30 minutes overtime.
    $onTime = $evaluator->evaluate(
        $policy,
        CarbonImmutable::parse('2026-11-30 07:55:00'),
        CarbonImmutable::parse('2026-11-30 17:00:00'),
    );

    expect($onTime['status'])->toBe('on_time')
        ->and($onTime['raw_late_minutes'])->toBe(0)
        ->and($onTime['gross_worked_minutes'])->toBe(545)
        ->and($onTime['net_worked_minutes'])->toBe(485)
        ->and($onTime['early_leave_minutes'])->toBe(0)
        ->and($onTime['overtime_minutes'])->toBe(30)
        ->and($onTime['target_duration_met'])->toBeTrue();

    // 10 minutes late (<= 15m daily tolerance) + 20 minutes early leave.
    $withinTolerance = $evaluator->evaluate(
        $policy,
        CarbonImmutable::parse('2026-11-30 08:10:00'),
        CarbonImmutable::parse('2026-11-30 16:10:00'),
    );

    expect($withinTolerance['status'])->toBe('within_tolerance')
        ->and($withinTolerance['raw_late_minutes'])->toBe(10)
        ->and($withinTolerance['tolerated_late_minutes'])->toBe(10)
        ->and($withinTolerance['unexcused_late_minutes'])->toBe(0)
        ->and($withinTolerance['consumed_monthly_tolerance_minutes'])->toBe(10)
        ->and($withinTolerance['remaining_monthly_tolerance_minutes'])->toBe(50)
        ->and($withinTolerance['early_leave_minutes'])->toBe(20);

    // 25 minutes late (> 15m daily tolerance) -> full 25 minutes unexcused late, consumes 0 monthly tolerance.
    $beyondDaily = $evaluator->evaluate(
        $policy,
        CarbonImmutable::parse('2026-11-30 08:25:00'),
    );

    expect($beyondDaily['status'])->toBe('late')
        ->and($beyondDaily['tolerated_late_minutes'])->toBe(0)
        ->and($beyondDaily['unexcused_late_minutes'])->toBe(25)
        ->and($beyondDaily['consumed_monthly_tolerance_minutes'])->toBe(0)
        ->and($beyondDaily['monthly_quota_exceeded'])->toBeFalse();
});

it('evaluates shift schedules including overnight shifts crossing midnight', function () {
    $evaluator = makeEvaluator();

    $policy = new AttendancePolicy([
        'name' => 'Shift RS 24 Jam',
        'work_pattern' => AttendancePolicy::PATTERN_SHIFT,
        'rules_json' => [
            'allowed_methods' => ['qr_kiosk'],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 10,
            'monthly_late_tolerance_minutes' => 60,
            'shifts' => [
                [
                    'code' => 'PAGI',
                    'name' => 'Shift Pagi',
                    'start_time' => '07:00',
                    'end_time' => '15:00',
                    'crosses_midnight' => false,
                ],
                [
                    'code' => 'MALAM',
                    'name' => 'Shift Malam',
                    'start_time' => '21:00',
                    'end_time' => '07:00',
                    'crosses_midnight' => true,
                ],
            ],
        ],
    ]);

    // Auto-detect overnight shift when checking in at 21:08 -> within 10m tolerance, checkout next morning at 07:15.
    $nightShift = $evaluator->evaluate(
        $policy,
        CarbonImmutable::parse('2026-11-28 21:08:00'),
        CarbonImmutable::parse('2026-11-29 07:15:00'),
    );

    expect($nightShift['matched_shift_code'])->toBe('MALAM')
        ->and($nightShift['status'])->toBe('within_tolerance')
        ->and($nightShift['raw_late_minutes'])->toBe(8)
        ->and($nightShift['gross_worked_minutes'])->toBe(607)
        ->and($nightShift['overtime_minutes'])->toBe(15)
        ->and($nightShift['early_leave_minutes'])->toBe(0)
        ->and($nightShift['target_duration_met'])->toBeTrue();

    // Late check-in past midnight (00:05 for 21:00 shift) anchors to yesterday's overnight shift.
    $afterMidnightLate = $evaluator->evaluate(
        $policy,
        CarbonImmutable::parse('2026-11-29 00:05:00'),
        CarbonImmutable::parse('2026-11-29 07:00:00'),
        0,
        'MALAM',
    );

    expect($afterMidnightLate['matched_shift_code'])->toBe('MALAM')
        ->and($afterMidnightLate['status'])->toBe('late')
        ->and($afterMidnightLate['raw_late_minutes'])->toBe(185);

    expect(fn () => $evaluator->evaluate($policy, CarbonImmutable::parse('2026-11-28 07:00:00'), null, 0, 'UNKNOWN'))
        ->toThrow(InvalidArgumentException::class);
});

it('evaluates flexi-time check-in window and daily duration target fulfillment', function () {
    $evaluator = makeEvaluator();

    $policy = new AttendancePolicy([
        'name' => 'Flexi Kantor',
        'work_pattern' => AttendancePolicy::PATTERN_FLEXI,
        'rules_json' => [
            'allowed_methods' => ['browser_remote'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'flexi' => [
                'required_daily_minutes' => 480,
                'earliest_check_in' => '06:30',
                'latest_check_in' => '10:30',
            ],
        ],
    ]);

    // Check-in at 09:45 (inside 06:30-10:30 window) and work 8.5 hours (510 min >= 480).
    $flexiFulfilled = $evaluator->evaluate(
        $policy,
        CarbonImmutable::parse('2026-11-30 09:45:00'),
        CarbonImmutable::parse('2026-11-30 18:15:00'),
    );

    expect($flexiFulfilled['status'])->toBe('on_time')
        ->and($flexiFulfilled['raw_late_minutes'])->toBe(0)
        ->and($flexiFulfilled['gross_worked_minutes'])->toBe(510)
        ->and($flexiFulfilled['target_duration_met'])->toBeTrue()
        ->and($flexiFulfilled['early_leave_minutes'])->toBe(0)
        ->and($flexiFulfilled['overtime_minutes'])->toBe(30);

    // Check-in at 11:00 (30 min past latest_check_in 10:30) and work 420 min (60 min deficit).
    $flexiLateShort = $evaluator->evaluate(
        $policy,
        CarbonImmutable::parse('2026-11-30 11:00:00'),
        CarbonImmutable::parse('2026-11-30 18:00:00'),
    );

    expect($flexiLateShort['status'])->toBe('late')
        ->and($flexiLateShort['raw_late_minutes'])->toBe(30)
        ->and($flexiLateShort['target_duration_met'])->toBeFalse()
        ->and($flexiLateShort['early_leave_minutes'])->toBe(60);
});

it('tracks cumulative monthly late tolerance across multiple days and caps absorption at monthly quota', function () {
    $evaluator = makeEvaluator();

    $policy = new AttendancePolicy([
        'name' => 'Toleransi Akumulasi',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => ['gps_selfie'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 25,
            'fixed' => [
                'start_time' => '08:00',
                'end_time' => '16:30',
                'break_minutes' => 60,
            ],
        ],
    ]);

    // Day 1: 12m late -> absorbed (used: 12/25).
    $day1 = $evaluator->evaluate($policy, CarbonImmutable::parse('2026-11-02 08:12:00'), null, 0);
    // Day 2: 10m late -> absorbed (used: 22/25).
    $day2 = $evaluator->evaluate($policy, CarbonImmutable::parse('2026-11-03 08:10:00'), null, 12);
    // Day 3: 8m late -> only 3m remaining in quota, 5m unexcused late, monthly quota exceeded!
    $day3 = $evaluator->evaluate($policy, CarbonImmutable::parse('2026-11-04 08:08:00'), null, 22);
    // Day 4: 5m late -> 0 remaining, full 5m unexcused late.
    $day4 = $evaluator->evaluate($policy, CarbonImmutable::parse('2026-11-05 08:05:00'), null, 25);

    expect($day1['status'])->toBe('within_tolerance')
        ->and($day1['remaining_monthly_tolerance_minutes'])->toBe(13)
        ->and($day2['status'])->toBe('within_tolerance')
        ->and($day2['remaining_monthly_tolerance_minutes'])->toBe(3)
        ->and($day3['status'])->toBe('late')
        ->and($day3['tolerated_late_minutes'])->toBe(3)
        ->and($day3['unexcused_late_minutes'])->toBe(5)
        ->and($day3['monthly_quota_exceeded'])->toBeTrue()
        ->and($day4['status'])->toBe('late')
        ->and($day4['tolerated_late_minutes'])->toBe(0)
        ->and($day4['unexcused_late_minutes'])->toBe(5);

    $summary = $evaluator->summarizeMonthlyTolerance($policy, [$day1, $day2, $day3, $day4]);

    expect($summary['quota_minutes'])->toBe(25)
        ->and($summary['used_tolerance_minutes'])->toBe(25)
        ->and($summary['remaining_tolerance_minutes'])->toBe(0)
        ->and($summary['total_unexcused_late_minutes'])->toBe(10)
        ->and($summary['within_tolerance_days'])->toBe(2)
        ->and($summary['late_days'])->toBe(2);
});

it('evaluates UTC check-in timestamps against the policy configured Indonesian timezone', function () {
    $evaluator = makeEvaluator();

    $wibPolicy = new AttendancePolicy([
        'name' => 'Kebijakan WIB',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'allowed_methods' => ['gps_selfie'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 120,
            'fixed' => [
                'start_time' => '07:30',
                'end_time' => '16:00',
                'break_minutes' => 60,
            ],
        ],
    ]);

    $witaPolicy = new AttendancePolicy([
        'name' => 'Kebijakan WITA',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'timezone' => 'Asia/Makassar',
            'allowed_methods' => ['gps_selfie'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 120,
            'fixed' => [
                'start_time' => '07:30',
                'end_time' => '16:00',
                'break_minutes' => 60,
            ],
        ],
    ]);

    // 03:41:42 UTC == 10:41:42 WIB (+7) == 11:41:42 WITA (+8).
    $utcCheckIn = CarbonImmutable::parse('2026-12-02 03:41:42', 'UTC');

    $wibResult = $evaluator->evaluate($wibPolicy, $utcCheckIn);
    $witaResult = $evaluator->evaluate($witaPolicy, $utcCheckIn);

    expect($wibResult['status'])->toBe('late')
        ->and($wibResult['raw_late_minutes'])->toBe(191)
        ->and($wibResult['unexcused_late_minutes'])->toBe(191)
        ->and($witaResult['status'])->toBe('late')
        ->and($witaResult['raw_late_minutes'])->toBe(251)
        ->and($witaResult['unexcused_late_minutes'])->toBe(251);
});
