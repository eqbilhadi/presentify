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
            ->has('recent_tenants', 0)
            ->has('near_limit_tenants', 0)
            ->has('recent_audits', 0));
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
