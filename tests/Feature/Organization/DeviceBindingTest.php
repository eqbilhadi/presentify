<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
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

function createDeviceBindingTenant(array &$createdTenants, string $slugPrefix = 'devbind'): Tenant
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
 * @return array{user: User, member: Member}
 */
function attachDeviceBindingMember(Tenant $tenant, string $name): array
{
    $user = User::factory()->create(['name' => $name]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);
    $role = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();
    $user->assignRole($role);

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

it('creates org_member_devices table only in tenant db, auto-binds first device, allows same device, and rejects different devices', function () use (&$createdTenants): void {
    expect(Schema::hasTable('org_member_devices'))->toBeFalse();

    $tenant = createDeviceBindingTenant($createdTenants, 'devbnd');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    expect(Schema::hasColumns('org_member_devices', [
        'id',
        'member_id',
        'fingerprint_hash',
        'device_label',
        'user_agent',
        'bound_at',
        'last_seen_at',
        'revoked_at',
        'revoked_by_member_id',
        'revoke_reason',
    ]))->toBeTrue();

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Remote Binding',
        'code' => 'DEV-01',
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

    $staff = attachDeviceBindingMember($tenant, 'Pegawai Terikat');
    $primaryFingerprint = hash('sha256', 'primary-phone-android-001');
    $rogueFingerprint = hash('sha256', 'other-phone-iphone-999');

    // 1. First check-in automatically binds the device to org_members & org_member_devices.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:50:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) Chrome/131.0')
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $primaryFingerprint,
            'device_label' => 'Chrome di Android',
        ])
        ->assertCreated();

    tenancy()->initialize($tenant);
    $freshMember = $staff['member']->fresh();
    $boundDevice = MemberDevice::query()->where('member_id', $staff['member']->id)->active()->firstOrFail();
    $bindAudit = AuditTrail::query()
        ->where('auditable_type', MemberDevice::class)
        ->where('auditable_id', (string) $boundDevice->id)
        ->firstOrFail();

    expect($freshMember?->device_fingerprint)->toBe($primaryFingerprint)
        ->and($boundDevice->fingerprint_hash)->toBe($primaryFingerprint)
        ->and($boundDevice->device_label)->toBe('Chrome di Android')
        ->and($boundDevice->user_agent)->toContain('Android 14')
        ->and($boundDevice->bound_at)->not->toBeNull()
        ->and($boundDevice->last_seen_at)->not->toBeNull()
        ->and($bindAudit->metadata_json['event'] ?? null)->toBe('device_auto_bound');
    tenancy()->end();

    // 2. Different device is rejected (422) on check-out without touching attendance.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 17:00:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $rogueFingerprint,
            'device_label' => 'Safari di iPhone',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['device_fingerprint']);

    // 3. Omitting device_fingerprint after binding is also rejected (no bypass by stripping field).
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['device_fingerprint']);

    // 4. Same bound device succeeds on check-out and updates last_seen_at.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 17:05:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $primaryFingerprint,
        ])
        ->assertOk();

    // 5. Next-day check-in from a different device is still rejected, while primary device succeeds.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 07:55:00', 'Asia/Jakarta'));
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $rogueFingerprint,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['device_fingerprint']);

    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => $primaryFingerprint,
        ])
        ->assertCreated();

    tenancy()->initialize($tenant);
    $devicesCount = MemberDevice::query()->where('member_id', $staff['member']->id)->count();
    $latestDevice = MemberDevice::query()->where('member_id', $staff['member']->id)->active()->firstOrFail();
    $dayTwoAttendance = Attendance::query()
        ->where('member_id', $staff['member']->id)
        ->whereDate('attendance_date', '2026-12-03')
        ->firstOrFail();

    expect($devicesCount)->toBe(1)
        ->and($latestDevice->last_seen_at?->toDateTimeString())->toBe('2026-12-03 07:55:00')
        ->and($dayTwoAttendance->device_fingerprint)->toBe($primaryFingerprint);
    tenancy()->end();
});
