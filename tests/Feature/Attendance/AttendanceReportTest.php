<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants) {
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

function createAttendanceReportTenant(array &$createdTenants, string $slugPrefix = 'attrep'): Tenant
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
function attachReportMember(Tenant $tenant, string $name, string $roleName, ?Unit $unit = null, ?string $nip = null): array
{
    $user = User::factory()->create(['name' => $name]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);

    $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->firstOrFail();
    $user->assignRole($role);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'name' => $name,
        'nip' => $nip,
        'position' => ucfirst($roleName),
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

it('creates att_attendances in tenant db only, isolates routes, and enforces report permissions', function () use (&$createdTenants) {
    expect(Schema::hasTable('att_attendances'))->toBeFalse();

    $tenant = createAttendanceReportTenant($createdTenants, 'repperm');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    expect(Schema::hasTable('att_attendances'))->toBeTrue();
    tenancy()->end();

    $staff = attachReportMember($tenant, 'Staf Biasa', 'member');
    $verifier = attachReportMember($tenant, 'Verifikator Laporan', 'verifier');

    // Central domain must reject tenant report routes.
    $this->actingAs($verifier['user'])
        ->get('http://presentify.test/attendance/reports')
        ->assertNotFound();

    $this->actingAs($verifier['user'])
        ->get('http://presentify.test/attendance/reports/export?format=csv')
        ->assertNotFound();

    // Member lacks attendance_reports.view and attendance_reports.export.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/reports")
        ->assertForbidden();

    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/reports/export?format=csv")
        ->assertForbidden();

    // Verifier can view the reports workspace.
    $this->actingAs($verifier['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/reports")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/reports/index')
            ->where('summary.total_records', 0)
        );
});

it('aggregates attendance metrics, filters hierarchically by unit, and exports custom CSV & PDF reports', function () use (&$createdTenants) {
    $tenant = createAttendanceReportTenant($createdTenants, 'repexp');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    $parentUnit = Unit::query()->create(['name' => 'Bidang Operasional', 'code' => 'OPS', 'is_active' => true]);
    $childUnit = Unit::query()->create(['name' => 'Seksi Lapangan', 'code' => 'LAP', 'parent_id' => $parentUnit->id, 'is_active' => true]);
    $otherUnit = Unit::query()->create(['name' => 'Bidang Keuangan', 'code' => 'KEU', 'is_active' => true]);

    $policy = AttendancePolicy::query()->create([
        'name' => 'Kebijakan Reguler',
        'code' => 'REG-01',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => ['working_days' => [1, 2, 3, 4, 5]],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $admin = attachReportMember($tenant, 'Admin Pelaporan', 'admin_tenant', $parentUnit, '19880101');
    $fieldStaff = attachReportMember($tenant, 'Andi Lapangan', 'member', $childUnit, '19920202');
    $financeStaff = attachReportMember($tenant, 'Budi Keuangan', 'member', $otherUnit, '19940303');

    tenancy()->initialize($tenant);
    Attendance::query()->create([
        'member_id' => $fieldStaff['member']->id,
        'unit_id' => $childUnit->id,
        'policy_id' => $policy->id,
        'attendance_date' => '2026-11-28',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'check_in_at' => '2026-11-28 07:55:00',
        'check_out_at' => '2026-11-28 16:30:00',
        'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
        'status' => Attendance::STATUS_PRESENT,
        'late_minutes' => 0,
        'worked_minutes' => 515,
    ]);

    Attendance::query()->create([
        'member_id' => $fieldStaff['member']->id,
        'unit_id' => $childUnit->id,
        'policy_id' => $policy->id,
        'attendance_date' => '2026-11-29',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'check_in_at' => '2026-11-29 08:25:00',
        'check_out_at' => '2026-11-29 16:30:00',
        'check_in_method' => AttendancePolicy::METHOD_QR_KIOSK,
        'status' => Attendance::STATUS_LATE,
        'late_minutes' => 25,
        'worked_minutes' => 485,
        'notes' => 'Macet di jalan protokol',
    ]);

    Attendance::query()->create([
        'member_id' => $financeStaff['member']->id,
        'unit_id' => $otherUnit->id,
        'policy_id' => $policy->id,
        'attendance_date' => '2026-11-29',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'check_in_at' => '2026-11-29 07:45:00',
        'check_out_at' => '2026-11-29 16:30:00',
        'check_in_method' => AttendancePolicy::METHOD_WIFI_IP,
        'status' => Attendance::STATUS_PRESENT,
        'late_minutes' => 0,
        'worked_minutes' => 525,
    ]);
    tenancy()->end();

    // Hierarchical unit filter on parent unit ($parentUnit) must include $childUnit (2 records) and exclude $otherUnit.
    $this->actingAs($admin['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/reports?unit_id={$parentUnit->id}&date_from=2026-11-28&date_to=2026-11-30")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/reports/index')
            ->has('records', 2)
            ->where('summary.total_records', 2)
            ->where('summary.present_count', 1)
            ->where('summary.late_count', 1)
            ->where('summary.total_late_minutes', 25)
            ->where('summary.on_time_rate', 50)
            ->has('unitBreakdown', 1)
            ->where('unitBreakdown.0.unit_name', 'Seksi Lapangan')
        );

    // Custom CSV export with selected columns.
    $csvResponse = $this->actingAs($admin['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/reports/export?format=csv&unit_id={$parentUnit->id}&columns[]=member_name&columns[]=status&columns[]=late_minutes");

    $csvResponse->assertOk();
    expect((string) $csvResponse->headers->get('Content-Type'))->toContain('text/csv');

    $csvContent = $csvResponse->streamedContent();
    expect($csvContent)->toContain('"Nama Pegawai",Status,"Telat (Menit)"')
        ->and($csvContent)->toContain('Andi Lapangan')
        ->and($csvContent)->not->toContain('Budi Keuangan');

    // Valid PDF binary export.
    $pdfResponse = $this->actingAs($admin['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/attendance/reports/export?format=pdf&columns[]=attendance_date&columns[]=member_name&columns[]=status");

    $pdfResponse->assertOk();
    expect((string) $pdfResponse->headers->get('Content-Type'))->toBe('application/pdf');

    $pdfBinary = (string) $pdfResponse->getContent();
    expect(str_starts_with($pdfBinary, '%PDF-1.4'))->toBeTrue()
        ->and(str_contains($pdfBinary, '%%EOF'))->toBeTrue();
});
