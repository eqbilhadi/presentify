<?php

declare(strict_types=1);

use App\Models\AiQuota;
use App\Models\AiUsageLog;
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

it('enforces Central domain isolation and permission:dashboard.ai.view on /dashboard/ai-analytics', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $plainUser = User::factory()->create(['name' => 'Central Tanpa Izin AI']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->get('http://presentify.test/dashboard/ai-analytics')
        ->assertRedirect('http://presentify.test/login');

    $this->actingAs($plainUser)
        ->get('http://presentify.test/dashboard/ai-analytics')
        ->assertForbidden();

    $slug = 'aiiso'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Isolasi AI',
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
        ->get("http://{$tenant->slug}.presentify.test/dashboard/ai-analytics")
        ->assertNotFound();
});

it('aggregates AI metrics per feature, driver latency, top consuming tenants, error logs, and respects date range filters', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin AI']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $slugAlpha = 'aialpha'.uniqid();
    $tenantAlpha = Tenant::create([
        'name' => 'Instansi AI Alpha',
        'slug' => $slugAlpha,
        'is_active' => true,
    ]);
    $tenantAlpha->domains()->create(['domain' => $slugAlpha]);
    $createdTenants[] = $tenantAlpha;

    $slugBeta = 'aibeta'.uniqid();
    $tenantBeta = Tenant::create([
        'name' => 'Instansi AI Beta',
        'slug' => $slugBeta,
        'is_active' => true,
    ]);
    $tenantBeta->domains()->create(['domain' => $slugBeta]);
    $createdTenants[] = $tenantBeta;

    $periodMonth = now()->format('Y-m');

    // Alpha at 92% (>85% threshold -> counted in tenants_over_85_count).
    AiQuota::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'period_month' => $periodMonth,
        'monthly_token_limit' => 100000,
        'tokens_used' => 92000,
        'is_enabled' => true,
    ]);

    // Beta at 40% (below 85%).
    AiQuota::query()->create([
        'tenant_id' => $tenantBeta->id,
        'period_month' => $periodMonth,
        'monthly_token_limit' => 100000,
        'tokens_used' => 40000,
        'is_enabled' => true,
    ]);

    // Recent logs (within 7d): Command Bar (gemini), OCR (gemini, failed), Fraud (mock, quota_exceeded).
    AiUsageLog::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_COMMAND_BAR,
        'model' => 'gemini-2.0-flash',
        'prompt_tokens' => 600,
        'completion_tokens' => 400,
        'latency_ms' => 400,
        'status' => AiUsageLog::STATUS_SUCCESS,
    ]);

    AiUsageLog::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_OCR_DOCUMENT,
        'model' => 'gemini-2.0-flash',
        'prompt_tokens' => 300,
        'completion_tokens' => 0,
        'latency_ms' => 800,
        'status' => AiUsageLog::STATUS_FAILED,
        'error_message' => 'Upstream Gemini 503',
    ]);

    AiUsageLog::query()->create([
        'tenant_id' => $tenantBeta->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_FRAUD_SCORING,
        'model' => 'mock-deterministic-v1',
        'prompt_tokens' => 0,
        'completion_tokens' => 0,
        'latency_ms' => 50,
        'status' => AiUsageLog::STATUS_QUOTA_EXCEEDED,
        'error_message' => 'Kuota token bulanan habis',
    ]);

    // Older log (15 days ago -> included in 30d, excluded in 7d).
    $oldLog = AiUsageLog::query()->create([
        'tenant_id' => $tenantBeta->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_COMMAND_BAR,
        'model' => 'gpt-4o-mini',
        'prompt_tokens' => 1000,
        'completion_tokens' => 500,
        'latency_ms' => 350,
        'status' => AiUsageLog::STATUS_SUCCESS,
    ]);
    DB::table('sys_ai_usage_logs')
        ->where('id', $oldLog->id)
        ->update(['created_at' => now()->subDays(15)]);

    // Default 30d range includes all 4 logs.
    $this->actingAs($superadmin)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/ai-analytics')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/dashboards/ai-analytics')
            ->where('range', '30d')
            ->where('metrics.total_requests', 4)
            ->where('metrics.success_requests', 2)
            ->where('metrics.total_tokens', 2800)
            ->where('metrics.tenants_over_85_count', 1)
            ->where('metrics.error_and_rate_limit_count', 2)
            ->where('metrics.failed_requests_count', 1)
            ->where('metrics.quota_exceeded_count', 1)
            ->where('metrics.avg_latency_ms', 400)
            ->has('daily_usage_series', 30)
            ->has('feature_breakdown', 4)
            ->where('feature_breakdown.0.feature', AiUsageLog::FEATURE_COMMAND_BAR)
            ->where('feature_breakdown.0.requests', 2)
            ->where('feature_breakdown.0.tokens', 2500)
            ->has('driver_latency', 3)
            ->where('driver_latency.0.driver', 'gemini')
            ->where('driver_latency.0.avg_latency_ms', 600)
            ->has('top_consuming_tenants', 2)
            ->where('top_consuming_tenants.0.tenant_id', $tenantAlpha->id)
            ->where('top_consuming_tenants.0.usage_percent', 92)
            ->has('recent_error_logs', 2));

    // 7d range excludes the 15-day-old log cleanly.
    $this->actingAs($superadmin)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/ai-analytics?range=7d')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', '7d')
            ->where('metrics.total_requests', 3)
            ->where('metrics.total_tokens', 1300)
            ->has('daily_usage_series', 7)
            ->has('driver_latency', 2)
            ->has('recent_error_logs', 2));
});
