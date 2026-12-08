<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Menu;
use App\Models\OvertimeRequest;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Attendance\AttendanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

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
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

it('handles full overtime submission, unified approval inbox decision, attendance sync, report display, and cancellation', function () use (&$createdTenants): void {
    $slug = 'ovt'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $approverUser = User::factory()->create();
    $employeeUser = User::factory()->create();

    foreach ([$approverUser, $employeeUser] as $u) {
        TenantUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $u->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);

    $adminRole = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->firstOrFail();
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();
    $approverUser->assignRole($adminRole);
    $employeeUser->assignRole($memberRole);

    $unit = Unit::query()->create([
        'name' => 'Bidang Layanan Data',
        'code' => 'DATA',
        'is_active' => true,
    ]);

    $approverMember = Member::query()->create([
        'global_user_id' => $approverUser->id,
        'unit_id' => $unit->id,
        'nip' => 'APR-OVT',
        'name' => $approverUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);
    $unit->update(['leader_member_id' => $approverMember->id]);

    $employeeMember = Member::query()->create([
        'global_user_id' => $employeeUser->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-OVT',
        'name' => $employeeUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $policy = AttendancePolicy::query()->create([
        'name' => 'Kebijakan Default',
        'code' => 'DEF',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'priority' => 100,
        'is_default' => true,
        'is_active' => true,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'fixed' => [
                'start_time' => '08:00',
                'end_time' => '17:00',
                'break_minutes' => 60,
            ],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
            'geofence' => ['enabled' => false, 'radius_meters' => 100, 'locations' => []],
        ],
    ]);

    Workflow::query()->create([
        'name' => 'Alur Persetujuan Lembur',
        'code' => 'WF-OVERTIME',
        'target_type' => Workflow::TARGET_OVERTIME_REQUEST,
        'priority' => 100,
        'is_default' => true,
        'is_active' => true,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Persetujuan Atasan Unit',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'allow_delegation' => true,
            ],
        ],
    ]);

    // Existing attendance record for 2026-12-08
    $attendance = Attendance::query()->create([
        'member_id' => $employeeMember->id,
        'unit_id' => $unit->id,
        'policy_id' => $policy->id,
        'attendance_date' => '2026-12-08',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'check_in_at' => '2026-12-08 08:00:00',
        'check_out_at' => '2026-12-08 19:30:00',
        'check_in_method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        'status' => Attendance::STATUS_PRESENT,
        'worked_minutes' => 630,
    ]);

    $menu = Menu::query()->where('route_name', 'tenant.overtime-requests.index')->first();
    expect($menu)->not->toBeNull()
        ->and($menu?->label_name)->toBe('Pengajuan Lembur');

    tenancy()->end();

    $baseUrl = "http://{$slug}.presentify.test";

    // 1. Employee submits overtime request (17:00 - 19:30 = 150 minutes)
    $this->actingAs($employeeUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/overtime-requests", [
            'overtime_date' => '2026-12-08',
            'start_time' => '17:00',
            'end_time' => '19:30',
            'overtime_type' => OvertimeRequest::TYPE_WORKDAY,
            'reason' => 'Rekonsiliasi data kependudukan akhir tahun',
        ])
        ->assertRedirect("{$baseUrl}/overtime-requests");

    tenancy()->initialize($tenant);
    $overtime = OvertimeRequest::query()->where('member_id', $employeeMember->id)->firstOrFail();
    $approvalStep = $overtime->approvals()->firstOrFail();
    expect($overtime->duration_minutes)->toBe(150)
        ->and($overtime->status)->toBe(OvertimeRequest::STATUS_PENDING);
    tenancy()->end();

    // 2. Approver sees overtime request in unified /approvals inbox filtered by request_type=overtime
    $this->actingAs($approverUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/approvals?request_type=overtime")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/approvals/index')
            ->has('items', 1)
            ->where('items.0.approvable_kind', 'overtime')
            ->where('items.0.leave_request.request_type', 'overtime'),
        );

    // 3. Approver approves the overtime request
    $this->actingAs($approverUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$approvalStep->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui sesuai kebutuhan operasional.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    // 4. Verify overtime approved, synced to attendance integrity_flags, and surfaced in AttendanceReportService
    tenancy()->initialize($tenant);
    $freshOvertime = $overtime->fresh();
    $freshAttendance = $attendance->fresh();
    expect($freshOvertime?->status)->toBe(OvertimeRequest::STATUS_APPROVED)
        ->and($freshOvertime?->approved_minutes)->toBe(150)
        ->and($freshOvertime?->attendance_id)->toBe($attendance->id)
        ->and($freshAttendance?->integrity_flags['overtime_approval']['approved_minutes'] ?? null)->toBe(150);

    $report = app(AttendanceReportService::class)->getReportWorkspace([
        'columns' => ['attendance_date', 'member_name', 'overtime_minutes'],
    ]);
    expect($report['records'][0]['overtime_minutes'] ?? null)->toBe(150);
    tenancy()->end();

    // 5. Employee submits a second overtime request and cancels it while pending
    $this->actingAs($employeeUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/overtime-requests", [
            'overtime_date' => '2026-12-09',
            'start_time' => '18:00',
            'end_time' => '20:00',
            'overtime_type' => OvertimeRequest::TYPE_WORKDAY,
            'reason' => 'Persiapan rapat koordinasi',
        ])
        ->assertRedirect("{$baseUrl}/overtime-requests");

    tenancy()->initialize($tenant);
    $secondOvertime = OvertimeRequest::query()
        ->where('member_id', $employeeMember->id)
        ->whereDate('overtime_date', '2026-12-09')
        ->firstOrFail();
    tenancy()->end();

    $this->actingAs($employeeUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->patch("{$baseUrl}/overtime-requests/{$secondOvertime->id}/cancel")
        ->assertRedirect("{$baseUrl}/overtime-requests");

    tenancy()->initialize($tenant);
    expect($secondOvertime->fresh()?->status)->toBe(OvertimeRequest::STATUS_CANCELLED);
    tenancy()->end();
});
