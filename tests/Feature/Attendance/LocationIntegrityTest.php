<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\LocationAnomaly;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Attendance\LocationIntegrityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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

function createLocationTenant(array &$createdTenants, string $slugPrefix = 'locint'): Tenant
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
function attachLocationMember(
    Tenant $tenant,
    string $name,
    ?string $roleName = 'member',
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

/**
 * @return array<string, mixed>
 */
function validLivenessMetaPayload(): array
{
    return [
        'passed' => true,
        'confidence' => 0.95,
        'challenges' => ['blink', 'turn_right'],
        'duration_ms' => 1800,
    ];
}

it('creates att_location_anomalies table only inside tenant db and enforces geofence, wifi ip, and mock location rules', function () use (&$createdTenants): void {
    Storage::fake('local');

    expect(Schema::hasTable('att_location_anomalies'))->toBeFalse();

    $tenant = createLocationTenant($createdTenants, 'locenf');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    expect(Schema::hasColumns('att_location_anomalies', [
        'id',
        'member_id',
        'attendance_id',
        'anomaly_type',
        'distance_meters',
        'speed_kmh',
        'meta_json',
        'resolved_at',
        'resolved_by_member_id',
    ]))->toBeTrue();

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Kantor Ketat',
        'code' => 'STRICT-01',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'allowed_methods' => [
                AttendancePolicy::METHOD_GPS_SELFIE,
                AttendancePolicy::METHOD_WIFI_IP,
            ],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60],
            'geofence' => [
                'enabled' => true,
                'latitude' => -6.922851,
                'longitude' => 109.126060,
                'radius_meters' => 150,
            ],
            'allowed_ips' => ['192.168.10.0/24'],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $staff = attachLocationMember($tenant, 'Pegawai Disiplin', 'member');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:50:00', 'Asia/Jakarta'));

    // 1. Outside geofence is rejected and recorded in att_location_anomalies.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.940000,
            'longitude' => 109.150000,
            'photo' => UploadedFile::fake()->image('outside.jpg', 320, 240),
            'liveness_meta' => validLivenessMetaPayload(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['method']);

    // 2. Mock location flag is rejected and logged as mock_location.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.922851,
            'longitude' => 109.126060,
            'is_mock_location' => true,
            'photo' => UploadedFile::fake()->image('mock.jpg', 320, 240),
            'liveness_meta' => validLivenessMetaPayload(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['latitude']);

    // 3. Invalid IP on wifi_ip is rejected and logged as invalid_ip.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->withServerVariables(['REMOTE_ADDR' => '10.99.99.5'])
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_WIFI_IP,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['method']);

    tenancy()->initialize($tenant);
    $anomalies = LocationAnomaly::query()
        ->where('member_id', $staff['member']->id)
        ->orderBy('id')
        ->get();

    expect($anomalies)->toHaveCount(3)
        ->and($anomalies[0]->anomaly_type)->toBe(LocationAnomaly::TYPE_OUTSIDE_GEOFENCE)
        ->and($anomalies[0]->distance_meters)->toBeGreaterThan(150.0)
        ->and($anomalies[0]->attendance_id)->toBeNull()
        ->and($anomalies[1]->anomaly_type)->toBe(LocationAnomaly::TYPE_MOCK_LOCATION)
        ->and($anomalies[2]->anomaly_type)->toBe(LocationAnomaly::TYPE_INVALID_IP)
        ->and($anomalies[2]->meta_json['ip_address'] ?? null)->toBe('10.99.99.5');
    tenancy()->end();

    // 4. Valid office CIDR IP on wifi_ip succeeds.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->withServerVariables(['REMOTE_ADDR' => '192.168.10.42'])
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_WIFI_IP,
        ])
        ->assertCreated();
});

it('detects impossible travel across rapid distant GPS check-in and check-out while allowing normal GPS jitter', function () use (&$createdTenants): void {
    Storage::fake('local');

    $tenant = createLocationTenant($createdTenants, 'loctrv');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Lapangan Tanpa Geofence',
        'code' => 'FIELD-01',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'allowed_methods' => [AttendancePolicy::METHOD_GPS_SELFIE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60],
            'geofence' => ['enabled' => false, 'latitude' => null, 'longitude' => null, 'radius_meters' => 150],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $staff = attachLocationMember($tenant, 'Pegawai Lapangan', 'member');

    // Check-in in Jakarta at 08:00 WIB.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:00:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.200000,
            'longitude' => 106.816666,
            'photo' => UploadedFile::fake()->image('jkt-in.jpg', 320, 240),
            'liveness_meta' => validLivenessMetaPayload(),
        ])
        ->assertCreated();

    // Small GPS jitter (119m drift 2 seconds later) does NOT trigger impossible travel.
    tenancy()->initialize($tenant);
    $integrityService = app(LocationIntegrityService::class);
    $jitterCheck = $integrityService->detectImpossibleTravel(
        $staff['member'],
        -6.201070,
        106.816666,
        CarbonImmutable::parse('2026-12-02 08:00:02', 'Asia/Jakarta'),
    );
    expect($jitterCheck['impossible'])->toBeFalse();
    tenancy()->end();

    // Attempt check-out 5 minutes later from Surabaya (~668 km away -> > 900 km/h).
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:05:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -7.257472,
            'longitude' => 112.752090,
            'photo' => UploadedFile::fake()->image('sby-out.jpg', 320, 240),
            'liveness_meta' => validLivenessMetaPayload(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['latitude']);

    tenancy()->initialize($tenant);
    $attendance = Attendance::query()->where('member_id', $staff['member']->id)->firstOrFail();
    $anomaly = LocationAnomaly::query()
        ->where('member_id', $staff['member']->id)
        ->where('anomaly_type', LocationAnomaly::TYPE_IMPOSSIBLE_TRAVEL)
        ->firstOrFail();

    expect($attendance->check_out_at)->toBeNull()
        ->and($anomaly->attendance_id)->toBe($attendance->id)
        ->and($anomaly->distance_meters)->toBeGreaterThan(600000.0)
        ->and($anomaly->speed_kmh)->toBeGreaterThan(900.0);
    tenancy()->end();
});

it('allows outside-geofence check-in with audited bypass when member holds attendance.bypass_geofence permission', function () use (&$createdTenants): void {
    Storage::fake('local');

    $tenant = createLocationTenant($createdTenants, 'locbyp');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Geofence Ketat',
        'code' => 'GEO-STRICT',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'allowed_methods' => [AttendancePolicy::METHOD_GPS_SELFIE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60],
            'geofence' => [
                'enabled' => true,
                'latitude' => -6.922851,
                'longitude' => 109.126060,
                'radius_meters' => 100,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $fieldOfficer = attachLocationMember(
        tenant: $tenant,
        name: 'Petugas Dinas Luar',
        roleName: 'member',
        extraPermissions: ['attendance.bypass_geofence'],
    );

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:55:00', 'Asia/Jakarta'));

    $this->actingAs($fieldOfficer['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.940000,
            'longitude' => 109.150000,
            'photo' => UploadedFile::fake()->image('bypass-in.jpg', 320, 240),
            'liveness_meta' => validLivenessMetaPayload(),
        ])
        ->assertCreated();

    tenancy()->initialize($tenant);
    $attendance = Attendance::query()->where('member_id', $fieldOfficer['member']->id)->firstOrFail();
    $anomaly = LocationAnomaly::query()->where('attendance_id', $attendance->id)->firstOrFail();
    $audit = AuditTrail::query()
        ->where('auditable_type', LocationAnomaly::class)
        ->where('auditable_id', (string) $anomaly->id)
        ->firstOrFail();

    expect($attendance->integrity_flags['anomalies'] ?? [])->toContain('geofence_bypass')
        ->and($anomaly->anomaly_type)->toBe(LocationAnomaly::TYPE_OUTSIDE_GEOFENCE)
        ->and($anomaly->resolved_at)->not->toBeNull()
        ->and($anomaly->resolved_by_member_id)->toBe($fieldOfficer['member']->id)
        ->and($anomaly->meta_json['bypassed'] ?? null)->toBeTrue()
        ->and($audit->metadata_json['event'] ?? null)->toBe('geofence_bypass')
        ->and($audit->metadata_json['permission'] ?? null)->toBe('attendance.bypass_geofence');
    tenancy()->end();
});
