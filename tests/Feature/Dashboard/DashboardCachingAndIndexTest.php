<?php

declare(strict_types=1);

use App\Models\AiUsageLog;
use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\Dashboard\DashboardCacheService;
use App\Services\Tenant\Dashboard\UnitAnalyticsDashboardService;
use Database\Seeders\CentralRolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');
    Cache::flush();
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
function createTenantForCacheTest(array &$createdTenants, string $prefix = 'tcache'): Tenant
{
    $slug = $prefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

it('isolates dashboard cache keys by tenant context and supports versioned invalidation', function () use (&$createdTenants): void {
    $tenantA = createTenantForCacheTest($createdTenants, 'tca');
    $tenantB = createTenantForCacheTest($createdTenants, 'tcb');
    $cache = app(DashboardCacheService::class);

    $centralKey = $cache->buildKey('unit_analytics', ['month' => '2026-12']);

    tenancy()->initialize($tenantA);
    try {
        $keyA = $cache->buildKey('unit_analytics', ['month' => '2026-12']);
        $valA = $cache->remember('unit_analytics', ['month' => '2026-12'], 180, static fn (): string => 'data-A');
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    tenancy()->initialize($tenantB);
    try {
        $keyB = $cache->buildKey('unit_analytics', ['month' => '2026-12']);
        $valB = $cache->remember('unit_analytics', ['month' => '2026-12'], 180, static fn (): string => 'data-B');
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    expect($centralKey)->toContain('dashboard:central:')
        ->and($keyA)->toContain('dashboard:tenant:'.$tenantA->getTenantKey())
        ->and($keyB)->toContain('dashboard:tenant:'.$tenantB->getTenantKey())
        ->and($keyA)->not->toBe($keyB)
        ->and($valA)->toBe('data-A')
        ->and($valB)->toBe('data-B');

    // Invalidation bumps version for tenantA only
    tenancy()->initialize($tenantA);
    try {
        $cache->invalidate('unit_analytics');
        $refreshedA = $cache->remember('unit_analytics', ['month' => '2026-12'], 180, static fn (): string => 'data-A-v2');
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    expect($refreshedA)->toBe('data-A-v2');
});

it('serves cached Central AI Analytics payload and bypasses cache on manual refresh=1', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $tenant = createTenantForCacheTest($createdTenants, 'tcai');

    $superadmin = User::factory()->create();
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $centralHost = "http://{$baseDomain}";

    // Warm cache with 0 logs
    $this->withoutVite()
        ->actingAs($superadmin)
        ->get("{$centralHost}/dashboard/ai-analytics?range=30d")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('metrics.total_requests', 0)
        );

    // Insert a new AI usage log directly
    AiUsageLog::query()->create([
        'tenant_id' => $tenant->getTenantKey(),
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_COMMAND_BAR,
        'model' => 'mock-ai',
        'prompt_tokens' => 120,
        'completion_tokens' => 80,
        'latency_ms' => 240,
        'status' => AiUsageLog::STATUS_SUCCESS,
    ]);

    // Without refresh=1, short-TTL cache serves previous snapshot (0)
    $this->withoutVite()
        ->actingAs($superadmin)
        ->get("{$centralHost}/dashboard/ai-analytics?range=30d")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('metrics.total_requests', 0)
        );

    // With refresh=1 (manual Refresh Data button), cache is bypassed and fresh data (1) is returned
    $this->withoutVite()
        ->actingAs($superadmin)
        ->get("{$centralHost}/dashboard/ai-analytics?range=30d&refresh=1")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('metrics.total_requests', 1)
        );
});

it('serves cached Tenant Unit Analytics payload and bypasses cache on manual refresh=1', function () use (&$createdTenants): void {
    $tenant = createTenantForCacheTest($createdTenants, 'tcunit');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";
    $month = '2026-10';

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);
        $adminUser = User::factory()->create(['name' => 'Admin Cache']);
        $adminUser->assignRole('admin_tenant');
        $member = Member::query()->create([
            'global_user_id' => $adminUser->id,
            'name' => 'Admin Cache',
            'nip' => 'ADM-99',
            'unit_id' => $unit->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $service = app(UnitAnalyticsDashboardService::class);

        // Warm short-TTL tenant cache with 0 records
        $initial = $service->getDashboardData($adminUser, $month, 6, null, false);
        expect($initial['metrics']['total_records_in_month'])->toBe(0);

        // Insert a new attendance record
        Attendance::query()->create([
            'member_id' => $member->id,
            'unit_id' => $unit->id,
            'attendance_date' => '2026-10-15',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 480,
            'is_offline_sync' => false,
        ]);

        // Without forceRefresh, short-TTL cache returns previous snapshot (0)
        $cached = $service->getDashboardData($adminUser, $month, 6, null, false);
        expect($cached['metrics']['total_records_in_month'])->toBe(0);

        // With forceRefresh=true (manual Refresh Data), cache is bypassed and returns 1
        $refreshed = $service->getDashboardData($adminUser, $month, 6, null, true);
        expect($refreshed['metrics']['total_records_in_month'])->toBe(1);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // Verify controller accepts ?refresh=1 cleanly over HTTP
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/unit-analytics?month={$month}&months=6&refresh=1")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('metrics.total_records_in_month', 1)
        );
});

it('creates dashboard composite indexes on sys_ai_usage_logs and tenant att_attendances tables', function () use (&$createdTenants): void {
    $centralIndexes = collect(Schema::getIndexes('sys_ai_usage_logs'))->pluck('name')->all();

    expect($centralIndexes)->toContain('sys_ai_usage_logs_created_status_idx')
        ->and($centralIndexes)->toContain('sys_ai_usage_logs_feature_created_idx');

    $tenant = createTenantForCacheTest($createdTenants, 'tcidx');

    tenancy()->initialize($tenant);
    try {
        $tenantIndexes = collect(Schema::getIndexes('att_attendances'))->pluck('name')->all();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    expect($tenantIndexes)->toContain('att_attendances_offline_updated_idx')
        ->and($tenantIndexes)->toContain('att_attendances_unit_date_status_idx');
});
