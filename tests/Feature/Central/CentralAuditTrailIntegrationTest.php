<?php

declare(strict_types=1);

use App\Models\AiQuota;
use App\Models\CentralAuditTrail;
use App\Models\Menu;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Central\CentralAuditTrailService;
use Database\Seeders\CentralMenuSeeder;
use Database\Seeders\CentralRolesAndPermissionsSeeder;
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
        if (Tenant::query()->where('id', $tenant->id)->exists()) {
            File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
            $tenant->delete();
        }
    }

    $createdTenants = [];
});

it('records immutable before/after audit trails across tenant, AI quota, and Central RBAC mutations', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Tracer', 'email' => 'tracer@presentify.test']);
    $superadmin->assignRole('superadmin_saas');
    $otherUser = User::factory()->create(['name' => 'User Tambahan']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // 1. Provision tenant -> tenant.created
    $slug = 'audten-'.uniqid();
    $createResp = $this->actingAs($superadmin)
        ->postJson('http://presentify.test/tenants', [
            'name' => 'Instansi Audit Awal',
            'slug' => $slug,
            'contact_email' => 'awal@'.$slug.'.go.id',
            'admin_mode' => 'none',
        ])
        ->assertCreated();

    /** @var Tenant $tenant */
    $tenant = Tenant::query()->findOrFail($createResp->json('tenant.id'));
    $createdTenants[] = $tenant;

    // 2. Update tenant profile -> tenant.updated with before_json & after_json
    $this->actingAs($superadmin)
        ->putJson("http://presentify.test/tenants/{$tenant->id}", [
            'name' => 'Instansi Audit Baru',
            'contact_email' => 'baru@'.$slug.'.go.id',
        ])
        ->assertOk();

    // 3. Toggle status -> tenant.status_toggled
    $this->actingAs($superadmin)
        ->patchJson("http://presentify.test/tenants/{$tenant->id}/toggle-status")
        ->assertOk();

    // 4. Attach & detach user -> tenant.user_attached & tenant.user_detached
    $this->actingAs($superadmin)
        ->postJson("http://presentify.test/tenants/{$tenant->id}/users", [
            'user_id' => $otherUser->id,
            'role' => 'admin_tenant',
        ])
        ->assertCreated();

    $this->actingAs($superadmin)
        ->deleteJson("http://presentify.test/tenants/{$tenant->id}/users/{$otherUser->id}")
        ->assertOk();

    // 5. Update AI quota -> ai_quota.updated with before_json & after_json
    $periodMonth = now()->format('Y-m');
    AiQuota::query()->create([
        'tenant_id' => $tenant->id,
        'period_month' => $periodMonth,
        'monthly_token_limit' => 100000,
        'tokens_used' => 45000,
        'is_enabled' => true,
    ]);

    $this->actingAs($superadmin)
        ->patchJson("http://presentify.test/ai-quotas/{$tenant->id}", [
            'period_month' => $periodMonth,
            'monthly_token_limit' => 300000,
            'is_enabled' => false,
            'reset_usage' => true,
        ])
        ->assertOk();

    // 6. Central Role create & update -> central_role.created & central_role.updated
    $this->actingAs($superadmin)
        ->post('http://presentify.test/rbac/roles', [
            'name' => 'auditor_central',
            'menu_ids' => [],
            'menu_action_ids' => [],
            'permission_ids' => [],
        ])
        ->assertRedirect();

    $centralRole = Role::query()->where('name', 'auditor_central')->firstOrFail();

    $this->actingAs($superadmin)
        ->put("http://presentify.test/rbac/roles/{$centralRole->id}", [
            'name' => 'auditor_central_v2',
            'menu_ids' => [],
            'menu_action_ids' => [],
            'permission_ids' => [],
        ])
        ->assertRedirect();

    // 7. Central User create -> central_user.created
    $this->actingAs($superadmin)
        ->post('http://presentify.test/rbac/central-users', [
            'name' => 'Operator Central',
            'email' => 'operator.central@presentify.test',
            'password' => 'PasswordAman123!',
            'password_confirmation' => 'PasswordAman123!',
            'role_ids' => [$centralRole->id],
        ])
        ->assertRedirect();

    // 8. Delete tenant -> tenant.deleted persists even after tenant is removed
    $this->actingAs($superadmin)
        ->deleteJson("http://presentify.test/tenants/{$tenant->id}", [
            'confirmation_slug' => $tenant->slug,
        ])
        ->assertOk();

    $updatedTenantLog = CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_TENANT_UPDATED)
        ->where('tenant_id', $tenant->id)
        ->first();

    expect($updatedTenantLog)->not->toBeNull()
        ->and($updatedTenantLog->actor_user_id)->toBe($superadmin->id)
        ->and($updatedTenantLog->before_json['name'] ?? null)->toBe('Instansi Audit Awal')
        ->and($updatedTenantLog->after_json['name'] ?? null)->toBe('Instansi Audit Baru');

    $quotaLog = CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_AI_QUOTA_UPDATED)
        ->where('tenant_id', $tenant->id)
        ->first();

    expect($quotaLog)->not->toBeNull()
        ->and($quotaLog->before_json['monthly_token_limit'] ?? null)->toBe(100000)
        ->and($quotaLog->before_json['tokens_used'] ?? null)->toBe(45000)
        ->and($quotaLog->after_json['monthly_token_limit'] ?? null)->toBe(300000)
        ->and($quotaLog->after_json['tokens_used'] ?? null)->toBe(0)
        ->and($quotaLog->after_json['is_enabled'] ?? null)->toBeFalse()
        ->and($quotaLog->metadata_json['reset_usage'] ?? null)->toBeTrue();

    expect(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_TENANT_CREATED)->count())->toBe(1)
        ->and(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_TENANT_STATUS_TOGGLED)->count())->toBe(1)
        ->and(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_TENANT_USER_ATTACHED)->count())->toBe(1)
        ->and(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_TENANT_USER_DETACHED)->count())->toBe(1)
        ->and(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_TENANT_DELETED)->count())->toBe(1)
        ->and(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_CENTRAL_ROLE_CREATED)->count())->toBe(1)
        ->and(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_CENTRAL_ROLE_UPDATED)->count())->toBe(1)
        ->and(CentralAuditTrail::query()->where('action', CentralAuditTrail::ACTION_CENTRAL_USER_CREATED)->count())->toBe(1);
});

it('filters Central audit logs by action, tenant, actor, date range, and search term', function (): void {
    $actorA = User::factory()->create(['name' => 'Admin Alpha', 'email' => 'alpha@presentify.test']);
    $actorB = User::factory()->create(['name' => 'Admin Beta', 'email' => 'beta@presentify.test']);
    $service = app(CentralAuditTrailService::class);

    $service->record(
        action: CentralAuditTrail::ACTION_TENANT_CREATED,
        auditableType: Tenant::class,
        auditableId: 'tenant-aaa',
        auditableLabel: 'Dinas Pertanian',
        summary: 'Membuat instansi Dinas Pertanian.',
        tenantId: 'tenant-aaa',
        actorUser: $actorA,
    );

    $service->record(
        action: CentralAuditTrail::ACTION_AI_QUOTA_UPDATED,
        auditableType: AiQuota::class,
        auditableId: '42',
        auditableLabel: 'RSUD Sejahtera',
        summary: 'Menaikkan batas token RSUD Sejahtera.',
        tenantId: 'tenant-bbb',
        actorUser: $actorB,
    );

    $byAction = $service->listLogs(action: CentralAuditTrail::ACTION_AI_QUOTA_UPDATED);
    expect($byAction['summary']['total_filtered'])->toBe(1)
        ->and($byAction['logs'][0]['tenant_id'])->toBe('tenant-bbb');

    $byTenant = $service->listLogs(tenantId: 'tenant-aaa');
    expect($byTenant['summary']['total_filtered'])->toBe(1)
        ->and($byTenant['logs'][0]['actor_user_id'])->toBe($actorA->id);

    $byActor = $service->listLogs(actorUserId: $actorB->id);
    expect($byActor['summary']['total_filtered'])->toBe(1)
        ->and($byActor['logs'][0]['action'])->toBe(CentralAuditTrail::ACTION_AI_QUOTA_UPDATED);

    $bySearch = $service->listLogs(search: 'Pertanian');
    expect($bySearch['summary']['total_filtered'])->toBe(1)
        ->and($bySearch['logs'][0]['auditable_label'])->toBe('Dinas Pertanian');

    $today = now()->toDateString();
    $byDateRange = $service->listLogs(dateFrom: $today, dateTo: $today);
    expect($byDateRange['summary']['total_filtered'])->toBe(2);

    $futureDate = now()->addDays(5)->toDateString();
    $emptyDate = $service->listLogs(dateFrom: $futureDate, dateTo: $futureDate);
    expect($emptyDate['summary']['total_filtered'])->toBe(0);
});

it('enforces central domain isolation, system.audit.view permission, renders Inertia page, and seeds Audit Sistem menu', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $auditMenus = Menu::query()->where('url', '/system-audit')->get();
    expect($auditMenus)->toHaveCount(1)
        ->and($auditMenus->first()->label_name)->toBe('Audit Sistem')
        ->and($auditMenus->first()->route_name)->toBe('central.system-audit.index');

    $slug = 'audui'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Audit UI',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $superadmin = User::factory()->create(['name' => 'Superadmin Auditor']);
    $superadmin->assignRole('superadmin_saas');

    $customAuditor = User::factory()->create(['name' => 'Auditor Khusus']);
    $auditorRole = Role::query()->create(['name' => 'central_sys_auditor', 'guard_name' => 'web']);
    $auditorRole->givePermissionTo(Permission::query()->where('name', 'system.audit.view')->where('guard_name', 'web')->firstOrFail());
    $customAuditor->assignRole($auditorRole);

    $plainUser = User::factory()->create(['name' => 'Pengguna Tanpa Akses']);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $superadmin->id,
        'is_active' => true,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Tenant subdomain must return 404.
    $this->actingAs($superadmin)
        ->withoutMiddleware(ScopeSessions::class)
        ->get("http://{$tenant->slug}.presentify.test/system-audit")
        ->assertNotFound();

    if (tenancy()->initialized) {
        tenancy()->end();
    }
    DB::purge('tenant');

    // Central user without system.audit.view gets 403.
    $this->actingAs($plainUser)
        ->get('http://presentify.test/system-audit')
        ->assertForbidden();

    // Seed an audit event to inspect in UI response.
    app(CentralAuditTrailService::class)->record(
        action: CentralAuditTrail::ACTION_TENANT_UPDATED,
        auditableType: Tenant::class,
        auditableId: $tenant->id,
        auditableLabel: $tenant->name,
        summary: 'Memperbarui profil instansi uji.',
        before: ['name' => 'Lama'],
        after: ['name' => 'Baru'],
        tenantId: $tenant->id,
        actorUser: $superadmin,
    );

    // Custom role with system.audit.view can read JSON endpoint with filters.
    $this->actingAs($customAuditor)
        ->getJson("http://presentify.test/system-audit?action=tenant.updated&tenant_id={$tenant->id}")
        ->assertOk()
        ->assertJsonPath('summary.total_filtered', 1)
        ->assertJsonPath('logs.0.tenant_id', $tenant->id);

    // Superadmin renders Inertia page central/system-audit/index.
    $this->actingAs($superadmin)
        ->get('http://presentify.test/system-audit')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/system-audit/index')
            ->has('logs', 1)
            ->has('summary')
            ->has('action_options')
            ->has('tenant_options')
            ->has('actor_options')
            ->has('filters'));
});
