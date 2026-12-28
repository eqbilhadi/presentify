<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Delegation;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach ($createdTenants as $tenant) {
        if (Tenant::query()->where('id', $tenant->id)->exists()) {
            File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
            $tenant->delete();
        }
    }

    $createdTenants = [];
});

/**
 * @param  array<int, Tenant>  $createdTenants
 */
function createTenantForDailyDashboard(array &$createdTenants, string $prefix = 'tdaily'): Tenant
{
    $slug = $prefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

/**
 * @return array{0: User, 1: Member}
 */
function createMemberWithUser(string $name, ?int $unitId, string $roleName, string $nip): array
{
    $user = User::factory()->create(['name' => $name]);
    $user->assignRole($roleName);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'name' => $name,
        'nip' => $nip,
        'position' => 'Staf',
        'unit_id' => $unitId,
        'status' => 'active',
        'is_active' => true,
    ]);

    return [$user, $member];
}

it('aggregates full tenant daily attendance metrics, hourly distribution, feed, and not checked in list for admin_tenant', function () use (&$createdTenants): void {
    $tenant = createTenantForDailyDashboard($createdTenants, 'tadmin');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";
    $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();

    tenancy()->initialize($tenant);
    try {
        AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $unitOps = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);
        $unitFin = Unit::query()->create(['name' => 'Keuangan', 'code' => 'FIN', 'is_active' => true]);

        [$adminUser] = createMemberWithUser('Admin Utama', $unitOps->id, 'admin_tenant', 'ADM-001');
        [, $memberOnTime] = createMemberWithUser('Budi Tepat', $unitOps->id, 'member', 'PGW-001');
        [, $memberLate] = createMemberWithUser('Sari Telat', $unitOps->id, 'member', 'PGW-002');
        [, $memberLeave] = createMemberWithUser('Dina Cuti', $unitFin->id, 'member', 'PGW-003');
        createMemberWithUser('Rina Belum', $unitFin->id, 'member', 'PGW-004');

        Attendance::query()->create([
            'member_id' => $memberOnTime->id,
            'unit_id' => $unitOps->id,
            'attendance_date' => $today,
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse("{$today} 07:45:00", 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        Attendance::query()->create([
            'member_id' => $memberLate->id,
            'unit_id' => $unitOps->id,
            'attendance_date' => $today,
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse("{$today} 08:25:00", 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_QR_KIOSK,
            'status' => Attendance::STATUS_LATE,
            'late_minutes' => 25,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => true,
        ]);

        LeaveRequest::query()->create([
            'member_id' => $memberLeave->id,
            'unit_id' => $unitFin->id,
            'request_type' => LeaveRequest::TYPE_LEAVE,
            'start_date' => $today,
            'end_date' => $today,
            'total_days' => 1,
            'reason' => 'Keperluan keluarga',
            'status' => LeaveRequest::STATUS_APPROVED,
            'current_step' => 1,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/dashboard?date={$today}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('has_access', true)
            ->where('scope', 'all')
            ->where('selected_date', $today)
            ->where('metrics.total_members', 5)
            ->where('metrics.present_count', 2)
            ->where('metrics.on_time_count', 1)
            ->where('metrics.late_count', 1)
            ->where('metrics.leave_count', 1)
            ->where('metrics.not_checked_in_count', 2)
            ->where('metrics.avg_late_minutes', 25)
            ->where('metrics.attendance_rate', 50)
            ->has('live_feed', 2)
            ->where('live_feed.0.member_name', 'Sari Telat')
            ->where('live_feed.0.is_offline_sync', true)
            ->where('live_feed.1.member_name', 'Budi Tepat')
            ->where('not_checked_in_total', 2)
        );
});

it('scopes verifier daily dashboard to led unit descendants and active delegations without leaking sibling units', function () use (&$createdTenants): void {
    $tenant = createTenantForDailyDashboard($createdTenants, 'tverifier');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";
    $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();

    tenancy()->initialize($tenant);
    try {
        AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $unitParent = Unit::query()->create(['name' => 'Divisi TI', 'code' => 'TI', 'is_active' => true]);
        $unitChild = Unit::query()->create(['name' => 'Sub Backend', 'code' => 'BE', 'parent_id' => $unitParent->id, 'is_active' => true]);
        $unitDelegated = Unit::query()->create(['name' => 'Divisi Humas', 'code' => 'HMS', 'is_active' => true]);
        $unitOther = Unit::query()->create(['name' => 'Divisi Hukum', 'code' => 'HKM', 'is_active' => true]);

        [$verifierUser, $verifierMember] = createMemberWithUser('Verifikator TI', $unitParent->id, 'verifier', 'VRF-001');
        $unitParent->update(['leader_member_id' => $verifierMember->id]);

        [, $delegatorMember] = createMemberWithUser('Kepala Humas', $unitDelegated->id, 'verifier', 'VRF-002');
        [, $childMember] = createMemberWithUser('Anggota Backend', $unitChild->id, 'member', 'PGW-101');
        [, $otherMember] = createMemberWithUser('Anggota Hukum', $unitOther->id, 'member', 'PGW-999');

        Delegation::query()->create([
            'from_member_id' => $delegatorMember->id,
            'to_member_id' => $verifierMember->id,
            'unit_id' => $unitDelegated->id,
            'starts_at' => CarbonImmutable::now('Asia/Jakarta')->subHour(),
            'ends_at' => CarbonImmutable::now('Asia/Jakarta')->addDay(),
            'is_active' => true,
        ]);

        Attendance::query()->create([
            'member_id' => $childMember->id,
            'unit_id' => $unitChild->id,
            'attendance_date' => $today,
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse("{$today} 07:50:00", 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_WIFI_IP,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        Attendance::query()->create([
            'member_id' => $otherMember->id,
            'unit_id' => $unitOther->id,
            'attendance_date' => $today,
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse("{$today} 07:40:00", 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_WIFI_IP,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->get("{$host}/dashboard?date={$today}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('has_access', true)
            ->where('scope', 'unit')
            ->where('metrics.total_members', 3)
            ->where('metrics.present_count', 1)
            ->where('metrics.not_checked_in_count', 2)
            ->has('live_feed', 1)
            ->where('live_feed.0.member_name', 'Anggota Backend')
        );
});

it('scopes member daily dashboard strictly to personal summary and history without org feed', function () use (&$createdTenants): void {
    $tenant = createTenantForDailyDashboard($createdTenants, 'tmember');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";
    $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();

    tenancy()->initialize($tenant);
    try {
        AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $unit = Unit::query()->create(['name' => 'Pemasaran', 'code' => 'MKT', 'is_active' => true]);
        [$memberUser, $selfMember] = createMemberWithUser('Pegawai Sendiri', $unit->id, 'member', 'PGW-201');
        [, $colleagueMember] = createMemberWithUser('Rekan Lain', $unit->id, 'member', 'PGW-202');

        Attendance::query()->create([
            'member_id' => $selfMember->id,
            'unit_id' => $unit->id,
            'attendance_date' => $today,
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse("{$today} 08:10:00", 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_LATE,
            'late_minutes' => 10,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        Attendance::query()->create([
            'member_id' => $colleagueMember->id,
            'unit_id' => $unit->id,
            'attendance_date' => $today,
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse("{$today} 07:35:00", 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($memberUser)
        ->get("{$host}/dashboard?date={$today}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('has_access', true)
            ->where('scope', 'self')
            ->where('personal_today.member_name', 'Pegawai Sendiri')
            ->where('personal_today.status', 'late')
            ->where('personal_today.late_minutes', 10)
            ->has('personal_recent', 1)
            ->has('live_feed', 0)
            ->has('not_checked_in', 0)
        );
});

it('denies attendance payload when user lacks dashboard.daily.view permission', function () use (&$createdTenants): void {
    $tenant = createTenantForDailyDashboard($createdTenants, 'tkiosk');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    tenancy()->initialize($tenant);
    try {
        [$kioskUser] = createMemberWithUser('Akun Kiosk', null, 'kiosk', 'KSK-001');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($kioskUser)
        ->get("{$host}/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('has_access', false)
            ->where('scope', 'none')
            ->where('metrics', null)
            ->has('live_feed', 0)
            ->has('not_checked_in', 0)
        );
});
