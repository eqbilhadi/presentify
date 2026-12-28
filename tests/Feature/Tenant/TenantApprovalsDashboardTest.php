<?php

declare(strict_types=1);

use App\Models\Approval;
use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendancePolicy;
use App\Models\Delegation;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\OvertimeRequest;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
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
function createTenantForApprovalsDashboard(array &$createdTenants, string $prefix = 'tappdash'): Tenant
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
function createMemberForApprovalsDashboard(string $name, ?int $unitId, string $roleName, string $nip): array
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

it('returns 404 on central domain and enforces dashboard.approvals.view permission on tenant domain', function () use (&$createdTenants): void {
    $tenant = createTenantForApprovalsDashboard($createdTenants, 'tappperm');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $centralHost = "http://{$baseDomain}";
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";

    $this->get("{$tenantHost}/dashboard/approvals")->assertRedirect();

    $centralUser = User::factory()->create();

    $this->actingAs($centralUser)
        ->get("{$centralHost}/dashboard/approvals")
        ->assertNotFound();

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Umum', 'code' => 'UMM', 'is_active' => true]);
        [$memberUser] = createMemberForApprovalsDashboard('Staff Biasa', $unit->id, 'member', 'PGW-01');
        [$kioskUser] = createMemberForApprovalsDashboard('Kiosk User', null, 'kiosk', 'KSK-01');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->actingAs($memberUser)
        ->get("{$tenantHost}/dashboard/approvals")
        ->assertForbidden();

    $this->actingAs($kioskUser)
        ->get("{$tenantHost}/dashboard/approvals")
        ->assertForbidden();
});

it('accurately computes approval SLA turnaround, request volumes, OCR flags, and active delegations', function () use (&$createdTenants): void {
    $tenant = createTenantForApprovalsDashboard($createdTenants, 'tappsla');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";
    $now = CarbonImmutable::now('Asia/Jakarta');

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

        [$adminUser, $adminMember] = createMemberForApprovalsDashboard('Admin Tenant', $unitOps->id, 'admin_tenant', 'ADM-01');
        [, $chiefOps] = createMemberForApprovalsDashboard('Kepala Ops', $unitOps->id, 'verifier', 'VRF-01');
        [, $staffOne] = createMemberForApprovalsDashboard('Pegawai Satu', $unitOps->id, 'member', 'PGW-01');
        [, $staffTwo] = createMemberForApprovalsDashboard('Pegawai Dua', $unitFin->id, 'member', 'PGW-02');

        $unitOps->update(['leader_member_id' => $chiefOps->id]);

        $workflow = Workflow::query()->create([
            'name' => 'Alur Standar',
            'target_type' => Workflow::TARGET_LEAVE_REQUEST,
            'steps_json' => [
                ['order' => 1, 'name' => 'Atasan Langsung', 'approver_type' => Workflow::APPROVER_UNIT_LEADER],
            ],
            'is_default' => true,
            'is_active' => true,
        ]);

        // 1. Pending LeaveRequest with OCR date mismatch (oldest: 30 hours ago -> overdue)
        $pendingLeave = LeaveRequest::query()->create([
            'member_id' => $staffOne->id,
            'unit_id' => $unitOps->id,
            'workflow_id' => $workflow->id,
            'request_type' => LeaveRequest::TYPE_SICK,
            'start_date' => $now->toDateString(),
            'end_date' => $now->addDay()->toDateString(),
            'total_days' => 2,
            'reason' => 'Demam tinggi',
            'attachment_path' => 'leave-attachments/sample.pdf',
            'ocr_payload' => [
                'status' => 'completed',
                'date_mismatch' => true,
                'date_mismatch_reason' => 'Tanggal surat dokter tidak sesuai',
            ],
            'status' => LeaveRequest::STATUS_PENDING,
            'current_step' => 1,
            'submitted_at' => $now->subHours(30),
        ]);

        $pendingLeaveApproval = Approval::query()->create([
            'workflow_id' => $workflow->id,
            'approvable_type' => LeaveRequest::class,
            'approvable_id' => $pendingLeave->id,
            'step_order' => 1,
            'step_name' => 'Verifikasi Atasan',
            'approver_type' => Workflow::APPROVER_UNIT_LEADER,
            'assigned_member_id' => $chiefOps->id,
            'status' => Approval::STATUS_PENDING,
        ]);
        $pendingLeaveApproval->forceFill(['created_at' => $now->subHours(30)])->saveQuietly();

        // 2. Pending OvertimeRequest (4 hours ago)
        $pendingOvertime = OvertimeRequest::query()->create([
            'member_id' => $staffTwo->id,
            'unit_id' => $unitFin->id,
            'workflow_id' => $workflow->id,
            'overtime_date' => $now->toDateString(),
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'duration_minutes' => 120,
            'overtime_type' => OvertimeRequest::TYPE_WORKDAY,
            'reason' => 'Tutup buku bulanan',
            'status' => OvertimeRequest::STATUS_PENDING,
            'current_step' => 1,
            'submitted_at' => $now->subHours(4),
        ]);

        $pendingOvertimeApproval = Approval::query()->create([
            'workflow_id' => $workflow->id,
            'approvable_type' => OvertimeRequest::class,
            'approvable_id' => $pendingOvertime->id,
            'step_order' => 1,
            'step_name' => 'Persetujuan Lembur',
            'approver_type' => Workflow::APPROVER_UNIT_LEADER,
            'assigned_member_id' => $adminMember->id,
            'status' => Approval::STATUS_PENDING,
        ]);
        $pendingOvertimeApproval->forceFill(['created_at' => $now->subHours(4)])->saveQuietly();

        // 3. Decided CorrectionRequest (2 hours turnaround) + Decided LeaveRequest (6 hours turnaround) => avg 4.0h
        $decidedCorrection = AttendanceCorrectionRequest::query()->create([
            'member_id' => $staffOne->id,
            'unit_id' => $unitOps->id,
            'workflow_id' => $workflow->id,
            'attendance_date' => $now->subDay()->toDateString(),
            'correction_type' => AttendanceCorrectionRequest::TYPE_MISSED_CHECK_IN,
            'requested_check_in_time' => '08:00',
            'reason' => 'Lupa scan saat pagi',
            'status' => AttendanceCorrectionRequest::STATUS_APPROVED,
            'current_step' => 1,
            'submitted_at' => $now->subHours(10),
            'decided_at' => $now->subHours(8),
        ]);

        $decidedApprovalOne = Approval::query()->create([
            'workflow_id' => $workflow->id,
            'approvable_type' => AttendanceCorrectionRequest::class,
            'approvable_id' => $decidedCorrection->id,
            'step_order' => 1,
            'step_name' => 'Verifikasi Koreksi',
            'approver_type' => Workflow::APPROVER_UNIT_LEADER,
            'assigned_member_id' => $chiefOps->id,
            'acted_by_member_id' => $chiefOps->id,
            'status' => Approval::STATUS_APPROVED,
            'acted_at' => $now->subHours(8),
        ]);
        $decidedApprovalOne->forceFill(['created_at' => $now->subHours(10)])->saveQuietly();

        $decidedLeave = LeaveRequest::query()->create([
            'member_id' => $staffTwo->id,
            'unit_id' => $unitFin->id,
            'workflow_id' => $workflow->id,
            'request_type' => LeaveRequest::TYPE_LEAVE,
            'start_date' => $now->addDays(2)->toDateString(),
            'end_date' => $now->addDays(3)->toDateString(),
            'total_days' => 2,
            'reason' => 'Cuti tahunan',
            'ocr_payload' => ['status' => 'completed', 'date_mismatch' => false],
            'status' => LeaveRequest::STATUS_APPROVED,
            'current_step' => 1,
            'submitted_at' => $now->subHours(12),
            'decided_at' => $now->subHours(6),
        ]);

        $decidedApprovalTwo = Approval::query()->create([
            'workflow_id' => $workflow->id,
            'approvable_type' => LeaveRequest::class,
            'approvable_id' => $decidedLeave->id,
            'step_order' => 1,
            'step_name' => 'Persetujuan Cuti',
            'approver_type' => Workflow::APPROVER_UNIT_LEADER,
            'assigned_member_id' => $adminMember->id,
            'acted_by_member_id' => $adminMember->id,
            'status' => Approval::STATUS_APPROVED,
            'acted_at' => $now->subHours(6),
        ]);
        $decidedApprovalTwo->forceFill(['created_at' => $now->subHours(12)])->saveQuietly();

        // Delegations: 2 active (different ends_at), 1 expired, 1 upcoming, 1 revoked
        Delegation::query()->create([
            'from_member_id' => $chiefOps->id,
            'to_member_id' => $adminMember->id,
            'unit_id' => $unitOps->id,
            'starts_at' => $now->subHour(),
            'ends_at' => $now->addHours(5),
            'notes' => 'Dinas luar kota',
            'is_active' => true,
        ]);

        Delegation::query()->create([
            'from_member_id' => $staffTwo->id,
            'to_member_id' => $chiefOps->id,
            'unit_id' => $unitFin->id,
            'starts_at' => $now->subHours(2),
            'ends_at' => $now->addHours(20),
            'notes' => 'Cuti singkat',
            'is_active' => true,
        ]);

        Delegation::query()->create([
            'from_member_id' => $chiefOps->id,
            'to_member_id' => $adminMember->id,
            'unit_id' => $unitOps->id,
            'starts_at' => $now->subDays(4),
            'ends_at' => $now->subDays(2),
            'is_active' => true,
        ]);

        Delegation::query()->create([
            'from_member_id' => $chiefOps->id,
            'to_member_id' => $adminMember->id,
            'unit_id' => $unitOps->id,
            'starts_at' => $now->addDays(2),
            'ends_at' => $now->addDays(5),
            'is_active' => true,
        ]);

        Delegation::query()->create([
            'from_member_id' => $chiefOps->id,
            'to_member_id' => $adminMember->id,
            'unit_id' => $unitOps->id,
            'starts_at' => $now->subHour(),
            'ends_at' => $now->addDay(),
            'is_active' => false,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/approvals?range=7d")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/dashboards/approvals')
            ->where('scope', 'all')
            ->where('range', '7d')
            ->where('metrics.pending_count', 2)
            ->where('metrics.overdue_24h_count', 1)
            ->where('metrics.decided_in_range_count', 2)
            ->where('metrics.avg_sla_hours', 4)
            ->where('metrics.ocr_flagged_count', 1)
            ->where('metrics.ocr_completed_in_range_count', 2)
            ->where('metrics.active_delegations_count', 2)
            ->has('request_volume_series', 7)
            ->has('sla_trend_series', 7)
            ->has('priority_inbox', 2)
            ->where('priority_inbox.0.category', 'leave')
            ->where('priority_inbox.0.is_overdue', true)
            ->where('priority_inbox.0.ocr_status', 'mismatch')
            ->where('priority_inbox.1.category', 'overtime')
            ->has('active_delegations', 2)
            ->where('active_delegations.0.unit_name', 'Operasional')
            ->where('active_delegations.0.is_mine', true)
            ->where('active_delegations.1.unit_name', 'Keuangan')
            ->where('active_delegations.1.is_mine', false)
        );

    // Filter active delegations to "mine" only
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/approvals?range=7d&delegation_scope=mine")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('delegation_scope', 'mine')
            ->has('active_delegations', 1)
            ->where('active_delegations.0.unit_name', 'Operasional')
        );
});

it('scopes verifier approvals dashboard to authorized units and redirects back on quick decision', function () use (&$createdTenants): void {
    $tenant = createTenantForApprovalsDashboard($createdTenants, 'tappvrf');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";
    $now = CarbonImmutable::now('Asia/Jakarta');

    tenancy()->initialize($tenant);
    try {
        $unitA = Unit::query()->create(['name' => 'Divisi Produk', 'code' => 'PRD', 'is_active' => true]);
        $unitB = Unit::query()->create(['name' => 'Divisi Legal', 'code' => 'LGL', 'is_active' => true]);

        [$verifierUser, $verifierMember] = createMemberForApprovalsDashboard('Kepala Produk', $unitA->id, 'verifier', 'VRF-10');
        $unitA->update(['leader_member_id' => $verifierMember->id]);

        [, $memberA] = createMemberForApprovalsDashboard('Staf Produk', $unitA->id, 'member', 'PGW-10');
        [, $memberB] = createMemberForApprovalsDashboard('Staf Legal', $unitB->id, 'member', 'PGW-20');

        $workflow = Workflow::query()->create([
            'name' => 'Workflow Unit',
            'target_type' => Workflow::TARGET_LEAVE_REQUEST,
            'steps_json' => [
                ['order' => 1, 'name' => 'Kepala Unit', 'approver_type' => Workflow::APPROVER_UNIT_LEADER],
            ],
            'is_default' => true,
            'is_active' => true,
        ]);

        $leaveA = LeaveRequest::query()->create([
            'member_id' => $memberA->id,
            'unit_id' => $unitA->id,
            'workflow_id' => $workflow->id,
            'request_type' => LeaveRequest::TYPE_PERMIT,
            'start_date' => $now->toDateString(),
            'end_date' => $now->toDateString(),
            'total_days' => 1,
            'reason' => 'Urusan keluarga',
            'status' => LeaveRequest::STATUS_PENDING,
            'current_step' => 1,
            'submitted_at' => $now->subHours(3),
        ]);

        $approvalA = Approval::query()->create([
            'workflow_id' => $workflow->id,
            'approvable_type' => LeaveRequest::class,
            'approvable_id' => $leaveA->id,
            'step_order' => 1,
            'step_name' => 'Kepala Unit',
            'approver_type' => Workflow::APPROVER_UNIT_LEADER,
            'assigned_member_id' => $verifierMember->id,
            'status' => Approval::STATUS_PENDING,
        ]);

        $leaveB = LeaveRequest::query()->create([
            'member_id' => $memberB->id,
            'unit_id' => $unitB->id,
            'workflow_id' => $workflow->id,
            'request_type' => LeaveRequest::TYPE_PERMIT,
            'start_date' => $now->toDateString(),
            'end_date' => $now->toDateString(),
            'total_days' => 1,
            'reason' => 'Urusan lain',
            'status' => LeaveRequest::STATUS_PENDING,
            'current_step' => 1,
            'submitted_at' => $now->subHours(5),
        ]);

        Approval::query()->create([
            'workflow_id' => $workflow->id,
            'approvable_type' => LeaveRequest::class,
            'approvable_id' => $leaveB->id,
            'step_order' => 1,
            'step_name' => 'Kepala Unit',
            'approver_type' => Workflow::APPROVER_UNIT_LEADER,
            'status' => Approval::STATUS_PENDING,
        ]);

        $approvalAId = $approvalA->id;
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->get("{$tenantHost}/dashboard/approvals")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('scope', 'unit')
            ->where('metrics.pending_count', 1)
            ->where('metrics.actionable_by_me_count', 1)
            ->has('priority_inbox', 1)
            ->where('priority_inbox.0.requester_name', 'Staf Produk')
            ->where('priority_inbox.0.can_act', true)
        );

    // Quick approve from /dashboard/approvals redirects back to /dashboard/approvals
    $this->actingAs($verifierUser)
        ->withHeader('Referer', "{$tenantHost}/dashboard/approvals")
        ->post("{$tenantHost}/approvals/{$approvalAId}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui cepat dari dashboard',
        ])
        ->assertRedirect("{$tenantHost}/dashboard/approvals");

    tenancy()->initialize($tenant);
    try {
        expect(Approval::query()->findOrFail($approvalAId)->status)->toBe(Approval::STATUS_APPROVED);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});
