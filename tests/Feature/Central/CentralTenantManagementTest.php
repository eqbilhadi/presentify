<?php

declare(strict_types=1);

use App\Models\Domain;
use App\Models\Menu;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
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

/**
 * @param  array<int, Tenant>  $createdTenants
 */
function makeManagedTenant(array &$createdTenants, string $slugPrefix, string $name, bool $isActive = true): Tenant
{
    $slug = $slugPrefix.uniqid();
    $tenant = Tenant::create([
        'name' => $name,
        'slug' => $slug,
        'is_active' => $isActive,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

it('enforces central-only domain isolation and granular RBAC permissions on /tenants', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $tenant = makeManagedTenant($createdTenants, 'tiso', 'Instansi Isolasi');

    $superadmin = User::factory()->create(['name' => 'Superadmin Central']);
    $superadmin->assignRole('superadmin_saas');

    $viewer = User::factory()->create(['name' => 'Tenant Viewer']);
    $viewerRole = Role::query()->create(['name' => 'central_tenant_viewer', 'guard_name' => 'web']);
    $viewerRole->givePermissionTo(Permission::query()->where('name', 'tenants.view')->where('guard_name', 'web')->firstOrFail());
    $viewer->assignRole($viewerRole);

    $plainUser = User::factory()->create(['name' => 'Plain User']);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $superadmin->id,
        'is_active' => true,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Tenant subdomain must return 404.
    $this->actingAs($superadmin)
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("http://{$tenant->slug}.presentify.test/tenants")
        ->assertNotFound();

    $this->actingAs($superadmin)
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("http://{$tenant->slug}.presentify.test/tenants", [
            'name' => 'Tidak Boleh',
            'slug' => 'blocked-sub',
            'admin_mode' => 'none',
        ])
        ->assertNotFound();

    if (tenancy()->initialized) {
        tenancy()->end();
    }
    DB::purge('tenant');

    // Plain Central user gets 403 on all actions.
    $this->actingAs($plainUser)
        ->getJson('http://presentify.test/tenants')
        ->assertForbidden();

    $this->actingAs($plainUser)
        ->postJson('http://presentify.test/tenants', [
            'name' => 'Instansi Baru',
            'slug' => 'instansi-baru-test',
            'admin_mode' => 'none',
        ])
        ->assertForbidden();

    // Viewer with only tenants.view can list, but gets 403 on write operations.
    $this->actingAs($viewer)
        ->getJson('http://presentify.test/tenants')
        ->assertOk();

    $this->actingAs($viewer)
        ->postJson('http://presentify.test/tenants', [
            'name' => 'Instansi Baru',
            'slug' => 'instansi-baru-viewer',
            'admin_mode' => 'none',
        ])
        ->assertForbidden();

    $this->actingAs($viewer)
        ->patchJson("http://presentify.test/tenants/{$tenant->id}/toggle-status")
        ->assertForbidden();

    $this->actingAs($viewer)
        ->deleteJson("http://presentify.test/tenants/{$tenant->id}", [
            'confirmation_slug' => $tenant->slug,
        ])
        ->assertForbidden();
});

it('provisions a new tenant with isolated DB, subdomain, and initial admin (create and existing modes)', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Provisioner']);
    $superadmin->assignRole('superadmin_saas');
    $existingCandidate = User::factory()->create(['name' => 'Existing Admin Candidate']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Validation blocks reserved slugs and invalid slug formats.
    $this->actingAs($superadmin)
        ->postJson('http://presentify.test/tenants', [
            'name' => 'Reserved Test',
            'slug' => 'www',
            'admin_mode' => 'none',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['slug']);

    // Mode 1: Create new Admin Tenant user during provisioning.
    $slugA = 'dinas-alpha-'.uniqid();
    $adminEmailA = 'admin.'.$slugA.'@go.id';

    $responseA = $this->actingAs($superadmin)
        ->postJson('http://presentify.test/tenants', [
            'name' => 'Dinas Komunikasi Alpha',
            'slug' => $slugA,
            'contact_email' => 'kontak@'.$slugA.'.go.id',
            'phone' => '021-5551234',
            'tagline' => 'Pelayanan Publik Digital',
            'admin_mode' => 'create',
            'admin_name' => 'Kepala Operator Alpha',
            'admin_email' => $adminEmailA,
            'admin_password' => 'PasswordKuat123!',
        ])
        ->assertCreated()
        ->assertJsonPath('tenant.slug', $slugA)
        ->assertJsonPath('tenant.is_active', true);

    /** @var Tenant $tenantA */
    $tenantA = Tenant::query()->findOrFail($responseA->json('tenant.id'));
    $createdTenants[] = $tenantA;

    expect(Domain::query()->where('tenant_id', $tenantA->id)->where('domain', $slugA)->exists())->toBeTrue();

    /** @var User $createdAdmin */
    $createdAdmin = User::query()->where('email', $adminEmailA)->firstOrFail();
    expect(TenantUser::query()->where('tenant_id', $tenantA->id)->where('user_id', $createdAdmin->id)->where('is_active', true)->exists())->toBeTrue();

    // Verify isolated tenant DB was migrated, seeded, and admin_tenant role assigned.
    tenancy()->initialize($tenantA);
    expect(Role::query()->where('name', 'admin_tenant')->exists())->toBeTrue()
        ->and($createdAdmin->fresh()?->hasRole('admin_tenant'))->toBeTrue();
    tenancy()->end();
    DB::purge('tenant');

    // Duplicate slug is rejected.
    $this->actingAs($superadmin)
        ->postJson('http://presentify.test/tenants', [
            'name' => 'Duplikat Alpha',
            'slug' => $slugA,
            'admin_mode' => 'none',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['slug']);

    // Mode 2: Provision with existing global user as Admin Tenant.
    $slugB = 'rsud-beta-'.uniqid();
    $responseB = $this->actingAs($superadmin)
        ->postJson('http://presentify.test/tenants', [
            'name' => 'RSUD Harapan Beta',
            'slug' => $slugB,
            'admin_mode' => 'existing',
            'admin_user_id' => $existingCandidate->id,
        ])
        ->assertCreated()
        ->assertJsonPath('tenant.slug', $slugB);

    /** @var Tenant $tenantB */
    $tenantB = Tenant::query()->findOrFail($responseB->json('tenant.id'));
    $createdTenants[] = $tenantB;

    expect(TenantUser::query()->where('tenant_id', $tenantB->id)->where('user_id', $existingCandidate->id)->exists())->toBeTrue();

    tenancy()->initialize($tenantB);
    expect($existingCandidate->fresh()?->hasRole('admin_tenant'))->toBeTrue();
    tenancy()->end();
    DB::purge('tenant');
});

it('lists, filters, updates, suspends, manages tenant users, and safely deletes a tenant', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Ops']);
    $superadmin->assignRole('superadmin_saas');
    $memberUser = User::factory()->create(['name' => 'Verifikator Instansi']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $activeTenant = makeManagedTenant($createdTenants, 'tact', 'Balai Riset Aktif', true);
    $suspendedTenant = makeManagedTenant($createdTenants, 'tsus', 'Klinik Nonaktif', false);

    // Listing & summary metrics.
    $this->actingAs($superadmin)
        ->getJson('http://presentify.test/tenants')
        ->assertOk()
        ->assertJsonPath('summary.total_tenants', 2)
        ->assertJsonPath('summary.active_tenants', 1)
        ->assertJsonPath('summary.suspended_tenants', 1)
        ->assertJsonCount(2, 'tenants');

    // Status & search filters.
    $this->actingAs($superadmin)
        ->getJson('http://presentify.test/tenants?status=suspended')
        ->assertOk()
        ->assertJsonCount(1, 'tenants')
        ->assertJsonPath('tenants.0.id', $suspendedTenant->id);

    $this->actingAs($superadmin)
        ->getJson('http://presentify.test/tenants?search=Balai')
        ->assertOk()
        ->assertJsonCount(1, 'tenants')
        ->assertJsonPath('tenants.0.id', $activeTenant->id);

    // Update profile fields.
    $this->actingAs($superadmin)
        ->putJson("http://presentify.test/tenants/{$activeTenant->id}", [
            'name' => 'Balai Riset Nasional',
            'contact_email' => 'baru@balairiset.go.id',
            'phone' => '022-777888',
            'tagline' => 'Presensi Terpadu',
        ])
        ->assertOk()
        ->assertJsonPath('tenant.name', 'Balai Riset Nasional')
        ->assertJsonPath('tenant.slug', $activeTenant->slug);

    // Toggle status (suspend then re-activate).
    $this->actingAs($superadmin)
        ->patchJson("http://presentify.test/tenants/{$activeTenant->id}/toggle-status")
        ->assertOk()
        ->assertJsonPath('tenant.is_active', false);

    $this->actingAs($superadmin)
        ->patchJson("http://presentify.test/tenants/{$activeTenant->id}/toggle-status")
        ->assertOk()
        ->assertJsonPath('tenant.is_active', true);

    // Attach global user with verifier role in tenant DB.
    $this->actingAs($superadmin)
        ->postJson("http://presentify.test/tenants/{$activeTenant->id}/users", [
            'user_id' => $memberUser->id,
            'role' => 'verifier',
        ])
        ->assertCreated()
        ->assertJsonPath('mapping.user_id', $memberUser->id);

    tenancy()->initialize($activeTenant);
    expect($memberUser->fresh()?->hasRole('verifier'))->toBeTrue();
    tenancy()->end();
    DB::purge('tenant');

    // Detach global user revokes mapping and tenant roles.
    $this->actingAs($superadmin)
        ->deleteJson("http://presentify.test/tenants/{$activeTenant->id}/users/{$memberUser->id}")
        ->assertOk();

    expect(TenantUser::query()->where('tenant_id', $activeTenant->id)->where('user_id', $memberUser->id)->exists())->toBeFalse();

    tenancy()->initialize($activeTenant);
    expect($memberUser->fresh()?->roles()->count())->toBe(0);
    tenancy()->end();
    DB::purge('tenant');

    // Safe deletion blocks wrong confirmation_slug and deletes on exact match.
    $this->actingAs($superadmin)
        ->deleteJson("http://presentify.test/tenants/{$suspendedTenant->id}", [
            'confirmation_slug' => 'salah-slug',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['confirmation_slug']);

    $this->actingAs($superadmin)
        ->deleteJson("http://presentify.test/tenants/{$suspendedTenant->id}", [
            'confirmation_slug' => $suspendedTenant->slug,
        ])
        ->assertOk();

    expect(Tenant::query()->where('id', $suspendedTenant->id)->exists())->toBeFalse()
        ->and(Domain::query()->where('tenant_id', $suspendedTenant->id)->exists())->toBeFalse();
});

it('renders the central tenant management Inertia page and wires Manajemen Tenant menu route_name', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $menu = Menu::query()->where('url', '/tenants')->first();
    expect($menu)->not->toBeNull()
        ->and($menu->route_name)->toBe('central.tenants.index');

    $superadmin = User::factory()->create(['name' => 'Superadmin UI']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tenant = makeManagedTenant($createdTenants, 'tui', 'Instansi Uji UI');

    $this->actingAs($superadmin)
        ->get('http://presentify.test/tenants')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/tenants/index')
            ->where('summary.total_tenants', 1)
            ->has('tenants', 1)
            ->where('tenants.0.id', $tenant->id)
            ->has('available_users')
            ->has('filters'));
});
