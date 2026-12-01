<?php

declare(strict_types=1);

use App\Models\Approval;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Workflow\WorkflowDefinitionService;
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

function createWorkflowTestTenant(array &$createdTenants, string $slugPrefix = 'wf'): Tenant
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

function attachWorkflowUser(Tenant $tenant, ?string $roleName = null, array $extraPermissions = []): User
{
    $user = User::factory()->create();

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
            ['group' => 'Workflow'],
        );
        $user->givePermissionTo($permission);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return $user;
}

it('creates workflow and leave request tables, isolates routes, and enforces workflow permissions', function () use (&$createdTenants) {
    $tenant = createWorkflowTestTenant($createdTenants);

    tenancy()->initialize($tenant);
    expect(Schema::hasColumns('wf_workflows', [
        'id',
        'name',
        'code',
        'target_type',
        'unit_id',
        'steps_json',
        'priority',
        'is_default',
        'is_active',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('att_leave_requests', [
            'id',
            'member_id',
            'unit_id',
            'policy_id',
            'workflow_id',
            'request_type',
            'start_date',
            'end_date',
            'custom_data',
            'ocr_payload',
            'status',
            'current_step',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('wf_approvals', [
            'id',
            'workflow_id',
            'approvable_type',
            'approvable_id',
            'step_order',
            'step_name',
            'approver_type',
            'approver_role_id',
            'assigned_member_id',
            'acted_by_member_id',
            'delegation_id',
            'status',
        ]))->toBeTrue();
    tenancy()->end();

    $member = attachWorkflowUser($tenant, 'member');
    $viewer = attachWorkflowUser($tenant, null, ['workflows.view']);
    $admin = attachWorkflowUser($tenant, 'admin_tenant');

    // Guest redirects to SSO login.
    $this->get("http://{$tenant->slug}.presentify.test/workflows")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/sso/login");

    // Central domain rejects with 404.
    $this->actingAs($admin)
        ->get('http://presentify.test/workflows')
        ->assertNotFound();

    // Member without workflows.view gets 403.
    $this->actingAs($member)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/workflows")
        ->assertForbidden();

    // Viewer can read index, but cannot create.
    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/workflows")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/workflows/index')
            ->has('workflows')
            ->has('summary')
            ->has('unitOptions')
            ->has('roleOptions')
            ->has('memberOptions')
        );

    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->post("http://{$tenant->slug}.presentify.test/workflows", [])
        ->assertForbidden();
});

it('creates updates toggles and deletes multi-step workflows with conditional step validation', function () use (&$createdTenants) {
    $tenant = createWorkflowTestTenant($createdTenants);
    $admin = attachWorkflowUser($tenant, 'admin_tenant');
    $hrUser = User::factory()->create(['name' => 'Kepala HRD']);

    tenancy()->initialize($tenant);
    $unit = Unit::query()->create(['name' => 'Bidang Pelayanan', 'code' => 'LYN']);
    $adminRoleId = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->value('id');
    $hrMember = Member::query()->create([
        'global_user_id' => $hrUser->id,
        'nip' => '19860101001',
        'name' => $hrUser->name,
        'unit_id' => $unit->id,
        'status' => 'active',
        'is_active' => true,
    ]);
    tenancy()->end();

    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Role step missing approver_role_id and specific_member step missing approver_member_id must fail.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/workflows", [
            'name' => 'Alur Tidak Valid',
            'target_type' => 'leave_request',
            'steps' => [
                [
                    'name' => 'Verifikasi Role',
                    'approver_type' => 'role',
                ],
                [
                    'name' => 'Verifikasi Pejabat',
                    'approver_type' => 'specific_member',
                ],
            ],
        ])
        ->assertSessionHasErrors([
            'steps.0.approver_role_id',
            'steps.1.approver_member_id',
        ]);

    // Create default 3-step workflow.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/workflows", [
            'name' => 'Persetujuan Berjenjang Standar',
            'code' => 'WF-STD',
            'target_type' => 'leave_request',
            'priority' => 100,
            'is_default' => true,
            'is_active' => true,
            'steps' => [
                [
                    'name' => 'Atasan Langsung',
                    'approver_type' => 'unit_leader',
                    'allow_delegation' => true,
                    'auto_skip_if_requester_is_approver' => true,
                ],
                [
                    'name' => 'Atasan Unit Induk',
                    'approver_type' => 'parent_unit_leader',
                    'allow_delegation' => true,
                    'auto_skip_if_requester_is_approver' => true,
                ],
                [
                    'name' => 'Finalisasi HRD',
                    'approver_type' => 'role',
                    'approver_role_id' => $adminRoleId,
                    'allow_delegation' => false,
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/workflows");

    // Create unit-specific workflow.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/workflows", [
            'name' => 'Alur Khusus Bidang Pelayanan',
            'code' => 'WF-LYN',
            'target_type' => 'leave_request',
            'unit_id' => $unit->id,
            'priority' => 20,
            'is_default' => false,
            'is_active' => true,
            'steps' => [
                [
                    'name' => 'Pejabat Khusus',
                    'approver_type' => 'specific_member',
                    'approver_member_id' => $hrMember->id,
                    'allow_delegation' => true,
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/workflows");

    tenancy()->initialize($tenant);
    $defaultWf = Workflow::query()->where('code', 'WF-STD')->firstOrFail();
    $unitWf = Workflow::query()->where('code', 'WF-LYN')->firstOrFail();
    expect($defaultWf->steps_json)->toHaveCount(3)
        ->and($unitWf->is_default)->toBeFalse();

    // Create a pending leave request linked to unitWf + polymorphic approval row.
    $leave = LeaveRequest::query()->create([
        'member_id' => $hrMember->id,
        'unit_id' => $unit->id,
        'workflow_id' => $unitWf->id,
        'request_type' => LeaveRequest::TYPE_LEAVE,
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-02',
        'total_days' => 2,
        'status' => LeaveRequest::STATUS_PENDING,
        'current_step' => 1,
    ]);

    Approval::query()->create([
        'workflow_id' => $unitWf->id,
        'approvable_type' => LeaveRequest::class,
        'approvable_id' => $leave->id,
        'step_order' => 1,
        'step_name' => 'Pejabat Khusus',
        'approver_type' => Workflow::APPROVER_SPECIFIC_MEMBER,
        'assigned_member_id' => $hrMember->id,
        'status' => Approval::STATUS_PENDING,
    ]);

    expect($leave->approvals()->count())->toBe(1)
        ->and($leave->approvals()->first()?->approvable?->is($leave))->toBeTrue();
    tenancy()->end();

    // Cannot delete workflow with pending leave requests.
    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/workflows/{$unitWf->id}")
        ->assertSessionHasErrors('workflow');

    // Mark leave request approved, then delete unitWf cleanly.
    tenancy()->initialize($tenant);
    $leave->update(['status' => LeaveRequest::STATUS_APPROVED]);
    tenancy()->end();

    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/workflows/{$unitWf->id}")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/workflows");

    // Cannot deactivate or delete default workflow.
    $this->actingAs($admin)
        ->withSession($session)
        ->patch("http://{$tenant->slug}.presentify.test/workflows/{$defaultWf->id}/toggle-status")
        ->assertSessionHasErrors('workflow');

    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/workflows/{$defaultWf->id}")
        ->assertSessionHasErrors('workflow');
});

it('resolves the most specific active workflow for a member by unit lineage and default fallback', function () use (&$createdTenants) {
    $tenant = createWorkflowTestTenant($createdTenants, 'wfres');
    tenancy()->initialize($tenant);

    $service = app(WorkflowDefinitionService::class);
    $rootUnit = Unit::query()->create(['name' => 'Sekretariat']);
    $subUnit = Unit::query()->create(['parent_id' => $rootUnit->id, 'name' => 'Subbagian Umum']);

    $defaultWf = $service->create([
        'name' => 'Default Cuti',
        'code' => 'DEF-CUTI',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'is_default' => true,
        'steps' => [
            ['name' => 'Atasan Unit', 'approver_type' => Workflow::APPROVER_UNIT_LEADER],
        ],
    ]);

    $rootWf = $service->create([
        'name' => 'Alur Sekretariat',
        'code' => 'WF-SEK',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'unit_id' => $rootUnit->id,
        'steps' => [
            ['name' => 'Atasan Unit', 'approver_type' => Workflow::APPROVER_UNIT_LEADER],
        ],
    ]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $unassignedMember = Member::query()->create([
        'global_user_id' => $userA->id,
        'name' => 'Staf Umum',
        'status' => 'active',
        'is_active' => true,
    ]);

    $subUnitMember = Member::query()->create([
        'global_user_id' => $userB->id,
        'name' => 'Staf Subbagian',
        'unit_id' => $subUnit->id,
        'status' => 'active',
        'is_active' => true,
    ]);

    expect($service->resolveWorkflowForMember($unassignedMember)?->id)->toBe($defaultWf->id)
        ->and($service->resolveWorkflowForMember($subUnitMember)?->id)->toBe($rootWf->id);
});
