<?php

declare(strict_types=1);

use App\Models\CentralAuditTrail;
use App\Models\SsoToken;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Auth\SsoService;
use App\Services\Central\CentralTenantManagementService;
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

it('isolates /tenants/{tenant}/impersonate from tenant subdomains and enforces permission:tenants.manage', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);

    $plainUser = User::factory()->create(['name' => 'Central Non-Manager']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $slug = 'impiso'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Isolasi Dukungan',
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

    // Central user without tenants.manage receives 403.
    $this->actingAs($plainUser)
        ->post("http://presentify.test/tenants/{$tenant->id}/impersonate", [
            'reason' => 'Memeriksa kendala login pegawai',
        ])
        ->assertForbidden();

    // Tenant subdomain receives 404 because route lives under routes/central/.
    $this->actingAs($plainUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->post("http://{$tenant->slug}.presentify.test/tenants/{$tenant->id}/impersonate", [
            'reason' => 'Memeriksa kendala login pegawai',
        ])
        ->assertNotFound();
});

it('rejects impersonation when tenant is suspended or has no active admin_tenant', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Dukungan']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tenantService = app(CentralTenantManagementService::class);

    // 1. Suspended tenant must be rejected.
    $suspendedTenant = $tenantService->createTenant([
        'name' => 'Instansi Suspend Dukungan',
        'slug' => 'impsusp'.uniqid(),
        'is_active' => false,
        'admin_mode' => 'none',
    ]);
    $createdTenants[] = $suspendedTenant;

    $this->actingAs($superadmin)
        ->postJson("http://presentify.test/tenants/{$suspendedTenant->id}/impersonate", [
            'reason' => 'Coba masuk saat instansi nonaktif',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tenant']);

    // 2. Active tenant with only a non-admin member must be rejected when no target_user_id is specified.
    $noAdminTenant = $tenantService->createTenant([
        'name' => 'Instansi Tanpa Admin',
        'slug' => 'impnoadm'.uniqid(),
        'is_active' => true,
        'admin_mode' => 'none',
    ]);
    $createdTenants[] = $noAdminTenant;

    $memberOnly = User::factory()->create(['name' => 'Pegawai Biasa']);
    $tenantService->attachUser($noAdminTenant, $memberOnly, 'member', true);

    $this->actingAs($superadmin)
        ->postJson("http://presentify.test/tenants/{$noAdminTenant->id}/impersonate", [
            'reason' => 'Coba masuk tanpa admin aktif',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['target_user_id']);

    // 3. Too-short reason fails validation.
    $this->actingAs($superadmin)
        ->postJson("http://presentify.test/tenants/{$noAdminTenant->id}/impersonate", [
            'reason' => 'cek',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reason']);

    expect(SsoToken::query()->count())->toBe(0);
    expect(CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_IMPERSONATION_STARTED)
        ->count())->toBe(0);
});

it('completes audited one-time SSO impersonation, exposes Inertia banner prop, and leaves cleanly to Central', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create([
        'name' => 'Superadmin Bantuan',
        'email' => 'support-superadmin@presentify.test',
    ]);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tenantAdmin = User::factory()->create([
        'name' => 'Admin Instansi Nusantara',
        'email' => 'admin@nusantara.test',
    ]);

    $tenantService = app(CentralTenantManagementService::class);
    $tenant = $tenantService->createTenant([
        'name' => 'Instansi Nusantara',
        'slug' => 'impnusa'.uniqid(),
        'is_active' => true,
        'admin_mode' => 'existing',
        'admin_user_id' => $tenantAdmin->id,
    ]);
    $createdTenants[] = $tenant;

    $reason = 'Tiket #402: Verifikasi pengaturan shift dan zona presensi';

    // Step 1: Superadmin initiates impersonation from Central.
    $response = $this->actingAs($superadmin)
        ->postJson("http://presentify.test/tenants/{$tenant->id}/impersonate", [
            'reason' => $reason,
        ])
        ->assertOk()
        ->assertJsonPath('target_user.id', $tenantAdmin->id)
        ->assertJsonPath('target_user.email', $tenantAdmin->email);

    $callbackUrl = (string) $response->json('callback_url');
    expect($callbackUrl)->toStartWith("http://{$tenant->slug}.presentify.test/sso/callback?token=");

    // Verify SsoToken stores impersonation metadata.
    $ssoToken = SsoToken::query()->first();
    expect($ssoToken)->not->toBeNull();
    expect($ssoToken?->user_id)->toBe($tenantAdmin->id);
    expect($ssoToken?->target_tenant_id)->toBe($tenant->id);
    expect($ssoToken?->impersonated_by_user_id)->toBe($superadmin->id);
    expect($ssoToken?->impersonation_reason)->toBe($reason);

    // Verify immutable Central audit log recorded.
    $audit = CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_IMPERSONATION_STARTED)
        ->where('tenant_id', $tenant->id)
        ->first();

    expect($audit)->not->toBeNull();
    expect($audit?->actor_user_id)->toBe($superadmin->id);
    expect($audit?->after_json['target_user_id'] ?? null)->toBe($tenantAdmin->id);
    expect($audit?->after_json['reason'] ?? null)->toBe($reason);

    // Step 2: Consume one-time callback token on tenant subdomain.
    $this->get($callbackUrl)
        ->assertRedirect('/dashboard');

    // Token must be deleted immediately so replay fails.
    expect(SsoToken::query()->count())->toBe(0);
    $this->get($callbackUrl)->assertForbidden();

    // Step 3: Tenant dashboard receives auth.impersonation shared prop for the banner.
    $this->get("http://{$tenant->slug}.presentify.test/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('auth.user.id', $tenantAdmin->id)
            ->where('auth.impersonation.actor_user_id', $superadmin->id)
            ->where('auth.impersonation.actor_name', $superadmin->name)
            ->where('auth.impersonation.target_user_id', $tenantAdmin->id)
            ->where('auth.impersonation.reason', $reason));

    // Step 4: Leaving impersonation logs out the tenant session and returns to Central /tenants.
    $leaveResponse = $this->post("http://{$tenant->slug}.presentify.test/sso/impersonation/leave");
    $leaveResponse->assertRedirect('http://presentify.test/tenants');
    expect(session()->has(SsoService::IMPERSONATION_SESSION_KEY))->toBeFalse();
    $this->assertGuest('web');
});

it('keeps auth.impersonation null on regular non-impersonated SSO login', function () use (&$createdTenants): void {
    $tenantAdmin = User::factory()->create(['name' => 'Admin Normal']);

    $tenantService = app(CentralTenantManagementService::class);
    $tenant = $tenantService->createTenant([
        'name' => 'Instansi Normal SSO',
        'slug' => 'impnorm'.uniqid(),
        'is_active' => true,
        'admin_mode' => 'existing',
        'admin_user_id' => $tenantAdmin->id,
    ]);
    $createdTenants[] = $tenant;

    $callbackUrl = app(SsoService::class)->createCallbackUrl($tenantAdmin, $tenant);

    $this->get($callbackUrl)->assertRedirect('/dashboard');

    $this->get("http://{$tenant->slug}.presentify.test/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('auth.user.id', $tenantAdmin->id)
            ->where('auth.impersonation', null));
});
