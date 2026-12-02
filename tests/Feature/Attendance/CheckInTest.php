<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\Menu;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\Attendance\AttendanceCheckInService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    CarbonImmutable::setTestNow();

    if (tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach ($createdTenants as $tenant) {
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

function createCheckInTenant(array &$createdTenants, string $slugPrefix = 'chkin'): Tenant
{
    $slug = $slugPrefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

/**
 * @param  array<int, string>  $extraPermissions
 * @return array{user: User, member: Member}
 */
function attachCheckInMember(
    Tenant $tenant,
    string $name,
    ?string $roleName = null,
    ?Unit $unit = null,
    array $extraPermissions = [],
): array {
    $user = User::factory()->create(['name' => $name]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);

    if ($roleName !== null) {
        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->firstOrFail();
        $user->assignRole($role);
    }

    foreach ($extraPermissions as $permissionName) {
        $permission = Permission::query()->firstOrCreate(
            ['name' => $permissionName, 'guard_name' => 'web'],
            ['group' => 'Presensi'],
        );
        $user->givePermissionTo($permission);
    }

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'name' => $name,
        'position' => 'Staf',
        'unit_id' => $unit?->id,
        'status' => 'active',
        'is_active' => true,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return [
        'user' => $user,
        'member' => $member,
    ];
}

it('adds integrity columns to att_attendances in tenant db, isolates routes, and enforces 403 permissions', function () use (&$createdTenants): void {
    expect(Schema::hasTable('att_attendances'))->toBeFalse();

    $tenant = createCheckInTenant($createdTenants, 'chkperm');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    expect(Schema::hasColumns('att_attendances', [
        'client_uuid',
        'check_in_photo_path',
        'check_out_photo_path',
        'device_fingerprint',
        'liveness_meta',
        'integrity_flags',
        'client_recorded_at',
        'offline_payload_signature',
    ]))->toBeTrue();
    tenancy()->end();

    $viewerOnly = attachCheckInMember($tenant, 'Viewer Saja', null, null, ['attendances.view']);
    $noPerm = attachCheckInMember($tenant, 'Tanpa Izin', null, null, []);

    // Guest redirects to SSO login.
    $this->get("{$baseUrl}/attendance/check-in")
        ->assertRedirect("{$baseUrl}/sso/login");

    // Central domain rejects tenant attendance routes with 404.
    $this->actingAs($viewerOnly['user'])
        ->get('http://presentify.test/attendance/check-in')
        ->assertNotFound();

    $this->actingAs($viewerOnly['user'])
        ->post('http://presentify.test/attendance/check-in')
        ->assertNotFound();

    // User without attendances.view gets 403.
    $this->actingAs($noPerm['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/check-in")
        ->assertForbidden();

    // User with attendances.view only can view Inertia page & JSON index but gets 403 on check-in/out.
    $this->actingAs($viewerOnly['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/check-in")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/check-in')
            ->has('currentMember')
            ->has('recentHistory')
            ->has('serverTime')
        );

    tenancy()->initialize($tenant);
    $menu = Menu::query()->where('permission_prefix', 'attendances')->first();
    expect($menu?->route_name)->toBe('tenant.attendance.check-in.index');
    tenancy()->end();

    $this->actingAs($viewerOnly['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("{$baseUrl}/attendance/check-in")
        ->assertOk()
        ->assertJsonStructure([
            'current_member',
            'active_policy',
            'today_attendance',
            'recent_history',
            'server_time',
        ]);

    $this->actingAs($viewerOnly['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE])
        ->assertForbidden();

    $this->actingAs($viewerOnly['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE])
        ->assertForbidden();
});

it('handles normal check-in and check-out across fixed, shift, and flexi-time policies', function () use (&$createdTenants): void {
    $tenant = createCheckInTenant($createdTenants, 'chkpat');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    $fixedUnit = Unit::query()->create(['name' => 'Unit Fixed', 'code' => 'FIX', 'is_active' => true]);
    $shiftUnit = Unit::query()->create(['name' => 'Unit Shift', 'code' => 'SHF', 'is_active' => true]);
    $flexiUnit = Unit::query()->create(['name' => 'Unit Flexi', 'code' => 'FLX', 'is_active' => true]);

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Fixed',
        'code' => 'FIX-01',
        'unit_id' => $fixedUnit->id,
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => [
                'start_time' => '08:00',
                'end_time' => '17:00',
                'break_minutes' => 60,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Shift',
        'code' => 'SHF-01',
        'unit_id' => $shiftUnit->id,
        'work_pattern' => AttendancePolicy::PATTERN_SHIFT,
        'rules_json' => [
            'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 10,
            'monthly_late_tolerance_minutes' => 30,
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
        'priority' => 10,
        'is_default' => false,
        'is_active' => true,
    ]);

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Flexi',
        'code' => 'FLX-01',
        'unit_id' => $flexiUnit->id,
        'work_pattern' => AttendancePolicy::PATTERN_FLEXI,
        'rules_json' => [
            'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 0,
            'monthly_late_tolerance_minutes' => 0,
            'flexi' => [
                'required_daily_minutes' => 480,
                'earliest_check_in' => '06:30',
                'latest_check_in' => '10:30',
            ],
        ],
        'priority' => 10,
        'is_default' => false,
        'is_active' => true,
    ]);
    tenancy()->end();

    $fixedStaff = attachCheckInMember($tenant, 'Pegawai Fixed', 'member', $fixedUnit);
    $shiftStaff = attachCheckInMember($tenant, 'Pegawai Shift', 'member', $shiftUnit);
    $flexiStaff = attachCheckInMember($tenant, 'Pegawai Flexi', 'member', $flexiUnit);

    // 1. Fixed pattern: late check-in (08:25 > 15m tolerance) + check-out at 17:00.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 08:25:00'));
    $this->actingAs($fixedStaff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => 'fp-fixed-device-001',
        ])
        ->assertRedirect("{$baseUrl}/attendance/check-in");

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 17:00:00'));
    $this->actingAs($fixedStaff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => 'fp-fixed-device-001',
            'notes' => 'Selesai bekerja',
        ])
        ->assertRedirect("{$baseUrl}/attendance/check-in");

    tenancy()->initialize($tenant);
    $fixedRecord = Attendance::query()->where('member_id', $fixedStaff['member']->id)->firstOrFail();
    expect($fixedRecord->status)->toBe(Attendance::STATUS_LATE)
        ->and($fixedRecord->late_minutes)->toBe(25)
        ->and($fixedRecord->worked_minutes)->toBe(455) // 515 gross - 60 break
        ->and($fixedRecord->early_leave_minutes)->toBe(0);

    // Audit trail created for check-in & check-out with redacted device_fingerprint.
    $auditLogs = AuditTrail::query()
        ->where('auditable_type', Attendance::class)
        ->where('auditable_id', (string) $fixedRecord->id)
        ->orderBy('id')
        ->get();

    expect($auditLogs)->toHaveCount(2)
        ->and($auditLogs[0]->action)->toBe(AuditTrail::ACTION_CREATED)
        ->and($auditLogs[0]->after_json['device_fingerprint'])->toBe('[REDACTED]')
        ->and($auditLogs[1]->action)->toBe(AuditTrail::ACTION_UPDATED);
    tenancy()->end();

    // 2. Shift pattern: overnight shift check-in at 21:05 and check-out next day 07:05.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 21:05:00'));
    $this->actingAs($shiftStaff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'shift_code' => 'MALAM',
        ])
        ->assertCreated();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:05:00'));
    $this->actingAs($shiftStaff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    $shiftRecord = Attendance::query()->where('member_id', $shiftStaff['member']->id)->firstOrFail();
    expect($shiftRecord->work_pattern)->toBe(AttendancePolicy::PATTERN_SHIFT)
        ->and($shiftRecord->shift_code)->toBe('MALAM')
        ->and($shiftRecord->status)->toBe(Attendance::STATUS_PRESENT)
        ->and($shiftRecord->worked_minutes)->toBe(600);
    tenancy()->end();

    // 3. Flexi-time pattern: check-in at 09:00 and check-out early at 14:00 (300m < 480m required).
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:00:00'));
    $this->actingAs($flexiStaff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertCreated();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 14:00:00'));
    $this->actingAs($flexiStaff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    $flexiRecord = Attendance::query()->where('member_id', $flexiStaff['member']->id)->firstOrFail();
    expect($flexiRecord->work_pattern)->toBe(AttendancePolicy::PATTERN_FLEXI)
        ->and($flexiRecord->status)->toBe(Attendance::STATUS_EARLY_LEAVE)
        ->and($flexiRecord->worked_minutes)->toBe(300)
        ->and($flexiRecord->early_leave_minutes)->toBe(180);
    tenancy()->end();
});

it('prevents double check-in, double check-out, duplicate client_uuid, and check-out without check-in', function () use (&$createdTenants): void {
    $tenant = createCheckInTenant($createdTenants, 'chkdup');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Default',
        'code' => 'DEF-01',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $staff = attachCheckInMember($tenant, 'Pegawai Uji', 'member');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:55:00'));

    // Check-out before check-in fails.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_out']);

    $clientUuid = (string) Str::uuid();

    // First check-in succeeds.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'client_uuid' => $clientUuid,
        ])
        ->assertCreated();

    // Second check-in on the same date is blocked.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_in']);

    // Duplicate client_uuid on another day is blocked.
    tenancy()->initialize($tenant);
    $service = app(AttendanceCheckInService::class);
    expect(fn () => $service->checkIn(
        member: $staff['member'],
        payload: [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'client_uuid' => $clientUuid,
        ],
        at: CarbonImmutable::parse('2026-12-02 07:55:00'),
    ))->toThrow(ValidationException::class);
    tenancy()->end();

    // Check-out succeeds once, second check-out fails.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 16:35:00'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertOk();

    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_out']);
});

it('stores selfie photos to tenant disk and validates gps_selfie requirements', function () use (&$createdTenants): void {
    Storage::fake('local');

    $tenant = createCheckInTenant($createdTenants, 'chkpht');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan GPS Selfie',
        'code' => 'GPS-01',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => [AttendancePolicy::METHOD_GPS_SELFIE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
            'geofence' => [
                'enabled' => true,
                'latitude' => -6.200000,
                'longitude' => 106.816666,
                'radius_meters' => 200,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $staff = attachCheckInMember($tenant, 'Pegawai Selfie', 'member');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:50:00'));

    // Missing photo for gps_selfie fails validation.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.200100,
            'longitude' => 106.816700,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['photo']);

    // Valid check-in with selfie and liveness_meta JSON string (multipart FormData simulation).
    $checkInPhoto = UploadedFile::fake()->image('checkin.jpg', 320, 240);
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.200100,
            'longitude' => 106.816700,
            'accuracy_meters' => 12.5,
            'photo' => $checkInPhoto,
            'liveness_meta' => json_encode([
                'passed' => true,
                'confidence' => 0.94,
                'challenges' => ['blink', 'turn_left'],
                'duration_ms' => 2100,
            ], JSON_THROW_ON_ERROR),
        ])
        ->assertRedirect("{$baseUrl}/attendance/check-in");

    // Check-out with selfie and liveness_meta.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 16:35:00'));
    $checkOutPhoto = UploadedFile::fake()->image('checkout.webp', 320, 240);
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.200150,
            'longitude' => 106.816720,
            'photo' => $checkOutPhoto,
            'liveness_meta' => json_encode([
                'passed' => true,
                'confidence' => 0.91,
                'challenges' => ['turn_right', 'blink'],
                'duration_ms' => 1850,
            ], JSON_THROW_ON_ERROR),
        ])
        ->assertRedirect("{$baseUrl}/attendance/check-in");

    tenancy()->initialize($tenant);
    $record = Attendance::query()->where('member_id', $staff['member']->id)->firstOrFail();

    expect($record->check_in_photo_path)->not->toBeNull()
        ->and($record->check_out_photo_path)->not->toBeNull()
        ->and(Storage::disk('local')->exists((string) $record->check_in_photo_path))->toBeTrue()
        ->and(Storage::disk('local')->exists((string) $record->check_out_photo_path))->toBeTrue()
        ->and($record->liveness_meta['passed'] ?? null)->toBeTrue()
        ->and($record->liveness_meta['confidence'] ?? null)->toBe(0.94)
        ->and($record->liveness_meta['check_out']['passed'] ?? null)->toBeTrue()
        ->and($record->liveness_meta['check_out']['confidence'] ?? null)->toBe(0.91)
        ->and($record->geo_data['check_in']['distance_meters'] ?? null)->not->toBeNull()
        ->and($record->geo_data['check_out']['distance_meters'] ?? null)->not->toBeNull();
    tenancy()->end();
});

it('requires complete liveness_meta when gps_selfie is used and rejects missing or incomplete payloads', function () use (&$createdTenants): void {
    Storage::fake('local');

    $tenant = createCheckInTenant($createdTenants, 'chkliv');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Wajib Liveness',
        'code' => 'LIV-01',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'allowed_methods' => [AttendancePolicy::METHOD_GPS_SELFIE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $staff = attachCheckInMember($tenant, 'Pegawai Liveness', 'member');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:55:00'));

    $invalidPayloads = [
        'missing' => null,
        'not_passed' => [
            'passed' => false,
            'confidence' => 0.9,
            'challenges' => ['blink'],
            'duration_ms' => 1200,
        ],
        'low_confidence' => [
            'passed' => true,
            'confidence' => 0.35,
            'challenges' => ['blink'],
            'duration_ms' => 1200,
        ],
        'empty_challenges' => [
            'passed' => true,
            'confidence' => 0.9,
            'challenges' => [],
            'duration_ms' => 1200,
        ],
        'invalid_challenge_name' => [
            'passed' => true,
            'confidence' => 0.9,
            'challenges' => ['smile'],
            'duration_ms' => 1200,
        ],
        'zero_duration' => [
            'passed' => true,
            'confidence' => 0.9,
            'challenges' => ['blink', 'turn_left'],
            'duration_ms' => 0,
        ],
    ];

    foreach ($invalidPayloads as $livenessPayload) {
        $body = [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
        ];

        if ($livenessPayload !== null) {
            $body['liveness_meta'] = $livenessPayload;
        }

        $this->actingAs($staff['user'])
            ->withoutMiddleware(ScopeSessions::class)
            ->postJson("{$baseUrl}/attendance/check-in", $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['liveness_meta']);
    }

    // Complete liveness_meta succeeds on check-in.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'photo' => UploadedFile::fake()->image('selfie-ok.jpg', 320, 240),
            'liveness_meta' => [
                'passed' => true,
                'confidence' => 0.89,
                'challenges' => ['blink', 'turn_right'],
                'duration_ms' => 1950,
            ],
        ])
        ->assertCreated();

    // Check-out without liveness_meta is rejected for gps_selfie.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 16:35:00'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'photo' => UploadedFile::fake()->image('selfie-out-missing.jpg', 320, 240),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['liveness_meta']);

    // Check-out with complete liveness_meta succeeds.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'photo' => UploadedFile::fake()->image('selfie-out-ok.jpg', 320, 240),
            'liveness_meta' => [
                'passed' => true,
                'confidence' => 0.92,
                'challenges' => ['turn_left', 'blink'],
                'duration_ms' => 1700,
            ],
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    $record = Attendance::query()->where('member_id', $staff['member']->id)->firstOrFail();
    expect($record->liveness_meta['passed'] ?? null)->toBeTrue()
        ->and($record->liveness_meta['challenges'] ?? null)->toBe(['blink', 'turn_right'])
        ->and($record->liveness_meta['check_out']['passed'] ?? null)->toBeTrue()
        ->and($record->liveness_meta['check_out']['challenges'] ?? null)->toBe(['turn_left', 'blink']);
    tenancy()->end();
});
