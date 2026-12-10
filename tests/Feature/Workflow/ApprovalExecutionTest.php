<?php

declare(strict_types=1);

use App\Models\Approval;
use App\Models\AttendancePolicy;
use App\Models\Delegation;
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

function createApprovalExecTenant(array &$createdTenants, string $slugPrefix = 'apexec'): Tenant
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
function attachApprovalMember(
    Tenant $tenant,
    string $name,
    string $roleName,
    ?Unit $unit = null,
    bool $isActive = true,
): array {
    $user = User::factory()->create(['name' => $name]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => $isActive,
    ]);

    tenancy()->initialize($tenant);

    $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->firstOrFail();
    $user->assignRole($role);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'name' => $name,
        'position' => ucfirst($roleName),
        'unit_id' => $unit?->id,
        'status' => $isActive ? 'active' : 'inactive',
        'is_active' => $isActive,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return [
        'user' => $user,
        'member' => $member,
    ];
}

it('isolates approval inbox and leave routes by domain and enforces permissions', function () use (&$createdTenants) {
    $tenant = createApprovalExecTenant($createdTenants, 'apperm');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    $staff = attachApprovalMember($tenant, 'Staf Biasa', 'member');
    $verifier = attachApprovalMember($tenant, 'Verifikator Unit', 'verifier');

    // Central domain must return 404 for tenant-only routes.
    $this->actingAs($verifier['user'])
        ->get('http://presentify.test/approvals')
        ->assertNotFound();

    $this->actingAs($staff['user'])
        ->get('http://presentify.test/leave-requests')
        ->assertNotFound();

    // Member role lacks approvals.view & approvals.update.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/approvals")
        ->assertForbidden();

    // Staff can access leave requests page, verifier can access approval inbox.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/leave-requests")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/leave-requests/index')
            ->where('currentMember.id', $staff['member']->id)
        );

    $this->actingAs($verifier['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/approvals")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/approvals/index')
            ->where('currentMember.id', $verifier['member']->id)
        );
});

it('executes sequential multi-step leave workflow via HTTP including dynamic custom fields', function () use (&$createdTenants) {
    $tenant = createApprovalExecTenant($createdTenants, 'apflow');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    $rootUnit = Unit::query()->create(['name' => 'Dinas Utama', 'code' => 'DU', 'is_active' => true]);
    $childUnit = Unit::query()->create(['name' => 'Bidang Layanan', 'code' => 'BL', 'parent_id' => $rootUnit->id, 'is_active' => true]);
    $verifierRole = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->firstOrFail();

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Standar',
        'code' => 'POL-STD',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => ['working_days' => [1, 2, 3, 4, 5]],
        'custom_fields_schema' => [
            [
                'key' => 'nomor_telepon_darurat',
                'label' => 'Kontak Darurat',
                'type' => 'text',
                'required' => true,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $kadis = attachApprovalMember($tenant, 'Kepala Dinas', 'verifier', $rootUnit);
    $kabid = attachApprovalMember($tenant, 'Kepala Bidang', 'verifier', $childUnit);
    $hrRole = attachApprovalMember($tenant, 'Pejabat Verifikator', 'verifier', $rootUnit);
    $staff = attachApprovalMember($tenant, 'Staf Layanan', 'member', $childUnit);

    tenancy()->initialize($tenant);
    $rootUnit->update(['leader_member_id' => $kadis['member']->id]);
    $childUnit->update(['leader_member_id' => $kabid['member']->id]);

    $workflow = Workflow::query()->create([
        'name' => 'Alur Cuti 3 Tahap',
        'code' => 'WF-3STEP',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'unit_id' => null,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Persetujuan Kepala Bidang',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'approver_role_id' => null,
                'approver_member_id' => null,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
            [
                'step' => 2,
                'name' => 'Persetujuan Kepala Dinas',
                'approver_type' => Workflow::APPROVER_PARENT_UNIT_LEADER,
                'approver_role_id' => null,
                'approver_member_id' => null,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
            [
                'step' => 3,
                'name' => 'Verifikasi Role Kepegawaian',
                'approver_type' => Workflow::APPROVER_ROLE,
                'approver_role_id' => $verifierRole->id,
                'approver_member_id' => null,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    // Missing required custom field must fail validation.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/leave-requests", [
            'request_type' => LeaveRequest::TYPE_LEAVE,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'reason' => 'Mengurus keperluan keluarga di luar kota.',
            'custom_data' => [],
        ])
        ->assertSessionHasErrors(['custom_data.nomor_telepon_darurat']);

    // Valid submission creates LeaveRequest + 3 pending approvals.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/leave-requests", [
            'request_type' => LeaveRequest::TYPE_LEAVE,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'reason' => 'Mengurus keperluan keluarga di luar kota.',
            'custom_data' => [
                'nomor_telepon_darurat' => '081234567890',
            ],
        ])
        ->assertRedirect("{$baseUrl}/leave-requests");

    tenancy()->initialize($tenant);
    $leaveRequest = LeaveRequest::query()->firstOrFail();
    expect($leaveRequest->status)->toBe(LeaveRequest::STATUS_PENDING);
    expect($leaveRequest->current_step)->toBe(1);
    expect($leaveRequest->total_days)->toBe(3);
    expect($leaveRequest->workflow_id)->toBe($workflow->id);
    expect($leaveRequest->custom_data)->toBe(['nomor_telepon_darurat' => '081234567890']);

    $step1 = $leaveRequest->approvals()->where('step_order', 1)->firstOrFail();
    $step2 = $leaveRequest->approvals()->where('step_order', 2)->firstOrFail();
    $step3 = $leaveRequest->approvals()->where('step_order', 3)->firstOrFail();
    expect($step1->assigned_member_id)->toBe($kabid['member']->id);
    expect($step2->assigned_member_id)->toBe($kadis['member']->id);
    expect($step3->approver_role_id)->toBe($verifierRole->id);
    tenancy()->end();

    // Skipping ahead to Step 2 while Step 1 is pending must fail.
    $this->actingAs($kadis['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step2->id}/decide", [
            'action' => 'approve',
        ])
        ->assertSessionHasErrors(['decision']);

    // Kabid approves Step 1 -> advances to Step 2.
    $this->actingAs($kabid['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step1->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui tingkat bidang.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $leaveRequest->refresh();
    expect($leaveRequest->current_step)->toBe(2);
    expect($leaveRequest->status)->toBe(LeaveRequest::STATUS_PENDING);
    tenancy()->end();

    // Kadis approves Step 2 -> advances to Step 3.
    $this->actingAs($kadis['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step2->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Lanjut ke verifikator kepegawaian.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    // Verifier role member approves Step 3 -> completes leave request!
    $this->actingAs($hrRole['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step3->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui penuh.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $leaveRequest->refresh();
    expect($leaveRequest->status)->toBe(LeaveRequest::STATUS_APPROVED);
    expect($leaveRequest->decided_at)->not->toBeNull();
    tenancy()->end();
});

it('enforces unit hierarchy isolation, active delegation Plt., and allow_delegation guard', function () use (&$createdTenants) {
    $tenant = createApprovalExecTenant($createdTenants, 'apdel');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    $rootUnit = Unit::query()->create(['name' => 'Sekretariat', 'code' => 'SEK', 'is_active' => true]);
    $unitA = Unit::query()->create(['name' => 'Unit Alpha', 'code' => 'UA', 'parent_id' => $rootUnit->id, 'is_active' => true]);
    $unitB = Unit::query()->create(['name' => 'Unit Beta', 'code' => 'UB', 'parent_id' => $rootUnit->id, 'is_active' => true]);
    tenancy()->end();

    $kadis = attachApprovalMember($tenant, 'Sekretaris Utama', 'verifier', $rootUnit);
    $kabidA = attachApprovalMember($tenant, 'Kepala Unit Alpha', 'verifier', $unitA);
    $kabidB = attachApprovalMember($tenant, 'Kepala Unit Beta', 'verifier', $unitB);
    $pltA = attachApprovalMember($tenant, 'Pelaksana Harian Alpha', 'verifier', $unitA);
    $staffA = attachApprovalMember($tenant, 'Pegawai Alpha', 'member', $unitA);

    tenancy()->initialize($tenant);
    $rootUnit->update(['leader_member_id' => $kadis['member']->id]);
    $unitA->update(['leader_member_id' => $kabidA['member']->id]);
    $unitB->update(['leader_member_id' => $kabidB['member']->id]);

    Workflow::query()->create([
        'name' => 'Alur Delegasi 2 Tahap',
        'code' => 'WF-DEL',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Atasan Unit (Delegasi Aktif)',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
            [
                'step' => 2,
                'name' => 'Pimpinan Induk (Tanpa Delegasi)',
                'approver_type' => Workflow::APPROVER_PARENT_UNIT_LEADER,
                'allow_delegation' => false,
                'auto_skip_if_requester_is_approver' => true,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);

    // Expired delegation for pltA must NOT grant authority.
    $expiredDelegation = Delegation::query()->create([
        'from_member_id' => $kabidA['member']->id,
        'to_member_id' => $pltA['member']->id,
        'unit_id' => $unitA->id,
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->subDays(2),
        'is_active' => true,
    ]);

    /** @var ApprovalExecutionService $engine */
    $engine = app(ApprovalExecutionService::class);
    $leave = $engine->submitLeaveRequest($staffA['member'], [
        'request_type' => LeaveRequest::TYPE_SICK,
        'start_date' => '2026-12-15',
        'end_date' => '2026-12-16',
        'reason' => 'Demam tinggi dan istirahat dokter.',
    ]);

    $step1 = $leave->approvals()->where('step_order', 1)->firstOrFail();
    $step2 = $leave->approvals()->where('step_order', 2)->firstOrFail();

    expect($engine->canMemberActOnApproval($kabidB['member'], $step1)['authorized'])->toBeFalse();
    expect($engine->canMemberActOnApproval($pltA['member'], $step1)['authorized'])->toBeFalse();
    tenancy()->end();

    // Cross-unit leader Kabid B must fail over HTTP as well.
    $this->actingAs($kabidB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step1->id}/decide", ['action' => 'approve'])
        ->assertSessionHasErrors(['decision']);

    // Expired delegation also fails over HTTP.
    $this->actingAs($pltA['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step1->id}/decide", ['action' => 'approve'])
        ->assertSessionHasErrors(['decision']);

    // Now create an ACTIVE delegation from Kabid A -> Plt A scoped to Unit Alpha.
    tenancy()->initialize($tenant);
    $activeDelegation = Delegation::query()->create([
        'from_member_id' => $kabidA['member']->id,
        'to_member_id' => $pltA['member']->id,
        'unit_id' => $unitA->id,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDays(3),
        'notes' => 'Plt. Kepala Unit Alpha',
        'is_active' => true,
    ]);
    tenancy()->end();

    // Inbox for pltA must surface Step 1 with via_delegation = true.
    $this->actingAs($pltA['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/approvals")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/approvals/index')
            ->has('items', 1)
            ->where('items.0.id', $step1->id)
            ->where('items.0.via_delegation', true)
            ->where('summary.delegated_pending_count', 1)
        );

    // pltA approves Step 1 via active delegation -> delegation_id must be recorded!
    $this->actingAs($pltA['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step1->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui sebagai Plt. Unit Alpha.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $step1->refresh();
    expect($step1->status)->toBe(Approval::STATUS_APPROVED);
    expect($step1->acted_by_member_id)->toBe($pltA['member']->id);
    expect($step1->delegation_id)->toBe($activeDelegation->id);
    expect($step1->delegation_id)->not->toBe($expiredDelegation->id);

    // Even if Kadis delegates Root Sekretariat to pltA, Step 2 has allow_delegation = false!
    Delegation::query()->create([
        'from_member_id' => $kadis['member']->id,
        'to_member_id' => $pltA['member']->id,
        'unit_id' => $rootUnit->id,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDays(2),
        'is_active' => true,
    ]);
    tenancy()->end();

    $this->actingAs($pltA['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step2->id}/decide", [
            'action' => 'approve',
        ])
        ->assertSessionHasErrors(['decision']);

    // Direct leader Kadis CAN approve Step 2.
    $this->actingAs($kadis['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step2->id}/decide", [
            'action' => 'approve',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $leave->refresh();
    expect($leave->status)->toBe(LeaveRequest::STATUS_APPROVED);
    tenancy()->end();
});

it('handles rejection cascading, requester auto-skip, self-approval block, and cancellation', function () use (&$createdTenants) {
    $tenant = createApprovalExecTenant($createdTenants, 'aprej');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    $rootUnit = Unit::query()->create(['name' => 'Direktorat', 'code' => 'DIR', 'is_active' => true]);
    $subUnit = Unit::query()->create(['name' => 'Divisi Teknis', 'code' => 'DT', 'parent_id' => $rootUnit->id, 'is_active' => true]);
    tenancy()->end();

    $kadis = attachApprovalMember($tenant, 'Direktur', 'verifier', $rootUnit);
    $kabid = attachApprovalMember($tenant, 'Manajer Teknis', 'verifier', $subUnit);
    $staff = attachApprovalMember($tenant, 'Analis Teknis', 'verifier', $subUnit);

    tenancy()->initialize($tenant);
    $rootUnit->update(['leader_member_id' => $kadis['member']->id]);
    $subUnit->update(['leader_member_id' => $kabid['member']->id]);

    Workflow::query()->create([
        'name' => 'Alur Standar 2 Tahap',
        'code' => 'WF-2STEP',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Persetujuan Manajer',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
            [
                'step' => 2,
                'name' => 'Persetujuan Direktur',
                'approver_type' => Workflow::APPROVER_PARENT_UNIT_LEADER,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);

    /** @var ApprovalExecutionService $engine */
    $engine = app(ApprovalExecutionService::class);

    // 1. Auto-skip: When Kabid submits a request, Step 1 (unit_leader = Kabid) auto-skips to Step 2.
    $kabidLeave = $engine->submitLeaveRequest($kabid['member'], [
        'request_type' => LeaveRequest::TYPE_OFFICIAL_TRAVEL,
        'start_date' => '2026-12-20',
        'end_date' => '2026-12-21',
        'reason' => 'Perjalanan dinas koordinasi kementerian.',
    ]);

    expect($kabidLeave->current_step)->toBe(2);
    expect($kabidLeave->approvals->firstWhere('step_order', 1)?->status)->toBe(Approval::STATUS_SKIPPED);
    expect($kabidLeave->approvals->firstWhere('step_order', 2)?->status)->toBe(Approval::STATUS_PENDING);

    // 2. Rejection requires reason and cancels subsequent steps.
    $staffLeave = $engine->submitLeaveRequest($staff['member'], [
        'request_type' => LeaveRequest::TYPE_PERMIT,
        'start_date' => '2026-12-22',
        'end_date' => '2026-12-22',
        'reason' => 'Izin keperluan pribadi mendadak.',
    ]);
    $staffStep1 = $staffLeave->approvals->firstWhere('step_order', 1);
    expect($staffStep1)->not->toBeNull();
    tenancy()->end();

    // Reject without notes must fail FormRequest validation.
    $this->actingAs($kabid['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$staffStep1->id}/decide", [
            'action' => 'reject',
            'decision_notes' => '',
        ])
        ->assertSessionHasErrors(['decision_notes']);

    // Reject with valid notes marks request rejected and cancels step 2.
    $this->actingAs($kabid['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$staffStep1->id}/decide", [
            'action' => 'reject',
            'decision_notes' => 'Jadwal bentrok dengan audit tahunan.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $staffLeave->refresh();
    expect($staffLeave->status)->toBe(LeaveRequest::STATUS_REJECTED);
    expect($staffLeave->approvals()->where('step_order', 1)->firstOrFail()->status)->toBe(Approval::STATUS_REJECTED);
    expect($staffLeave->approvals()->where('step_order', 2)->firstOrFail()->status)->toBe(Approval::STATUS_CANCELLED);

    // 3. Staff cancels their own pending request; other member cannot cancel it.
    $cancelable = $engine->submitLeaveRequest($staff['member'], [
        'request_type' => LeaveRequest::TYPE_LEAVE,
        'start_date' => '2026-12-28',
        'end_date' => '2026-12-29',
        'reason' => 'Cuti akhir tahun bersama keluarga.',
    ]);
    tenancy()->end();

    // Another member cannot cancel staff's request.
    $this->actingAs($kabid['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->patch("{$baseUrl}/leave-requests/{$cancelable->id}/cancel")
        ->assertSessionHasErrors(['leave_request']);

    // Requester CAN cancel their own pending request.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->patch("{$baseUrl}/leave-requests/{$cancelable->id}/cancel")
        ->assertRedirect("{$baseUrl}/leave-requests");

    tenancy()->initialize($tenant);
    $cancelable->refresh();
    expect($cancelable->status)->toBe(LeaveRequest::STATUS_CANCELLED);
    expect($cancelable->approvals()->where('status', Approval::STATUS_PENDING)->count())->toBe(0);
    expect($cancelable->approvals()->where('status', Approval::STATUS_CANCELLED)->count())->toBe(2);
    tenancy()->end();
});

it('only enforces custom fields scoped to the selected leave request type during submission', function () use (&$createdTenants) {
    $tenant = createApprovalExecTenant($createdTenants, 'apscope');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    $unit = Unit::query()->create(['name' => 'Unit Teknis', 'code' => 'UT', 'is_active' => true]);

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Scoped',
        'code' => 'POL-SC',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'rules_json' => ['working_days' => [1, 2, 3, 4, 5]],
        'custom_fields_schema' => [
            [
                'key' => 'nomor_spt',
                'label' => 'Nomor SPT',
                'type' => 'text',
                'required' => true,
                'request_types' => [LeaveRequest::TYPE_OFFICIAL_TRAVEL],
                'order' => 0,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    $leader = attachApprovalMember($tenant, 'Pimpinan Teknis', 'verifier', $unit);
    $staff = attachApprovalMember($tenant, 'Staf Teknis', 'member', $unit);

    tenancy()->initialize($tenant);
    $unit->update(['leader_member_id' => $leader['member']->id]);

    Workflow::query()->create([
        'name' => 'Alur 1 Tahap',
        'code' => 'WF-1STEP',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Persetujuan Atasan',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);
    tenancy()->end();

    // Submitting sick leave does NOT require nomor_spt (scoped to official_travel only).
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/leave-requests", [
            'request_type' => LeaveRequest::TYPE_SICK,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-10',
            'reason' => 'Demam dan butuh istirahat di rumah.',
            'custom_data' => [],
        ])
        ->assertRedirect("{$baseUrl}/leave-requests");

    tenancy()->initialize($tenant);
    $sickLeave = LeaveRequest::query()->firstOrFail();
    expect($sickLeave->request_type)->toBe(LeaveRequest::TYPE_SICK)
        ->and($sickLeave->custom_data)->toBeNull();
    tenancy()->end();

    // Submitting official travel MUST enforce required nomor_spt.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/leave-requests", [
            'request_type' => LeaveRequest::TYPE_OFFICIAL_TRAVEL,
            'start_date' => '2026-12-11',
            'end_date' => '2026-12-12',
            'reason' => 'Perjalanan dinas koordinasi pusat.',
            'custom_data' => [],
        ])
        ->assertSessionHasErrors(['custom_data.nomor_spt']);
});

it('allows cross-unit leave approval with leave.approve_all_units while enforcing step order and blocking self-approval', function () use (&$createdTenants) {
    $tenant = createApprovalExecTenant($createdTenants, 'apall');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    tenancy()->initialize($tenant);
    $rootUnit = Unit::query()->create(['name' => 'Sekretariat Daerah', 'code' => 'SETDA', 'is_active' => true]);
    $unitA = Unit::query()->create(['name' => 'Bidang Aset', 'code' => 'ASET', 'parent_id' => $rootUnit->id, 'is_active' => true]);
    $unitB = Unit::query()->create(['name' => 'Bidang Keuangan', 'code' => 'KEU', 'parent_id' => $rootUnit->id, 'is_active' => true]);
    tenancy()->end();

    $kadis = attachApprovalMember($tenant, 'Sekretaris Daerah', 'verifier', $rootUnit);
    $kabidA = attachApprovalMember($tenant, 'Kepala Bidang Aset', 'verifier', $unitA);
    $regularVerifierB = attachApprovalMember($tenant, 'Verifikator Biasa Keuangan', 'verifier', $unitB);
    $crossUnitVerifierB = attachApprovalMember($tenant, 'Verifikator Lintas Unit', 'verifier', $unitB);
    $staffA = attachApprovalMember($tenant, 'Staf Aset', 'member', $unitA);

    tenancy()->initialize($tenant);
    $rootUnit->update(['leader_member_id' => $kadis['member']->id]);
    $unitA->update(['leader_member_id' => $kabidA['member']->id]);
    $unitB->update(['leader_member_id' => $regularVerifierB['member']->id]);

    $crossUnitVerifierB['user']->givePermissionTo(ApprovalExecutionService::APPROVE_ALL_UNITS_PERMISSION);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Workflow::query()->create([
        'name' => 'Alur Cuti Lintas Unit 2 Tahap',
        'code' => 'WF-ALLUNIT',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Persetujuan Atasan Unit',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'allow_delegation' => false,
                'auto_skip_if_requester_is_approver' => false,
            ],
            [
                'step' => 2,
                'name' => 'Persetujuan Pimpinan Induk',
                'approver_type' => Workflow::APPROVER_PARENT_UNIT_LEADER,
                'allow_delegation' => false,
                'auto_skip_if_requester_is_approver' => false,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);

    /** @var ApprovalExecutionService $engine */
    $engine = app(ApprovalExecutionService::class);

    $leaveUnitA = $engine->submitLeaveRequest($staffA['member'], [
        'request_type' => LeaveRequest::TYPE_LEAVE,
        'start_date' => '2026-12-14',
        'end_date' => '2026-12-15',
        'reason' => 'Cuti tahunan keperluan keluarga.',
    ]);

    $ownLeave = $engine->submitLeaveRequest($crossUnitVerifierB['member'], [
        'request_type' => LeaveRequest::TYPE_PERMIT,
        'start_date' => '2026-12-18',
        'end_date' => '2026-12-18',
        'reason' => 'Izin pengurusan dokumen pribadi.',
    ]);

    $step1A = $leaveUnitA->approvals()->where('step_order', 1)->firstOrFail();
    $step2A = $leaveUnitA->approvals()->where('step_order', 2)->firstOrFail();
    $ownStep1 = $ownLeave->approvals()->where('step_order', 1)->firstOrFail();

    // Regular verifier in Unit B (without leave.approve_all_units) is denied for Unit A's leave.
    expect($engine->canMemberActOnApproval($regularVerifierB['member'], $step1A)['authorized'])->toBeFalse();

    // Cross-unit verifier CAN act on active Step 1, CANNOT skip to Step 2, and CANNOT self-approve own request.
    $authStep1 = $engine->canMemberActOnApproval($crossUnitVerifierB['member'], $step1A);
    expect($authStep1['authorized'])->toBeTrue()
        ->and($authStep1['via_all_units_permission'])->toBeTrue()
        ->and($authStep1['via_delegation'])->toBeFalse();

    expect($engine->canMemberActOnApproval($crossUnitVerifierB['member'], $step2A)['authorized'])->toBeFalse();
    expect($engine->canMemberActOnApproval($crossUnitVerifierB['member'], $ownStep1)['authorized'])->toBeFalse();
    tenancy()->end();

    // Regular verifier in Unit B does not see Unit A's leave in inbox and is rejected over HTTP.
    $this->actingAs($regularVerifierB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/approvals")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/approvals/index')
            ->has('items', 1)
            ->where('items.0.id', $ownStep1->id)
        );

    $this->actingAs($regularVerifierB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step1A->id}/decide", [
            'action' => 'approve',
        ])
        ->assertSessionHasErrors(['decision']);

    // Cross-unit verifier sees ONLY active Step 1 of Unit A in inbox (not Step 2 and not own request).
    $this->actingAs($crossUnitVerifierB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/approvals")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/approvals/index')
            ->where('currentMember.can_approve_all_units', true)
            ->has('items', 1)
            ->where('items.0.id', $step1A->id)
            ->where('items.0.via_all_units_permission', true)
            ->where('summary.pending_count', 1)
        );

    // Skipping to Step 2 while Step 1 is pending must fail even with leave.approve_all_units.
    $this->actingAs($crossUnitVerifierB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step2A->id}/decide", [
            'action' => 'approve',
        ])
        ->assertSessionHasErrors(['decision']);

    // Self-approval must still fail even with leave.approve_all_units.
    $this->actingAs($crossUnitVerifierB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$ownStep1->id}/decide", [
            'action' => 'approve',
        ])
        ->assertSessionHasErrors(['decision']);

    // Cross-unit verifier approves Step 1 -> advances to Step 2.
    $this->actingAs($crossUnitVerifierB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step1A->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui lintas unit tahap 1.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $leaveUnitA->refresh();
    expect($leaveUnitA->current_step)->toBe(2)
        ->and($leaveUnitA->status)->toBe(LeaveRequest::STATUS_PENDING);
    tenancy()->end();

    // Cross-unit verifier approves Step 2 -> completes leave request.
    $this->actingAs($crossUnitVerifierB['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/approvals/{$step2A->id}/decide", [
            'action' => 'approve',
            'decision_notes' => 'Disetujui lintas unit tahap akhir.',
        ])
        ->assertRedirect("{$baseUrl}/approvals");

    tenancy()->initialize($tenant);
    $leaveUnitA->refresh();
    $step1A->refresh();
    $step2A->refresh();
    expect($leaveUnitA->status)->toBe(LeaveRequest::STATUS_APPROVED)
        ->and($step1A->acted_by_member_id)->toBe($crossUnitVerifierB['member']->id)
        ->and($step2A->acted_by_member_id)->toBe($crossUnitVerifierB['member']->id);
    tenancy()->end();
});
