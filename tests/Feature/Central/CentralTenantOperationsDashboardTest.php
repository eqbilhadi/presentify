<?php

declare(strict_types=1);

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

it('enforces Central domain isolation and permission:tenants.view on /dashboard/tenants', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $plainUser = User::factory()->create(['name' => 'Central Tanpa Izin']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Guest redirected to Central login.
    $this->get('http://presentify.test/dashboard/tenants')
        ->assertRedirect('http://presentify.test/login');

    // Authenticated Central user without tenants.view receives 403.
    $this->actingAs($plainUser)
        ->get('http://presentify.test/dashboard/tenants')
        ->assertForbidden();

    // Tenant subdomain receives 404 because route lives under routes/central/.
    $slug = 'topiso'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Isolasi Ops',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $plainUser->id,
        'is_active' => true,
    ]);

    $this->actingAs($plainUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->get("http://{$tenant->slug}.presentify.test/dashboard/tenants")
        ->assertNotFound();
});

it('aggregates tenant operations metrics, top users chart, provisioning breakdown, and table filters accurately', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Ops']);
    $superadmin->assignRole('superadmin_saas');
    $userA = User::factory()->create(['name' => 'Pegawai Alpha 1']);
    $userB = User::factory()->create(['name' => 'Pegawai Alpha 2']);
    $userC = User::factory()->create(['name' => 'Pegawai Beta 1']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // 1. Operational tenant created this month with 2 domains and 2 active users.
    $slugAlpha = 'opsalpha'.uniqid();
    $tenantAlpha = Tenant::create([
        'name' => 'Dinas Kesehatan Alpha',
        'slug' => $slugAlpha,
        'is_active' => true,
    ]);
    $tenantAlpha->domains()->create(['domain' => $slugAlpha]);
    $tenantAlpha->domains()->create(['domain' => $slugAlpha.'-alt']);
    $createdTenants[] = $tenantAlpha;

    TenantUser::create([
        'tenant_id' => $tenantAlpha->id,
        'user_id' => $userA->id,
        'is_active' => true,
        'last_accessed_at' => now()->subHour(),
    ]);
    TenantUser::create([
        'tenant_id' => $tenantAlpha->id,
        'user_id' => $userB->id,
        'is_active' => true,
        'last_accessed_at' => now()->subMinutes(10),
    ]);

    // 2. Onboarding tenant created this month with 1 domain and 0 active users.
    $slugOnboarding = 'opsonb'.uniqid();
    $tenantOnboarding = Tenant::create([
        'name' => 'RSUD Onboarding',
        'slug' => $slugOnboarding,
        'is_active' => true,
    ]);
    $tenantOnboarding->domains()->create(['domain' => $slugOnboarding]);
    $createdTenants[] = $tenantOnboarding;

    // 3. Suspended tenant created last month with 1 domain and 1 active mapping.
    $slugSuspended = 'opssus'.uniqid();
    $tenantSuspended = Tenant::create([
        'name' => 'Sekolah Suspended',
        'slug' => $slugSuspended,
        'is_active' => false,
    ]);
    $tenantSuspended->domains()->create(['domain' => $slugSuspended]);
    $createdTenants[] = $tenantSuspended;
    DB::table('sys_tenants')
        ->where('id', $tenantSuspended->id)
        ->update(['created_at' => now()->subMonth()]);

    TenantUser::create([
        'tenant_id' => $tenantSuspended->id,
        'user_id' => $userC->id,
        'is_active' => true,
    ]);

    // 4. Tenant missing domain created this month.
    $slugNoDomain = 'opsnodom'.uniqid();
    $tenantNoDomain = Tenant::create([
        'name' => 'Klinik Tanpa Domain',
        'slug' => $slugNoDomain,
        'is_active' => true,
    ]);
    $createdTenants[] = $tenantNoDomain;

    $this->actingAs($superadmin)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/tenants')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/dashboards/tenant-operations')
            ->where('metrics.total_tenants', 4)
            ->where('metrics.new_tenants_this_month', 3)
            ->where('metrics.new_tenants_prev_month', 1)
            ->where('metrics.new_tenants_trend_percent', 200)
            ->where('metrics.total_domains', 4)
            ->where('metrics.operational_tenants', 1)
            ->where('metrics.onboarding_tenants', 1)
            ->where('metrics.missing_domain_tenants', 1)
            ->where('metrics.suspended_tenants', 1)
            ->where('metrics.total_mapped_users', 3)
            ->where('metrics.avg_users_per_tenant', 0.8)
            ->has('top_tenants_by_users', 4)
            ->where('top_tenants_by_users.0.tenant_id', $tenantAlpha->id)
            ->where('top_tenants_by_users.0.active_users_count', 2)
            ->where('top_tenants_by_users.1.tenant_id', $tenantSuspended->id)
            ->where('top_tenants_by_users.1.active_users_count', 1)
            ->has('provisioning_breakdown', 4)
            ->has('tenants', 4)
            ->has('available_users', 4));

    // Filter by status=onboarding includes both onboarding and missing_domain rows.
    $this->actingAs($superadmin)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/tenants?status=onboarding')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.status', 'onboarding')
            ->has('tenants', 2));

    // Search narrows by tenant name.
    $this->actingAs($superadmin)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/tenants?search=Kesehatan')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.search', 'Kesehatan')
            ->has('tenants', 1)
            ->where('tenants.0.id', $tenantAlpha->id)
            ->where('tenants.0.lifecycle_status', 'operational')
            ->where('tenants.0.domains_count', 2));
});
