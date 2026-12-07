<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Workflow\ApprovalExecutionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

it('automatically syncs approved leave requests into att_attendances and marks unrecorded active members as absent via command', function () use (&$createdTenants): void {
    $slug = 'abs'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $approverUser = User::factory()->create();
    $leaveUser = User::factory()->create();
    $absentUser = User::factory()->create();
    $presentUser = User::factory()->create();

    foreach ([$approverUser, $leaveUser, $absentUser, $presentUser] as $u) {
        TenantUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $u->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);

    $adminRole = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->firstOrFail();
    $approverUser->assignRole($adminRole);

    $unit = Unit::query()->create([
        'name' => 'Bidang Operasional',
        'code' => 'OPS',
        'is_active' => true,
    ]);

    $approverMember = Member::query()->create([
        'global_user_id' => $approverUser->id,
        'unit_id' => $unit->id,
        'nip' => 'APR-01',
        'name' => $approverUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $unit->update(['leader_member_id' => $approverMember->id]);

    $leaveMember = Member::query()->create([
        'global_user_id' => $leaveUser->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-LEAVE',
        'name' => $leaveUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $absentMember = Member::query()->create([
        'global_user_id' => $absentUser->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-ABSENT',
        'name' => $absentUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $presentMember = Member::query()->create([
        'global_user_id' => $presentUser->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-PRESENT',
        'name' => $presentUser->name,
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
        'name' => 'Alur Persetujuan Cuti',
        'code' => 'WF-LEAVE',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'priority' => 100,
        'is_default' => true,
        'is_active' => true,
        'steps_json' => [
            [
                'step' => 1,
                'label' => 'Atasan Langsung',
                'approver_type' => 'unit_leader',
            ],
        ],
    ]);

    // Present member already checked in on Monday 2026-12-07
    Attendance::query()->create([
        'member_id' => $presentMember->id,
        'unit_id' => $unit->id,
        'policy_id' => $policy->id,
        'attendance_date' => '2026-12-07',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'check_in_at' => '2026-12-07 08:00:00',
        'check_in_method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
        'status' => Attendance::STATUS_PRESENT,
    ]);

    // Leave member submits 2-day leave (2026-12-07 .. 2026-12-08) and gets approved
    $approvalService = app(ApprovalExecutionService::class);
    $leaveRequest = $approvalService->submitLeaveRequest($leaveMember, [
        'request_type' => LeaveRequest::TYPE_SICK,
        'start_date' => '2026-12-07',
        'end_date' => '2026-12-08',
        'reason' => 'Sakit demam',
    ]);

    $firstApproval = $leaveRequest->approvals->firstOrFail();
    $approvalService->processDecision($approverMember, $firstApproval, 'approve', 'Disetujui');

    // Verify 2 attendance rows with status = 'leave' created automatically
    $leaveRows = Attendance::query()
        ->where('member_id', $leaveMember->id)
        ->orderBy('attendance_date')
        ->get();

    expect($leaveRows)->toHaveCount(2)
        ->and($leaveRows[0]->status)->toBe(Attendance::STATUS_LEAVE)
        ->and($leaveRows[0]->attendance_date->toDateString())->toBe('2026-12-07')
        ->and($leaveRows[1]->status)->toBe(Attendance::STATUS_LEAVE)
        ->and($leaveRows[1]->attendance_date->toDateString())->toBe('2026-12-08');

    tenancy()->end();

    // Run mark-absent command for Monday 2026-12-07
    $this->artisan('attendance:mark-absent', [
        '--date' => '2026-12-07',
        '--tenant' => $slug,
    ])->assertSuccessful();

    // Run mark-absent command for Sunday 2026-12-06 (weekend -> skipped by default)
    $this->artisan('attendance:mark-absent', [
        '--date' => '2026-12-06',
        '--tenant' => $slug,
    ])->assertSuccessful();

    tenancy()->initialize($tenant);

    $absentRecord = Attendance::query()
        ->where('member_id', $absentMember->id)
        ->whereDate('attendance_date', '2026-12-07')
        ->first();

    $presentRecord = Attendance::query()
        ->where('member_id', $presentMember->id)
        ->whereDate('attendance_date', '2026-12-07')
        ->first();

    $weekendCount = Attendance::query()
        ->whereDate('attendance_date', '2026-12-06')
        ->count();

    expect($absentRecord)->not->toBeNull()
        ->and($absentRecord?->status)->toBe(Attendance::STATUS_ABSENT)
        ->and($presentRecord?->status)->toBe(Attendance::STATUS_PRESENT)
        ->and($weekendCount)->toBe(0);
});
