<?php

declare(strict_types=1);

use App\Models\CentralAuditTrail;
use App\Models\OtpToken;
use App\Models\SsoToken;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Central\CentralAuditTrailService;
use Database\Seeders\CentralMenuSeeder;
use Database\Seeders\CentralRolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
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

it('enforces Central domain isolation and permission:system.audit.view on /dashboard/security-audit', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $plainUser = User::factory()->create(['name' => 'Central Tanpa Izin Audit']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->get('http://presentify.test/dashboard/security-audit')
        ->assertRedirect('http://presentify.test/login');

    $this->actingAs($plainUser)
        ->get('http://presentify.test/dashboard/security-audit')
        ->assertForbidden();

    $slug = 'seciso'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Isolasi Keamanan',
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
        ->get("http://{$tenant->slug}.presentify.test/dashboard/security-audit")
        ->assertNotFound();
});

it('aggregates audit volume, OTP/SSO outcomes, and Central admin 2FA/Passkey posture accurately', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    // Admin 1: Strong posture (2FA confirmed + 1 Passkey).
    $adminStrong = User::factory()->create(['name' => 'Admin Kuat']);
    $adminStrong->forceFill([
        'two_factor_secret' => 'encrypted-secret',
        'two_factor_confirmed_at' => now()->subDays(3),
    ])->save();
    $adminStrong->assignRole('superadmin_saas');

    DB::table('passkeys')->insert([
        'user_id' => $adminStrong->id,
        'name' => 'MacBook Touch ID',
        'credential_id' => 'cred-'.Str::random(16),
        'credential' => json_encode(['id' => 'cred-1'], JSON_THROW_ON_ERROR),
        'last_used_at' => now()->subHours(2),
        'created_at' => now()->subDays(2),
        'updated_at' => now()->subHours(2),
    ]);

    // Admin 2: Partial posture (Passkey only, no 2FA).
    $adminPartial = User::factory()->create(['name' => 'Admin Parsial']);
    $adminPartial->assignRole('superadmin_saas');

    DB::table('passkeys')->insert([
        'user_id' => $adminPartial->id,
        'name' => 'YubiKey 5',
        'credential_id' => 'cred-'.Str::random(16),
        'credential' => json_encode(['id' => 'cred-2'], JSON_THROW_ON_ERROR),
        'last_used_at' => null,
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ]);

    // Admin 3: At-risk posture (neither 2FA nor Passkey).
    $adminAtRisk = User::factory()->create(['name' => 'Admin Rentan']);
    $adminAtRisk->assignRole('superadmin_saas');

    // Non-admin user must NOT be counted in Central admin posture metrics.
    $regularUser = User::factory()->create(['name' => 'User Non-Admin']);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $slug = 'secaud'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Audit Keamanan',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $auditService = app(CentralAuditTrailService::class);
    $auditService->record(
        action: CentralAuditTrail::ACTION_TENANT_CREATED,
        auditableType: Tenant::class,
        auditableId: $tenant->id,
        auditableLabel: $tenant->name,
        summary: 'Membuat instansi baru.',
        tenantId: $tenant->id,
        actorUser: $adminStrong,
    );
    $auditService->record(
        action: CentralAuditTrail::ACTION_IMPERSONATION_STARTED,
        auditableType: Tenant::class,
        auditableId: $tenant->id,
        auditableLabel: $tenant->name,
        summary: 'Memulai sesi dukungan.',
        tenantId: $tenant->id,
        actorUser: $adminStrong,
    );
    $auditService->record(
        action: CentralAuditTrail::ACTION_QUEUE_RETRIED,
        auditableType: 'failed_jobs',
        auditableId: 'job-1',
        auditableLabel: 'AnalyzeAttendanceFraudJob',
        summary: 'Mengulang job gagal.',
        actorUser: $adminStrong,
    );

    // OTP tokens: 2 verified, 1 expired unused -> 66.7% success rate.
    OtpToken::query()->create([
        'user_id' => $adminStrong->id,
        'token_hash' => hash('sha256', '111111'),
        'expires_at' => now()->addMinutes(5),
        'used_at' => now()->subMinutes(1),
    ]);
    OtpToken::query()->create([
        'user_id' => $regularUser->id,
        'token_hash' => hash('sha256', '222222'),
        'expires_at' => now()->addMinutes(5),
        'used_at' => now()->subMinutes(2),
    ]);
    OtpToken::query()->create([
        'user_id' => $regularUser->id,
        'token_hash' => hash('sha256', '333333'),
        'expires_at' => now()->subMinutes(10),
        'used_at' => null,
    ]);

    // SSO tokens: 1 regular exchanged, 1 impersonation exchanged, 1 expired unused.
    SsoToken::query()->create([
        'token_hash' => hash('sha256', 'sso-1'),
        'user_id' => $regularUser->id,
        'target_tenant_id' => $tenant->id,
        'expires_at' => now()->addMinute(),
        'used_at' => now(),
    ]);
    SsoToken::query()->create([
        'token_hash' => hash('sha256', 'sso-2'),
        'user_id' => $regularUser->id,
        'target_tenant_id' => $tenant->id,
        'impersonated_by_user_id' => $adminStrong->id,
        'impersonation_reason' => 'Investigasi presensi',
        'expires_at' => now()->addMinute(),
        'used_at' => now(),
    ]);
    SsoToken::query()->create([
        'token_hash' => hash('sha256', 'sso-3'),
        'user_id' => $regularUser->id,
        'target_tenant_id' => $tenant->id,
        'expires_at' => now()->subMinutes(2),
        'used_at' => null,
    ]);

    $this->actingAs($adminStrong)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/security-audit')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/dashboards/security-audit')
            ->where('range', '14d')
            ->where('metrics.sensitive_actions_24h', 3)
            ->where('metrics.audit_events_in_range', 3)
            ->where('metrics.impersonation_sessions_in_range', 1)
            ->where('metrics.otp_total', 3)
            ->where('metrics.otp_verified', 2)
            ->where('metrics.otp_expired_unused', 1)
            ->where('metrics.otp_success_rate_percent', 66.7)
            ->where('metrics.sso_total', 3)
            ->where('metrics.sso_exchanged', 2)
            ->where('metrics.sso_expired_unused', 1)
            ->where('metrics.sso_impersonation_count', 1)
            ->where('metrics.central_admins_total', 3)
            ->where('metrics.admins_with_2fa', 1)
            ->where('metrics.admins_with_passkeys', 2)
            ->where('metrics.admins_with_mfa', 2)
            ->where('metrics.mfa_adoption_percent', 66.7)
            ->has('audit_volume_series', 14)
            ->has('auth_failures_series', 14)
            ->has('recent_audits', 3)
            ->has('admin_security_posture', 3)
            // At-risk admin is sorted first so operators prioritize MFA onboarding.
            ->where('admin_security_posture.0.user_id', $adminAtRisk->id)
            ->where('admin_security_posture.0.posture_status', 'at_risk')
            ->where('admin_security_posture.1.user_id', $adminPartial->id)
            ->where('admin_security_posture.1.posture_status', 'partial')
            ->where('admin_security_posture.2.user_id', $adminStrong->id)
            ->where('admin_security_posture.2.posture_status', 'strong'));

    $this->actingAs($adminStrong)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/security-audit?range=7d')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', '7d')
            ->has('audit_volume_series', 7)
            ->has('auth_failures_series', 7));
});
