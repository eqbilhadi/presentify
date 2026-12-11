<?php

declare(strict_types=1);

use App\Models\AttendancePolicy;
use App\Services\AI\AiGatewayService;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\AI\TextToPolicyService;
use App\Services\Audit\AuditTrailService;
use Tests\TestCase;

uses(TestCase::class);

function makeTextToPolicyService(): TextToPolicyService
{
    return new TextToPolicyService(
        app(AiGatewayService::class),
        app(AuditTrailService::class),
    );
}

it('normalizes fixed, shift, and flexi drafts into payloads valid for StorePolicyRequest', function (): void {
    $service = makeTextToPolicyService();

    // Fixed pattern with WITA alias, dot-separated times, and valid geofence coordinates.
    $fixedResult = $service->normalizeDraft([
        'name' => 'Kebijakan Kantor Cabang Bali',
        'code' => 'pol bali 01',
        'work_pattern' => 'fixed',
        'priority' => 25,
        'rules_json' => [
            'timezone' => 'WITA',
            'allowed_methods' => ['gps_selfie', 'wifi_ip', 'invalid_method'],
            'working_days' => [5, 1, 2, 3, 4, 9, 1],
            'late_tolerance_minutes' => 10,
            'monthly_late_tolerance_minutes' => 90,
            'geofence' => [
                'enabled' => true,
                'latitude' => -8.6705,
                'longitude' => 115.2126,
                'radius_meters' => 100,
            ],
            'allowed_ips' => ['10.10.1.0/24', ' 10.10.1.0/24 ', ''],
            'fixed' => [
                'start_time' => '7.30',
                'end_time' => '16.00',
                'break_minutes' => 60,
            ],
        ],
    ]);

    $service->validateAgainstStorePolicyRequest($fixedResult['draft'], enforceDatabaseRules: false);

    expect($fixedResult['draft']['code'])->toBe('POL-BALI-01')
        ->and($fixedResult['draft']['rules_json']['timezone'])->toBe('Asia/Makassar')
        ->and($fixedResult['draft']['rules_json']['allowed_methods'])->toBe(['gps_selfie', 'wifi_ip'])
        ->and($fixedResult['draft']['rules_json']['working_days'])->toBe([1, 2, 3, 4, 5])
        ->and($fixedResult['draft']['rules_json']['geofence']['enabled'])->toBeTrue()
        ->and($fixedResult['draft']['rules_json']['fixed'])->toBe([
            'start_time' => '07:30',
            'end_time' => '16:00',
            'break_minutes' => 60,
        ])
        ->and($fixedResult['warnings'])->toBe([]);

    // Shift pattern auto-infers crosses_midnight when end_time < start_time.
    $shiftResult = $service->normalizeDraft([
        'name' => 'Shift IGD Rumah Sakit',
        'work_pattern' => 'shift',
        'allowed_methods' => ['qr_kiosk'],
        'rules_json' => [
            'timezone' => 'WIT',
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 5,
            'monthly_late_tolerance_minutes' => 60,
            'shifts' => [
                ['code' => 'pagi', 'name' => 'Shift Pagi', 'start_time' => '07:00', 'end_time' => '15:00'],
                ['code' => 'malam', 'name' => 'Shift Malam', 'start_time' => '22:00', 'end_time' => '06:00'],
            ],
        ],
    ]);

    $service->validateAgainstStorePolicyRequest($shiftResult['draft'], enforceDatabaseRules: false);

    expect($shiftResult['draft']['work_pattern'])->toBe(AttendancePolicy::PATTERN_SHIFT)
        ->and($shiftResult['draft']['rules_json']['timezone'])->toBe('Asia/Jayapura')
        ->and($shiftResult['draft']['rules_json']['allowed_methods'])->toBe(['qr_kiosk'])
        ->and($shiftResult['draft']['rules_json']['shifts'][0]['crosses_midnight'])->toBeFalse()
        ->and($shiftResult['draft']['rules_json']['shifts'][1]['crosses_midnight'])->toBeTrue();

    // Flexi pattern clamps extreme values into StorePolicyRequest bounds.
    $flexiResult = $service->normalizeDraft([
        'name' => 'Kebijakan Riset Flexi',
        'work_pattern' => 'flexi',
        'priority' => 0,
        'rules_json' => [
            'timezone' => 'Mars/Olympus',
            'late_tolerance_minutes' => 999,
            'monthly_late_tolerance_minutes' => -10,
            'flexi' => [
                'required_daily_minutes' => 1200,
                'earliest_check_in' => '07:00',
                'latest_check_in' => '10:00',
            ],
        ],
    ]);

    $service->validateAgainstStorePolicyRequest($flexiResult['draft'], enforceDatabaseRules: false);

    expect($flexiResult['draft']['priority'])->toBe(1)
        ->and($flexiResult['draft']['rules_json']['late_tolerance_minutes'])->toBe(240)
        ->and($flexiResult['draft']['rules_json']['monthly_late_tolerance_minutes'])->toBe(0)
        ->and($flexiResult['draft']['rules_json']['flexi']['required_daily_minutes'])->toBe(960);
});

it('disables geofence with warning when coordinates are missing and resolves duplicate policy codes', function (): void {
    $service = makeTextToPolicyService();

    $result = $service->normalizeDraft(
        raw: [
            'name' => 'Kebijakan Lapangan',
            'code' => 'POL-STD',
            'unit_id' => 999,
            'is_default' => true,
            'work_pattern' => 'fixed',
            'rules_json' => [
                'geofence' => [
                    'enabled' => true,
                    'latitude' => null,
                    'longitude' => null,
                    'radius_meters' => 120,
                ],
            ],
        ],
        validUnitIds: [1, 2],
        existingCodes: ['POL-STD'],
    );

    $service->validateAgainstStorePolicyRequest($result['draft'], enforceDatabaseRules: false);

    expect($result['draft']['code'])->toBe('POL-STD-2')
        ->and($result['draft']['unit_id'])->toBeNull()
        ->and($result['draft']['rules_json']['geofence']['enabled'])->toBeFalse()
        ->and($result['draft']['rules_json']['geofence']['radius_meters'])->toBe(120)
        ->and($result['warnings'])->toHaveCount(4);
});

it('throws AiGatewayException when validating an explicitly malformed draft against StorePolicyRequest', function (): void {
    $service = makeTextToPolicyService();

    expect(fn () => $service->validateAgainstStorePolicyRequest([
        'name' => '',
        'work_pattern' => 'fixed',
        'rules_json' => [],
    ], enforceDatabaseRules: false))->toThrow(AiGatewayException::class);
});
