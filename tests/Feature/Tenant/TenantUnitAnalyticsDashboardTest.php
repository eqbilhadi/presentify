<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\OvertimeRequest;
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
function createTenantForUnitAnalytics(array &$createdTenants, string $prefix = 'tunit'): Tenant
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
function createMemberForUnitAnalytics(string $name, ?int $unitId, string $roleName, string $nip): array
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

it('enforces tenant domain isolation and dashboard.unit-analytics.view permission', function () use (&$createdTenants): void {
    $tenant = createTenantForUnitAnalytics($createdTenants, 'tuperm');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $centralHost = "http://{$baseDomain}";
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";

    $this->get("{$tenantHost}/dashboard/unit-analytics")->assertRedirect();

    $centralUser = User::factory()->create();
    $this->actingAs($centralUser)
        ->get("{$centralHost}/dashboard/unit-analytics")
        ->assertNotFound();

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Umum', 'code' => 'UMM', 'is_active' => true]);
        [$memberUser] = createMemberForUnitAnalytics('Member', $unit->id, 'member', 'PGW-01');
        [$kioskUser] = createMemberForUnitAnalytics('Kiosk', null, 'kiosk', 'KSK-01');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->actingAs($memberUser)->get("{$tenantHost}/dashboard/unit-analytics")->assertForbidden();
    $this->actingAs($kioskUser)->get("{$tenantHost}/dashboard/unit-analytics")->assertForbidden();
});

it('aggregates unit hierarchy discipline, approved overtime hours, policy coverage, and month filtering', function () use (&$createdTenants): void {
    $tenant = createTenantForUnitAnalytics($createdTenants, 'tuagg');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";
    $targetMonth = '2026-11';

    tenancy()->initialize($tenant);
    try {
        AttendancePolicy::query()->create([
            'name' => 'Kebijakan Standar',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $unitParent = Unit::query()->create(['name' => 'Direktorat Operasi', 'code' => 'OPS', 'is_active' => true]);
        $unitChild = Unit::query()->create(['name' => 'Sub Lapangan', 'code' => 'LPG', 'parent_id' => $unitParent->id, 'is_active' => true]);
        $unitOther = Unit::query()->create(['name' => 'Divisi Keuangan', 'code' => 'FIN', 'is_active' => true]);

        AttendancePolicy::query()->create([
            'name' => 'Shift Lapangan',
            'unit_id' => $unitChild->id,
            'work_pattern' => AttendancePolicy::PATTERN_SHIFT,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 20,
            'is_default' => false,
            'is_active' => true,
        ]);

        [$adminUser] = createMemberForUnitAnalytics('Admin Analitik', $unitParent->id, 'admin_tenant', 'ADM-01');
        [$verifierUser, $verifierMember] = createMemberForUnitAnalytics('Kepala Operasi', $unitParent->id, 'verifier', 'VRF-01');
        $unitParent->update(['leader_member_id' => $verifierMember->id]);

        [, $childStaff] = createMemberForUnitAnalytics('Staf Lapangan', $unitChild->id, 'member', 'PGW-01');
        [, $otherStaff] = createMemberForUnitAnalytics('Staf Keuangan', $unitOther->id, 'member', 'PGW-02');

        // Sub Lapangan in 2026-11: 1 on_time, 1 late (20m) => attendance 100%, punctuality 50%
        Attendance::query()->create([
            'member_id' => $childStaff->id,
            'unit_id' => $unitChild->id,
            'attendance_date' => '2026-11-10',
            'work_pattern' => AttendancePolicy::PATTERN_SHIFT,
            'check_in_at' => CarbonImmutable::parse('2026-11-10 07:50:00', 'Asia/Jakarta'),
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 480,
            'is_offline_sync' => false,
        ]);

        Attendance::query()->create([
            'member_id' => $childStaff->id,
            'unit_id' => $unitChild->id,
            'attendance_date' => '2026-11-11',
            'work_pattern' => AttendancePolicy::PATTERN_SHIFT,
            'check_in_at' => CarbonImmutable::parse('2026-11-11 08:20:00', 'Asia/Jakarta'),
            'status' => Attendance::STATUS_LATE,
            'late_minutes' => 20,
            'early_leave_minutes' => 0,
            'worked_minutes' => 460,
            'is_offline_sync' => false,
        ]);

        // Divisi Keuangan in 2026-11: 1 absent => attendance 0%
        Attendance::query()->create([
            'member_id' => $otherStaff->id,
            'unit_id' => $unitOther->id,
            'attendance_date' => '2026-11-10',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'status' => Attendance::STATUS_ABSENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        // Approved overtime: 180 minutes (3.0 hours) for Sub Lapangan
        OvertimeRequest::query()->create([
            'member_id' => $childStaff->id,
            'unit_id' => $unitChild->id,
            'overtime_date' => '2026-11-12',
            'start_time' => '17:00:00',
            'end_time' => '20:00:00',
            'duration_minutes' => 180,
            'approved_minutes' => 180,
            'overtime_type' => OvertimeRequest::TYPE_WORKDAY,
            'reason' => 'Perawatan lapangan',
            'status' => OvertimeRequest::STATUS_APPROVED,
            'current_step' => 1,
        ]);

        // Pending overtime should NOT be counted
        OvertimeRequest::query()->create([
            'member_id' => $otherStaff->id,
            'unit_id' => $unitOther->id,
            'overtime_date' => '2026-11-13',
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'duration_minutes' => 120,
            'overtime_type' => OvertimeRequest::TYPE_WORKDAY,
            'reason' => 'Draft belum disetujui',
            'status' => OvertimeRequest::STATUS_PENDING,
            'current_step' => 1,
        ]);

        $parentId = $unitParent->id;
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // Admin sees all 3 units (2 checked-in + 1 absent => 66.7% attendance, 50% punctuality)
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/unit-analytics?month={$targetMonth}&months=3")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/dashboards/unit-analytics')
            ->where('scope', 'all')
            ->where('selected_month', $targetMonth)
            ->where('months_window', 3)
            ->where('metrics.attendance_rate', 66.7)
            ->where('metrics.punctuality_rate', 50)
            ->where('metrics.avg_late_minutes', 20)
            ->where('metrics.approved_overtime_hours', 3)
            ->where('metrics.approved_overtime_requests_count', 1)
            ->where('metrics.active_policies_count', 2)
            ->where('metrics.scoped_units_count', 3)
            ->has('monthly_trend_series', 3)
            ->has('unit_overtime_series', 1)
            ->where('unit_overtime_series.0.unit_name', 'Sub Lapangan')
            ->where('unit_overtime_series.0.overtime_hours', 3)
            ->has('unit_summary_table', 3)
        );

    // Admin filtering by parent unit subtree includes Direktorat Operasi + Sub Lapangan only (2 units, 100% attendance)
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/unit-analytics?month={$targetMonth}&unit_id={$parentId}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected_unit_id', $parentId)
            ->where('metrics.scoped_units_count', 2)
            ->where('metrics.attendance_rate', 100)
            ->has('unit_summary_table', 2)
        );

    // Verifier is strictly scoped to Direktorat Operasi + Sub Lapangan (excludes Divisi Keuangan)
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->get("{$tenantHost}/dashboard/unit-analytics?month={$targetMonth}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('scope', 'unit')
            ->where('metrics.scoped_units_count', 2)
            ->where('metrics.attendance_rate', 100)
            ->has('unit_summary_table', 2)
        );
});
