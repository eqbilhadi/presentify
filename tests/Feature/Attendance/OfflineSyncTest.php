<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Attendance\OfflineAttendanceSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

function createOfflineTenant(array &$createdTenants, string $slugPrefix = 'offsync'): Tenant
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
function attachOfflineMember(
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

it('issues tenant-and-user-bound offline signing token and enforces route isolation and permissions', function () use (&$createdTenants): void {
    $tenant = createOfflineTenant($createdTenants, 'offtok');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    $viewerOnly = attachOfflineMember($tenant, 'Viewer Saja', null, ['attendances.view']);
    $staff = attachOfflineMember($tenant, 'Pegawai Offline', 'member');

    // Guest redirects to SSO login.
    $this->get("{$baseUrl}/attendance/offline-token")
        ->assertRedirect("{$baseUrl}/sso/login");

    // Central domain returns 404.
    $this->actingAs($staff['user'])
        ->get('http://presentify.test/attendance/offline-token')
        ->assertNotFound();

    $this->actingAs($staff['user'])
        ->postJson('http://presentify.test/attendance/offline-sync', ['items' => []])
        ->assertNotFound();

    // User without attendances.create gets 403.
    $this->actingAs($viewerOnly['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("{$baseUrl}/attendance/offline-token")
        ->assertForbidden();

    $this->actingAs($viewerOnly['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/offline-sync", ['items' => []])
        ->assertForbidden();

    // Authorized member receives HMAC signing token bound to tenant & member.
    $response = $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("{$baseUrl}/attendance/offline-token")
        ->assertOk()
        ->assertJsonStructure([
            'secret',
            'algorithm',
            'tenant_id',
            'member_id',
            'max_age_hours',
            'max_future_skew_minutes',
            'issued_at',
            'expires_at',
        ]);

    expect($response->json('algorithm'))->toBe('HMAC-SHA256')
        ->and($response->json('tenant_id'))->toBe($tenant->id)
        ->and($response->json('member_id'))->toBe($staff['member']->id)
        ->and($response->json('max_age_hours'))->toBe(72)
        ->and(strlen((string) $response->json('secret')))->toBe(64);
});

it('syncs signed offline batch idempotently with chronological ordering and selfie storage', function () use (&$createdTenants): void {
    Storage::fake('local');

    $tenant = createOfflineTenant($createdTenants, 'offbat');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Lapangan Offline',
        'code' => 'OFF-01',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'allowed_methods' => [
                AttendancePolicy::METHOD_GPS_SELFIE,
                AttendancePolicy::METHOD_BROWSER_REMOTE,
            ],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60],
            'geofence' => [
                'enabled' => true,
                'latitude' => -6.922851,
                'longitude' => 109.126060,
                'radius_meters' => 200,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $staff = attachOfflineMember($tenant, 'Pegawai Lapangan', 'member');

    // Obtain signing secret while online on day 1.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 07:00:00', 'Asia/Jakarta'));
    $tokenResponse = $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("{$baseUrl}/attendance/offline-token")
        ->assertOk();

    $secret = (string) $tokenResponse->json('secret');
    $deviceFp = hash('sha256', 'offline-field-phone');
    $checkInUuid = (string) Str::uuid();
    $checkOutUuid = (string) Str::uuid();

    $checkInRecordedAt = CarbonImmutable::parse('2026-12-01 08:25:00', 'Asia/Jakarta')->toIso8601String();
    $checkOutRecordedAt = CarbonImmutable::parse('2026-12-01 17:05:00', 'Asia/Jakarta')->toIso8601String();

    $checkInSig = OfflineAttendanceSyncService::signPayload(
        secret: $secret,
        clientUuid: $checkInUuid,
        memberId: $staff['member']->id,
        action: 'check_in',
        clientRecordedAt: $checkInRecordedAt,
        latitude: -6.922900,
        longitude: 109.126100,
        deviceFingerprint: $deviceFp,
    );

    $checkOutSig = OfflineAttendanceSyncService::signPayload(
        secret: $secret,
        clientUuid: $checkOutUuid,
        memberId: $staff['member']->id,
        action: 'check_out',
        clientRecordedAt: $checkOutRecordedAt,
        latitude: -6.922920,
        longitude: 109.126120,
        deviceFingerprint: $deviceFp,
    );

    // Minimal valid 1x1 PNG encoded as base64 data URI.
    $samplePngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    // Sync happens 6 hours later when connectivity returns; send check_out before check_in to verify sorting.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 23:00:00', 'Asia/Jakarta'));

    $batchPayload = [
        'items' => [
            [
                'client_uuid' => $checkOutUuid,
                'action' => 'check_out',
                'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                'client_recorded_at' => $checkOutRecordedAt,
                'latitude' => -6.922920,
                'longitude' => 109.126120,
                'device_fingerprint' => $deviceFp,
                'signature' => $checkOutSig,
            ],
            [
                'client_uuid' => $checkInUuid,
                'action' => 'check_in',
                'method' => AttendancePolicy::METHOD_GPS_SELFIE,
                'client_recorded_at' => $checkInRecordedAt,
                'latitude' => -6.922900,
                'longitude' => 109.126100,
                'device_fingerprint' => $deviceFp,
                'device_label' => 'Chrome di Android',
                'photo_base64' => $samplePngBase64,
                'liveness_meta' => [
                    'passed' => true,
                    'confidence' => 0.93,
                    'challenges' => ['blink', 'turn_left'],
                    'duration_ms' => 1700,
                ],
                'signature' => $checkInSig,
            ],
        ],
    ];

    $syncResponse = $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/offline-sync", $batchPayload)
        ->assertOk();

    expect($syncResponse->json('summary'))->toBe([
        'total' => 2,
        'synced' => 2,
        'duplicate' => 0,
        'rejected' => 0,
    ]);

    tenancy()->initialize($tenant);
    $attendance = Attendance::query()->where('client_uuid', $checkInUuid)->firstOrFail();

    expect($attendance->is_offline_sync)->toBeTrue()
        ->and($attendance->status)->toBe(Attendance::STATUS_LATE)
        ->and($attendance->late_minutes)->toBe(25)
        ->and($attendance->worked_minutes)->toBe(460) // 08:25-17:05 = 520m - 60m break
        ->and($attendance->offline_payload_signature)->toBe($checkInSig)
        ->and($attendance->client_recorded_at?->toIso8601String())->toBe($checkInRecordedAt)
        ->and($attendance->check_in_photo_path)->not->toBeNull()
        ->and(Storage::disk('local')->exists((string) $attendance->check_in_photo_path))->toBeTrue()
        ->and($attendance->integrity_flags['offline_sync']['check_out_client_uuid'] ?? null)->toBe($checkOutUuid)
        ->and($staff['member']->fresh()?->device_fingerprint)->toBe($deviceFp);
    tenancy()->end();

    // Re-submitting the exact same batch is idempotent and returns duplicate without errors.
    $retryResponse = $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/offline-sync", $batchPayload)
        ->assertOk();

    expect($retryResponse->json('summary'))->toBe([
        'total' => 2,
        'synced' => 0,
        'duplicate' => 2,
        'rejected' => 0,
    ]);

    tenancy()->initialize($tenant);
    expect(Attendance::query()->where('member_id', $staff['member']->id)->count())->toBe(1);
    tenancy()->end();
});

it('rejects tampered timestamps or coordinates, cross-user signatures, expired offline payloads, and future clock skew', function () use (&$createdTenants): void {
    $tenant = createOfflineTenant($createdTenants, 'offsec');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Remote',
        'code' => 'OFF-SEC',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
            'working_days' => [1, 2, 3, 4, 5, 6, 7],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'fixed' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $staff = attachOfflineMember($tenant, 'Pegawai Uji', 'member');
    $otherStaff = attachOfflineMember($tenant, 'Pegawai Lain', 'member');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Jakarta'));

    $staffSecret = (string) $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("{$baseUrl}/attendance/offline-token")
        ->json('secret');

    $otherSecret = (string) $this->actingAs($otherStaff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("{$baseUrl}/attendance/offline-token")
        ->json('secret');

    $validTime = CarbonImmutable::parse('2026-12-05 07:55:00', 'Asia/Jakarta')->toIso8601String();
    $tamperedTimeUuid = (string) Str::uuid();
    $tamperedCoordUuid = (string) Str::uuid();
    $crossUserUuid = (string) Str::uuid();
    $expiredUuid = (string) Str::uuid();
    $futureUuid = (string) Str::uuid();

    // 1. Signed for 08:30, tampered to 07:55.
    $sigTamperedTime = OfflineAttendanceSyncService::signPayload(
        secret: $staffSecret,
        clientUuid: $tamperedTimeUuid,
        memberId: $staff['member']->id,
        action: 'check_in',
        clientRecordedAt: CarbonImmutable::parse('2026-12-05 08:30:00', 'Asia/Jakarta')->toIso8601String(),
        latitude: -6.922851,
        longitude: 109.126060,
        deviceFingerprint: 'fp-1',
    );

    // 2. Signed for -6.922851, tampered to -6.200000.
    $sigTamperedCoord = OfflineAttendanceSyncService::signPayload(
        secret: $staffSecret,
        clientUuid: $tamperedCoordUuid,
        memberId: $staff['member']->id,
        action: 'check_in',
        clientRecordedAt: $validTime,
        latitude: -6.922851,
        longitude: 109.126060,
        deviceFingerprint: 'fp-1',
    );

    // 3. Signed using other user's secret.
    $sigCrossUser = OfflineAttendanceSyncService::signPayload(
        secret: $otherSecret,
        clientUuid: $crossUserUuid,
        memberId: $staff['member']->id,
        action: 'check_in',
        clientRecordedAt: $validTime,
        latitude: null,
        longitude: null,
        deviceFingerprint: 'fp-1',
    );

    // 4. Valid signature, but recorded 73 hours ago (> 72h limit).
    $expiredTime = CarbonImmutable::parse('2026-12-02 09:00:00', 'Asia/Jakarta')->toIso8601String();
    $sigExpired = OfflineAttendanceSyncService::signPayload(
        secret: $staffSecret,
        clientUuid: $expiredUuid,
        memberId: $staff['member']->id,
        action: 'check_in',
        clientRecordedAt: $expiredTime,
        latitude: null,
        longitude: null,
        deviceFingerprint: 'fp-1',
    );

    // 5. Valid signature, but recorded 10 minutes in the future (> 5m clock skew limit).
    $futureTime = CarbonImmutable::parse('2026-12-05 10:10:00', 'Asia/Jakarta')->toIso8601String();
    $sigFuture = OfflineAttendanceSyncService::signPayload(
        secret: $staffSecret,
        clientUuid: $futureUuid,
        memberId: $staff['member']->id,
        action: 'check_in',
        clientRecordedAt: $futureTime,
        latitude: null,
        longitude: null,
        deviceFingerprint: 'fp-1',
    );

    $response = $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/offline-sync", [
            'items' => [
                [
                    'client_uuid' => $tamperedTimeUuid,
                    'action' => 'check_in',
                    'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                    'client_recorded_at' => $validTime,
                    'latitude' => -6.922851,
                    'longitude' => 109.126060,
                    'device_fingerprint' => 'fp-1',
                    'signature' => $sigTamperedTime,
                ],
                [
                    'client_uuid' => $tamperedCoordUuid,
                    'action' => 'check_in',
                    'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                    'client_recorded_at' => $validTime,
                    'latitude' => -6.200000,
                    'longitude' => 109.126060,
                    'device_fingerprint' => 'fp-1',
                    'signature' => $sigTamperedCoord,
                ],
                [
                    'client_uuid' => $crossUserUuid,
                    'action' => 'check_in',
                    'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                    'client_recorded_at' => $validTime,
                    'device_fingerprint' => 'fp-1',
                    'signature' => $sigCrossUser,
                ],
                [
                    'client_uuid' => $expiredUuid,
                    'action' => 'check_in',
                    'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                    'client_recorded_at' => $expiredTime,
                    'device_fingerprint' => 'fp-1',
                    'signature' => $sigExpired,
                ],
                [
                    'client_uuid' => $futureUuid,
                    'action' => 'check_in',
                    'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                    'client_recorded_at' => $futureTime,
                    'device_fingerprint' => 'fp-1',
                    'signature' => $sigFuture,
                ],
            ],
        ])
        ->assertOk();

    expect($response->json('summary'))->toBe([
        'total' => 5,
        'synced' => 0,
        'duplicate' => 0,
        'rejected' => 5,
    ]);

    $resultsByUuid = collect($response->json('results'))->keyBy('client_uuid');

    expect($resultsByUuid->get($tamperedTimeUuid)['errors'] ?? [])->toHaveKey('signature')
        ->and($resultsByUuid->get($tamperedCoordUuid)['errors'] ?? [])->toHaveKey('signature')
        ->and($resultsByUuid->get($crossUserUuid)['errors'] ?? [])->toHaveKey('signature')
        ->and($resultsByUuid->get($expiredUuid)['errors'] ?? [])->toHaveKey('client_recorded_at')
        ->and($resultsByUuid->get($futureUuid)['errors'] ?? [])->toHaveKey('client_recorded_at');

    tenancy()->initialize($tenant);
    expect(Attendance::query()->where('member_id', $staff['member']->id)->count())->toBe(0);
    tenancy()->end();
});
