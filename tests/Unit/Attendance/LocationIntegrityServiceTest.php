<?php

declare(strict_types=1);

use App\Models\AttendancePolicy;
use App\Services\Attendance\PolicyEvaluatorService;
use App\Services\Attendance\PolicyManagementService;
use App\Services\Organization\UnitHierarchyService;

function makeLocationEvaluator(): PolicyEvaluatorService
{
    return new PolicyEvaluatorService(
        new PolicyManagementService(new UnitHierarchyService),
    );
}

it('calculates haversine distances across single and multi-zone office geofences', function (): void {
    $evaluator = makeLocationEvaluator();

    $policy = new AttendancePolicy([
        'name' => 'Multi Kantor',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => ['gps_selfie'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'geofence' => [
                'enabled' => true,
                'latitude' => -6.200000,
                'longitude' => 106.816666,
                'radius_meters' => 150,
            ],
            'geofences' => [
                [
                    'name' => 'Kantor Cabang Tegal',
                    'latitude' => -6.869400,
                    'longitude' => 109.140200,
                    'radius_meters' => 200,
                ],
            ],
        ],
    ]);

    // Inside primary Jakarta zone (~50 m away).
    $jakartaInside = $evaluator->evaluateGeofence($policy, -6.200450, 106.816666);
    expect($jakartaInside['within'])->toBeTrue()
        ->and($jakartaInside['radius_meters'])->toBe(150)
        ->and($jakartaInside['distance_meters'])->toBeLessThan(150.0);

    // Inside secondary Tegal zone (~55 m away).
    $tegalInside = $evaluator->evaluateGeofence($policy, -6.869900, 109.140200);
    expect($tegalInside['within'])->toBeTrue()
        ->and($tegalInside['radius_meters'])->toBe(200)
        ->and($tegalInside['distance_meters'])->toBeLessThan(200.0);

    // Outside both zones -> picks nearest distance.
    $outsideAll = $evaluator->evaluateGeofence($policy, -6.922851, 109.126060);
    expect($outsideAll['within'])->toBeFalse()
        ->and($outsideAll['distance_meters'])->toBeGreaterThan(200.0);
});
