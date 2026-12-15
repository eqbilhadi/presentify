<?php

declare(strict_types=1);

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\CentralAuditTrail;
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

it('renders executive metrics on Central /dashboard for Superadmin and isolates non-admin users', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Eksekutif']);
    $superadmin->assignRole('superadmin_saas');

    $plainUser = User::factory()->create(['name' => 'Pengguna Biasa']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $slugA = 'dasha'.uniqid();
    $tenantA = Tenant::create([
        'name' => 'Instansi Aktif Alpha',
        'slug' => $slugA,
        'is_active' => true,
    ]);
    $tenantA->domains()->create(['domain' => $slugA]);
    $createdTenants[] = $tenantA;

    $slugB = 'dashb'.uniqid();
    $tenantB = Tenant::create([
        'name' => 'Instansi Suspend Beta',
        'slug' => $slugB,
        'is_active' => false,
    ]);
    $tenantB->domains()->create(['domain' => $slugB]);
    $createdTenants[] = $tenantB;

    TenantUser::create([
        'tenant_id' => $tenantA->id,
        'user_id' => $plainUser->id,
        'is_active' => true,
    ]);

    $periodMonth = now()->format('Y-m');
    AiQuota::query()->create([
        'tenant_id' => $tenantA->id,
        'period_month' => $periodMonth,
        'monthly_token_limit' => 100000,
        'tokens_used' => 90000,
        'is_enabled' => true,
    ]);

    AiUsageLog::query()->create([
        'tenant_id' => $tenantA->id,
        'user_id' => $plainUser->id,
        'feature' => AiUsageLog::FEATURE_COMMAND_BAR,
        'model' => 'mock-deterministic-v1',
        'prompt_tokens' => 500,
        'completion_tokens' => 250,
        'latency_ms' => 100,
        'status' => AiUsageLog::STATUS_SUCCESS,
    ]);

    AiUsageLog::query()->create([
        'tenant_id' => $tenantA->id,
        'user_id' => $plainUser->id,
        'feature' => AiUsageLog::FEATURE_OCR_DOCUMENT,
        'model' => 'mock-deterministic-v1',
        'prompt_tokens' => 0,
        'completion_tokens' => 0,
        'latency_ms' => 50,
        'status' => AiUsageLog::STATUS_FAILED,
        'error_message' => 'Simulated failure',
    ]);

    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => time(),
        'created_at' => time(),
    ]);

    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'RuntimeException: Test',
        'failed_at' => now(),
    ]);

    app(CentralAuditTrailService::class)->record(
        action: CentralAuditTrail::ACTION_TENANT_CREATED,
        auditableType: Tenant::class,
        auditableId: $tenantA->id,
        auditableLabel: $tenantA->name,
        summary: 'Membuat instansi aktif alpha.',
        tenantId: $tenantA->id,
        actorUser: $superadmin,
    );

    // Superadmin receives full executive metrics on central/dashboard.
    $this->actingAs($superadmin)
        ->get('http://presentify.test/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/dashboard')
            ->where('has_platform_access', true)
            ->where('metrics.total_tenants', 2)
            ->where('metrics.active_tenants', 1)
            ->where('metrics.suspended_tenants', 1)
            ->where('metrics.total_users', 2)
            ->where('metrics.active_mapped_users', 1)
            ->where('metrics.ai_tokens_used_month', 90000)
            ->where('metrics.ai_requests_month', 2)
            ->where('metrics.ai_failed_requests_month', 1)
            ->where('metrics.pending_jobs_count', 1)
            ->where('metrics.failed_jobs_count', 1)
            ->where('metrics.audit_today_count', 1)
            ->has('recent_tenants', 2)
            ->has('near_limit_tenants', 1)
            ->where('near_limit_tenants.0.tenant_id', $tenantA->id)
            ->has('recent_audits', 1));

    // Plain user without platform permissions gets safe fallback without leaked metrics.
    $this->actingAs($plainUser)
        ->get('http://presentify.test/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/dashboard')
            ->where('has_platform_access', false)
            ->where('metrics', null)
            ->has('tenant_growth_series', 0)
            ->has('tenant_status_distribution', 0)
            ->has('actionable_alerts', 0)
            ->has('recent_tenants', 0)
            ->has('near_limit_tenants', 0)
            ->has('recent_audits', 0));
});

it('builds accurate weekly and monthly tenant growth time-series, 3-state status distribution, and prioritized actionable alerts', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Analitik']);
    $superadmin->assignRole('superadmin_saas');
    $memberUser = User::factory()->create(['name' => 'Admin Instansi A']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // 1. Operational active tenant created 2 months ago with AI quota at 90% (>85% -> warning alert).
    $slugActive = 'execact'.uniqid();
    $tenantActive = Tenant::create([
        'name' => 'Instansi Operasional',
        'slug' => $slugActive,
        'is_active' => true,
    ]);
    $tenantActive->domains()->create(['domain' => $slugActive]);
    $createdTenants[] = $tenantActive;
    DB::table('sys_tenants')
        ->where('id', $tenantActive->id)
        ->update(['created_at' => now()->subMonths(2)]);

    TenantUser::create([
        'tenant_id' => $tenantActive->id,
        'user_id' => $memberUser->id,
        'is_active' => true,
    ]);

    AiQuota::query()->create([
        'tenant_id' => $tenantActive->id,
        'period_month' => now()->format('Y-m'),
        'monthly_token_limit' => 100000,
        'tokens_used' => 90000,
        'is_enabled' => true,
    ]);

    // 2. Onboarding active tenant with domain but 0 active users, AI quota at 82% (<=85% -> no AI alert, only onboarding warning).
    $slugOnboarding = 'execonb'.uniqid();
    $tenantOnboarding = Tenant::create([
        'name' => 'Instansi Onboarding',
        'slug' => $slugOnboarding,
        'is_active' => true,
    ]);
    $tenantOnboarding->domains()->create(['domain' => $slugOnboarding]);
    $createdTenants[] = $tenantOnboarding;

    AiQuota::query()->create([
        'tenant_id' => $tenantOnboarding->id,
        'period_month' => now()->format('Y-m'),
        'monthly_token_limit' => 100000,
        'tokens_used' => 82000,
        'is_enabled' => true,
    ]);

    // 3. Provisioning-broken tenant without domain (critical provisioning alert) & active -> counts as onboarding.
    $slugBroken = 'execbrk'.uniqid();
    $tenantBroken = Tenant::create([
        'name' => 'Instansi Tanpa Domain',
        'slug' => $slugBroken,
        'is_active' => true,
    ]);
    $createdTenants[] = $tenantBroken;

    // 4. Suspended tenant created 8 months ago (before 6-month window -> contributes to baseline cumulative count).
    $slugSuspended = 'execsus'.uniqid();
    $tenantSuspended = Tenant::create([
        'name' => 'Instansi Suspended Lama',
        'slug' => $slugSuspended,
        'is_active' => false,
    ]);
    $tenantSuspended->domains()->create(['domain' => $slugSuspended]);
    $createdTenants[] = $tenantSuspended;
    DB::table('sys_tenants')
        ->where('id', $tenantSuspended->id)
        ->update(['created_at' => now()->subMonths(8)]);

    // Failed job triggers failed_jobs alert.
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'ai',
        'payload' => '{}',
        'exception' => 'RuntimeException: Timeout',
        'failed_at' => now(),
    ]);

    // Monthly range (default: 6 buckets).
    $this->actingAs($superadmin)
        ->get('http://presentify.test/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/dashboard')
            ->where('growth_range', 'monthly')
            ->where('metrics.total_tenants', 4)
            ->where('metrics.operational_tenants', 1)
            ->where('metrics.onboarding_tenants', 2)
            ->where('metrics.suspended_tenants', 1)
            ->has('tenant_growth_series', 6)
            ->where('tenant_growth_series.0.cumulative_tenants', 1)
            ->where('tenant_growth_series.5.cumulative_tenants', 4)
            ->where('tenant_growth_series.5.new_tenants', 2)
            ->has('tenant_status_distribution', 3)
            ->where('tenant_status_distribution.0.status', 'active')
            ->where('tenant_status_distribution.0.count', 1)
            ->where('tenant_status_distribution.0.percentage', 25)
            ->where('tenant_status_distribution.1.status', 'onboarding')
            ->where('tenant_status_distribution.1.count', 2)
            ->where('tenant_status_distribution.1.percentage', 50)
            ->where('tenant_status_distribution.2.status', 'suspended')
            ->where('tenant_status_distribution.2.count', 1)
            ->where('tenant_status_distribution.2.percentage', 25)
            ->has('actionable_alerts', 4)
            // Critical provisioning alert (no domain) is sorted first.
            ->where('actionable_alerts.0.severity', 'critical')
            ->where('actionable_alerts.0.category', 'provisioning')
            ->where('actionable_alerts.0.action_target', 'tenants')
            ->where('actionable_alerts', function ($alerts) use ($tenantActive, $tenantOnboarding): bool {
                $ids = collect($alerts)->pluck('id')->all();

                return in_array('failed-jobs-queue', $ids, true)
                    && in_array("ai-quota-{$tenantActive->id}", $ids, true)
                    && ! in_array("ai-quota-{$tenantOnboarding->id}", $ids, true)
                    && in_array("provisioning-users-{$tenantOnboarding->id}", $ids, true);
            }));

    // Weekly range (?growth_range=weekly: 8 buckets).
    $this->actingAs($superadmin)
        ->get('http://presentify.test/dashboard?growth_range=weekly')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('growth_range', 'weekly')
            ->has('tenant_growth_series', 8)
            ->where('tenant_growth_series.7.cumulative_tenants', 4)
            ->where('tenant_growth_series.7.new_tenants', 2));
});

it('keeps rendering the tenant dashboard component on tenant subdomains', function () use (&$createdTenants): void {
    $slug = 'dashten'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Dashboard Tenant',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $user = User::factory()->create(['name' => 'Pegawai Tenant']);
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->withoutMiddleware(ScopeSessions::class)
        ->get("http://{$tenant->slug}.presentify.test/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dashboard'));
});
