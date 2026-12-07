<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

function createAdminOpsTenant(array &$createdTenants, string $slugPrefix = 'admops'): Tenant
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
function attachAdminOpsMember(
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
            ['group' => 'Administrasi'],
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

it('enforces device.reset permission, revokes active device binding, records audit trail, and permits rebinding', function () use (&$createdTenants): void {
    $tenant = createAdminOpsTenant($createdTenants, 'devrst');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Default',
        'code' => 'RST-01',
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

    $staff = attachAdminOpsMember($tenant, 'Pegawai Ganti HP', 'member');
    $deviceResetter = attachAdminOpsMember($tenant, 'Admin Perangkat', null, ['device.reset']);

    // Central domain rejects tenant-only reset-device route with 404.
    $this->actingAs($deviceResetter['user'])
        ->post("http://presentify.test/organization/members/{$staff['member']->id}/reset-device", [
            'reason' => 'Ganti HP',
        ])
        ->assertNotFound();

    // Staff without device.reset receives 403 Forbidden.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/organization/members/{$staff['member']->id}/reset-device", [
            'reason' => 'Self reset tidak diizinkan',
        ])
        ->assertForbidden();

    // Resetting a member with no bound device returns 422.
    $this->actingAs($deviceResetter['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/organization/members/{$staff['member']->id}/reset-device", [
            'reason' => 'Belum terikat',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['device']);

    // Bind Device A via check-in.
    $deviceA = hash('sha256', 'device-a');
    $deviceB = hash('sha256', 'device-b');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:55:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $deviceA,
            'device_label' => 'Chrome di Android',
        ])
        ->assertCreated();

    // Attempt Device B before reset is rejected.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $deviceB,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['device_fingerprint']);

    // Validation requires reason when resetting device.
    $this->actingAs($deviceResetter['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/organization/members/{$staff['member']->id}/reset-device", [
            'reason' => '',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reason']);

    // Authorized admin resets device binding with valid reason.
    $this->actingAs($deviceResetter['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/organization/members/{$staff['member']->id}/reset-device", [
            'reason' => 'Pegawai mengganti ponsel kerja baru',
        ])
        ->assertRedirect("{$baseUrl}/organization/members");

    tenancy()->initialize($tenant);
    $freshStaff = $staff['member']->fresh();
    $revokedDevice = MemberDevice::query()->where('member_id', $staff['member']->id)->firstOrFail();
    $resetAudit = AuditTrail::query()
        ->where('auditable_type', Member::class)
        ->where('auditable_id', (string) $staff['member']->id)
        ->where('action', AuditTrail::ACTION_UPDATED)
        ->latest('id')
        ->firstOrFail();

    expect($freshStaff?->device_fingerprint)->toBeNull()
        ->and($revokedDevice->revoked_at)->not->toBeNull()
        ->and($revokedDevice->revoked_by_member_id)->toBe($deviceResetter['member']->id)
        ->and($revokedDevice->revoke_reason)->toBe('Pegawai mengganti ponsel kerja baru')
        ->and($resetAudit->before_json['device_fingerprint'] ?? null)->toBe('[REDACTED]')
        ->and($resetAudit->after_json['device_bound'] ?? null)->toBeFalse()
        ->and($resetAudit->after_json['revoked_device_count'] ?? 0)->toBe(1)
        ->and($resetAudit->metadata_json['event'] ?? null)->toBe('device_reset');
    tenancy()->end();

    // Staff can now check out using new Device B and auto-bind Device B cleanly.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 17:00:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $deviceB,
            'device_label' => 'Safari di iPhone',
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect($staff['member']->fresh()?->device_fingerprint)->toBe($deviceB)
        ->and(MemberDevice::query()->where('member_id', $staff['member']->id)->active()->first()?->device_label)->toBe('Safari di iPhone')
        ->and(MemberDevice::query()->where('member_id', $staff['member']->id)->count())->toBe(2);
    tenancy()->end();
});

it('enforces attendance.override permission, corrects attendance metrics with mandatory reason, and logs before/after audit trail', function () use (&$createdTenants): void {
    $tenant = createAdminOpsTenant($createdTenants, 'attovr');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Reguler',
        'code' => 'OVR-01',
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

    $staff = attachAdminOpsMember($tenant, 'Pegawai Koreksi', 'member');
    $overrider = attachAdminOpsMember($tenant, 'Supervisor Presensi', null, ['attendance.override']);

    // Check-in late at 08:40 WIB (40 min late).
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:40:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertCreated();

    tenancy()->initialize($tenant);
    $attendance = Attendance::query()->where('member_id', $staff['member']->id)->firstOrFail();
    expect($attendance->status)->toBe(Attendance::STATUS_LATE)
        ->and($attendance->late_minutes)->toBe(40);
    tenancy()->end();

    // Central domain rejects with 404.
    $this->actingAs($overrider['user'])
        ->post('http://presentify.test/attendance/override', [
            'attendance_id' => $attendance->id,
            'status' => Attendance::STATUS_PRESENT,
            'reason' => 'Dispensasi macet',
        ])
        ->assertNotFound();

    // Regular member without attendance.override receives 403 Forbidden.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/override", [
            'attendance_id' => $attendance->id,
            'status' => Attendance::STATUS_PRESENT,
            'reason' => 'Mencoba ubah sendiri',
        ])
        ->assertForbidden();

    // Missing reason fails validation (422).
    $this->actingAs($overrider['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/override", [
            'attendance_id' => $attendance->id,
            'status' => Attendance::STATUS_PRESENT,
            'reason' => '',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reason']);

    // Check-out earlier than check-in fails validation (422).
    $this->actingAs($overrider['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/override", [
            'attendance_id' => $attendance->id,
            'status' => Attendance::STATUS_PRESENT,
            'check_in_time' => '09:00',
            'check_out_time' => '08:00',
            'reason' => 'Kesalahan input jam pulang',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_out_time']);

    // Valid override on existing record updates timestamps, recalculates worked minutes, clears late minutes, and logs before/after audit.
    $this->actingAs($overrider['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->from("{$baseUrl}/attendance/reports")
        ->post("{$baseUrl}/attendance/override", [
            'attendance_id' => $attendance->id,
            'status' => Attendance::STATUS_PRESENT,
            'check_in_time' => '07:50',
            'check_out_time' => '17:00',
            'notes' => 'Kiosk lobi error saat masuk pagi',
            'reason' => 'Pegawai sudah hadir tepat waktu namun kiosk gagal scan',
        ])
        ->assertRedirect("{$baseUrl}/attendance/reports");

    tenancy()->initialize($tenant);
    $updated = $attendance->fresh();
    $overrideAudit = AuditTrail::query()
        ->where('auditable_type', Attendance::class)
        ->where('auditable_id', (string) $attendance->id)
        ->where('action', AuditTrail::ACTION_UPDATED)
        ->latest('id')
        ->firstOrFail();

    expect($updated?->status)->toBe(Attendance::STATUS_PRESENT)
        ->and($updated?->late_minutes)->toBe(0)
        ->and($updated?->worked_minutes)->toBe(490) // 07:50-17:00 = 550m gross - 60m break
        ->and($updated?->integrity_flags['override']['reason'] ?? null)->toBe('Pegawai sudah hadir tepat waktu namun kiosk gagal scan')
        ->and($overrideAudit->before_json['status'] ?? null)->toBe(Attendance::STATUS_LATE)
        ->and($overrideAudit->before_json['late_minutes'] ?? null)->toBe(40)
        ->and($overrideAudit->after_json['status'] ?? null)->toBe(Attendance::STATUS_PRESENT)
        ->and($overrideAudit->after_json['late_minutes'] ?? null)->toBe(0)
        ->and($overrideAudit->metadata_json['event'] ?? null)->toBe('attendance_override')
        ->and($overrideAudit->metadata_json['reason'] ?? null)->toBe('Pegawai sudah hadir tepat waktu namun kiosk gagal scan');
    tenancy()->end();

    // Creating a manual override record for another date without existing attendance succeeds.
    $this->actingAs($overrider['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->from("{$baseUrl}/attendance/reports")
        ->post("{$baseUrl}/attendance/override", [
            'member_id' => $staff['member']->id,
            'attendance_date' => '2026-12-01',
            'status' => Attendance::STATUS_LEAVE,
            'reason' => 'Surat tugas kedinasan disetujui tertulis',
        ])
        ->assertRedirect("{$baseUrl}/attendance/reports");

    tenancy()->initialize($tenant);
    $createdManual = Attendance::query()
        ->where('member_id', $staff['member']->id)
        ->whereDate('attendance_date', '2026-12-01')
        ->firstOrFail();

    expect($createdManual->status)->toBe(Attendance::STATUS_LEAVE)
        ->and($createdManual->integrity_flags['override']['reason'] ?? null)->toBe('Surat tugas kedinasan disetujui tertulis');
    tenancy()->end();
});
