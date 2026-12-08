<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Menu;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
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

it('routes employee attendance correction through attendance_correction workflow and updates att_attendances only after approval', function () use (&$createdTenants): void {
    $slug = 'cor'.uniqid();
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
        'name' => 'Bidang Pelayanan',
        'code' => 'PLY',
        'is_active' => true,
    ]);

    $approverMember = Member::query()->create([
        'global_user_id' => $approverUser->id,
        'unit_id' => $unit->id,
        'nip' => 'APR-COR',
        'name' => $approverUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);
    $unit->update(['leader_member_id' => $approverMember->id]);

    $employeeMember = Member::query()->create([
        'global_user_id' => $employeeUser->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-COR',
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
        'name' => 'Alur Persetujuan Koreksi Presensi',
        'code' => 'WF-CORRECTION',
        'target_type' => Workflow::TARGET_ATTENDANCE_CORRECTION,
        'priority' => 100,
        'is_default' => true,
        'is_active' => true,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Konfirmasi Atasan Unit',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'allow_delegation' => true,
            ],
        ],
    ]);

    // Existing attendance record missing check_out_at
    $attendance = Attendance::query()->create([
        'member_id' => $employeeMember->id,
        'unit_id' => $unit->id,
        'policy_id' => $policy->id,
        'attendance_date' => '2026-12-08',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'check_in_at' => '2026-12-08 08:00:00',
        'check_out_at' => null,
        'check_in_method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        'status' => Attendance::STATUS_PRESENT,
        'worked_minutes' => 0,
    ]);

    $menu = Menu::query()->where('route_name', 'tenant.attendance-corrections.index')->first();
    expect($menu)->not->toBeNull()
        ->and($menu?->label_name)->toBe('Koreksi Presensi');

    tenancy()->end();

    $baseUrl = "http://{$slug}.presentify.test";

    // 1. Employee submits correction request (missed check-out 17:00)
    $this->actingAs($employeeUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/attendance-corrections", [
            'attendance_date' => '2026-12-08',
            'correction_type' => AttendanceCorrectionRequest::TYPE_MISSED_CHECK_OUT,
            'requested_check_out_time' => '17:00',
            'reason' => 'Lupa check-out karena jaringan kantor terputus',
        ])
        ->assertRedirect("{$baseUrl}/attendance-corrections");

    // Verify attendance is NOT modified yet while pending approval
    tenancy()->initialize($tenant);
    $correction = AttendanceCorrectionRequest::query()->where('member_id', $employeeMember->id)->firstOrFail();
    $approvalStep = $correction->approvals()->firstOrFail();
    expect($correction->status)->toBe(AttendanceCorrectionRequest::STATUS_PENDING)
        ->and($attendance->fresh()?->check_out_at)->toBeNull();
    tenancy()->end();

    // 2. Approver sees correction request in /approvals?request_type=attendance_correction
    $this->actingAs($approverUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/approvals?request_type=attendance_correction")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/approvals/index')
            ->has('items', 1)
            ->where('items.0.approvable_kind', 'attendance_correction')
            ->where('items.0.leave_request.request_type', 'attendance_correction'),
        );

    // 3. Approver approves -> att_attendances automatically updated & worked_minutes recalculated
    $this->actingAs($approverUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$approvalStep->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui sesuai laporan lapangan.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $freshCorrection = $correction->fresh();
    $freshAttendance = $attendance->fresh();
    expect($freshCorrection?->status)->toBe(AttendanceCorrectionRequest::STATUS_APPROVED)
        ->and($freshAttendance?->check_out_at)->not->toBeNull()
        ->and($freshAttendance?->worked_minutes)->toBeGreaterThan(0);
    tenancy()->end();

    // 4. Employee submits another correction and cancels it while pending
    $this->actingAs($employeeUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/attendance-corrections", [
            'attendance_date' => '2026-12-09',
            'correction_type' => AttendanceCorrectionRequest::TYPE_MISSED_CHECK_IN,
            'requested_check_in_time' => '08:05',
            'reason' => 'Kendala perangkat saat pagi hari',
        ])
        ->assertRedirect("{$baseUrl}/attendance-corrections");

    tenancy()->initialize($tenant);
    $second = AttendanceCorrectionRequest::query()
        ->where('member_id', $employeeMember->id)
        ->whereDate('attendance_date', '2026-12-09')
        ->firstOrFail();
    tenancy()->end();

    $this->actingAs($employeeUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->patch("{$baseUrl}/attendance-corrections/{$second->id}/cancel")
        ->assertRedirect("{$baseUrl}/attendance-corrections");

    tenancy()->initialize($tenant);
    expect($second->fresh()?->status)->toBe(AttendanceCorrectionRequest::STATUS_CANCELLED);
    tenancy()->end();
});
