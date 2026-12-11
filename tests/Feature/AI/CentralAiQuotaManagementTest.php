<?php

declare(strict_types=1);

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\Menu;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\AI\AiGatewayService;
use App\Services\AI\Exceptions\AiQuotaExceededException;
use Database\Seeders\CentralMenuSeeder;
use Database\Seeders\CentralRolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

/**
 * @param  array<int, Tenant>  $createdTenants
 */
function makeCentralAiQuotaTenant(array &$createdTenants, string $slugPrefix, string $name): Tenant
{
    $slug = $slugPrefix.uniqid();
    $tenant = Tenant::create([
        'name' => $name,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'admin@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

it('enforces central-only domain isolation and RBAC permissions on /ai-quotas', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $tenant = makeCentralAiQuotaTenant($createdTenants, 'aiqiso', 'Instansi Isolasi AI');

    $superadmin = User::factory()->create(['name' => 'Superadmin Central']);
    $superadmin->assignRole('superadmin_saas');

    $viewerOnly = User::factory()->create(['name' => 'Viewer Central']);
    $viewerRole = Role::query()->create(['name' => 'central_ai_viewer', 'guard_name' => 'web']);
    $viewerRole->givePermissionTo(Permission::query()->where('name', 'tenants.view')->where('guard_name', 'web')->firstOrFail());
    $viewerOnly->assignRole($viewerRole);

    $plainUser = User::factory()->create(['name' => 'Pengguna Biasa']);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $superadmin->id,
        'is_active' => true,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Tenant subdomain must return 404 for both GET and PATCH.
    $this->actingAs($superadmin)
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("http://{$tenant->slug}.presentify.test/ai-quotas")
        ->assertNotFound();

    $this->actingAs($superadmin)
        ->withoutMiddleware(ScopeSessions::class)
        ->patchJson("http://{$tenant->slug}.presentify.test/ai-quotas/{$tenant->id}", [
            'monthly_token_limit' => 250000,
            'is_enabled' => true,
        ])
        ->assertNotFound();

    if (tenancy()->initialized) {
        tenancy()->end();
    }
    DB::purge('tenant');

    // Non-authorized Central user gets 403.
    $this->actingAs($plainUser)
        ->getJson('http://presentify.test/ai-quotas')
        ->assertForbidden();

    $this->actingAs($plainUser)
        ->patchJson("http://presentify.test/ai-quotas/{$tenant->id}", [
            'monthly_token_limit' => 250000,
            'is_enabled' => true,
        ])
        ->assertForbidden();

    // Viewer with only tenants.view can read, but gets 403 on PATCH (requires tenants.update).
    $this->actingAs($viewerOnly)
        ->getJson('http://presentify.test/ai-quotas')
        ->assertOk();

    $this->actingAs($viewerOnly)
        ->patchJson("http://presentify.test/ai-quotas/{$tenant->id}", [
            'monthly_token_limit' => 250000,
            'is_enabled' => true,
        ])
        ->assertForbidden();
});

it('aggregates monthly tenant AI quotas, feature metrics, and supports search and log filters', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Monitor']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tenantAlpha = makeCentralAiQuotaTenant($createdTenants, 'aiqa', 'Dinas Pendidikan Alpha');
    $tenantBeta = makeCentralAiQuotaTenant($createdTenants, 'aiqb', 'RSUD Harapan Beta');

    $currentMonth = now()->format('Y-m');
    $previousMonth = now()->subMonth()->format('Y-m');

    AiQuota::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'period_month' => $currentMonth,
        'monthly_token_limit' => 100000,
        'tokens_used' => 85000,
        'is_enabled' => true,
    ]);

    AiQuota::query()->create([
        'tenant_id' => $tenantBeta->id,
        'period_month' => $currentMonth,
        'monthly_token_limit' => 200000,
        'tokens_used' => 15000,
        'is_enabled' => false,
    ]);

    AiQuota::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'period_month' => $previousMonth,
        'monthly_token_limit' => 100000,
        'tokens_used' => 42000,
        'is_enabled' => true,
    ]);

    $log1 = AiUsageLog::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_COMMAND_BAR,
        'model' => 'gemini-3.5-flash-lite',
        'prompt_tokens' => 400,
        'completion_tokens' => 150,
        'latency_ms' => 620,
        'status' => AiUsageLog::STATUS_SUCCESS,
    ]);

    $log2 = AiUsageLog::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_OCR_DOCUMENT,
        'model' => 'gemini-3.5-flash-lite',
        'prompt_tokens' => 0,
        'completion_tokens' => 0,
        'latency_ms' => 120,
        'status' => AiUsageLog::STATUS_QUOTA_EXCEEDED,
        'error_message' => 'Kuota token AI bulanan instansi telah habis.',
    ]);

    $log3 = AiUsageLog::query()->create([
        'tenant_id' => $tenantBeta->id,
        'user_id' => null,
        'feature' => AiUsageLog::FEATURE_FRAUD_SCORING,
        'model' => 'gemini-3.5-flash-lite',
        'prompt_tokens' => 300,
        'completion_tokens' => 100,
        'latency_ms' => 840,
        'status' => AiUsageLog::STATUS_FAILED,
        'error_message' => 'Timeout koneksi provider AI.',
    ]);

    // Older month log should not appear when viewing current month.
    $oldLog = AiUsageLog::query()->create([
        'tenant_id' => $tenantAlpha->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_POLICY_DRAFT,
        'model' => 'gemini-3.5-flash-lite',
        'prompt_tokens' => 250,
        'completion_tokens' => 250,
        'latency_ms' => 500,
        'status' => AiUsageLog::STATUS_SUCCESS,
    ]);
    $oldLog->forceFill(['created_at' => Carbon::now()->subMonth()])->save();

    // Base current month query.
    $response = $this->actingAs($superadmin)
        ->getJson("http://presentify.test/ai-quotas?period_month={$currentMonth}")
        ->assertOk()
        ->assertJsonPath('period_month', $currentMonth)
        ->assertJsonPath('summary.total_tenants', 2)
        ->assertJsonPath('summary.ai_enabled_tenants', 1)
        ->assertJsonPath('summary.near_or_over_limit_tenants', 1)
        ->assertJsonPath('summary.total_tokens_used', 100000)
        ->assertJsonPath('summary.total_requests', 3)
        ->assertJsonPath('summary.success_requests', 1)
        ->assertJsonPath('summary.failed_requests', 1)
        ->assertJsonPath('summary.quota_exceeded_requests', 1)
        ->assertJsonCount(2, 'tenants')
        ->assertJsonCount(3, 'logs');

    expect($response->json('tenants.0.tenant_id'))->toBe($tenantAlpha->id)
        ->and($response->json('tenants.0.usage_percent'))->toBe(85)
        ->and($response->json('tenants.0.remaining_tokens'))->toBe(15000)
        ->and($response->json('tenants.0.requests_count'))->toBe(2)
        ->and($response->json('tenants.0.failed_count'))->toBe(1)
        ->and($response->json('available_months'))->toContain($currentMonth, $previousMonth);

    // Search filter narrows tenants list without altering global summary.
    $this->actingAs($superadmin)
        ->getJson("http://presentify.test/ai-quotas?period_month={$currentMonth}&search=Harapan")
        ->assertOk()
        ->assertJsonCount(1, 'tenants')
        ->assertJsonPath('tenants.0.tenant_id', $tenantBeta->id)
        ->assertJsonPath('summary.total_tenants', 2);

    // Log filters by tenant, feature, and status.
    $this->actingAs($superadmin)
        ->getJson("http://presentify.test/ai-quotas?period_month={$currentMonth}&log_tenant_id={$tenantAlpha->id}&log_feature=ocr_document&log_status=quota_exceeded")
        ->assertOk()
        ->assertJsonCount(1, 'logs')
        ->assertJsonPath('logs.0.id', $log2->id)
        ->assertJsonPath('logs.0.tenant_name', 'Dinas Pendidikan Alpha');

    // Previous month view shows old log and old quota.
    $this->actingAs($superadmin)
        ->getJson("http://presentify.test/ai-quotas?period_month={$previousMonth}")
        ->assertOk()
        ->assertJsonPath('summary.total_tokens_used', 42000)
        ->assertJsonPath('summary.total_requests', 1)
        ->assertJsonCount(1, 'logs')
        ->assertJsonPath('logs.0.id', $oldLog->id);

    expect($log1->id)->toBeGreaterThan(0)
        ->and($log3->id)->toBeGreaterThan(0);
});

it('updates tenant monthly AI limit, toggles AI status, resets usage, and enforces validation', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Updater']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tenant = makeCentralAiQuotaTenant($createdTenants, 'aiqupd', 'Kementerian Pengujian');
    $currentMonth = now()->format('Y-m');

    AiQuota::query()->create([
        'tenant_id' => $tenant->id,
        'period_month' => $currentMonth,
        'monthly_token_limit' => 50000,
        'tokens_used' => 45000,
        'is_enabled' => true,
    ]);

    // Validation errors for invalid inputs.
    $this->actingAs($superadmin)
        ->patchJson("http://presentify.test/ai-quotas/{$tenant->id}", [
            'period_month' => '2026-13',
            'monthly_token_limit' => -100,
            'is_enabled' => 'invalid',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['period_month', 'monthly_token_limit', 'is_enabled']);

    // Disable AI and raise limit via JSON endpoint.
    $this->actingAs($superadmin)
        ->patchJson("http://presentify.test/ai-quotas/{$tenant->id}", [
            'period_month' => $currentMonth,
            'monthly_token_limit' => 750000,
            'is_enabled' => false,
        ])
        ->assertOk()
        ->assertJsonPath('quota.monthly_token_limit', 750000)
        ->assertJsonPath('quota.tokens_used', 45000)
        ->assertJsonPath('quota.is_enabled', false);

    // Gateway immediately respects disabled status.
    expect(fn () => app(AiGatewayService::class)->checkQuota($tenant->id, 10, $currentMonth))
        ->toThrow(AiQuotaExceededException::class);

    // Re-enable and reset usage via standard Inertia/form PATCH redirect.
    $this->actingAs($superadmin)
        ->patch("http://presentify.test/ai-quotas/{$tenant->id}", [
            'period_month' => $currentMonth,
            'monthly_token_limit' => 1000000,
            'is_enabled' => true,
            'reset_usage' => true,
        ])
        ->assertRedirect("http://presentify.test/ai-quotas?period_month={$currentMonth}")
        ->assertSessionHasNoErrors();

    $quota = AiQuota::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_month', $currentMonth)
        ->firstOrFail();

    expect($quota->monthly_token_limit)->toBe(1000000)
        ->and($quota->tokens_used)->toBe(0)
        ->and($quota->remainingTokens())->toBe(1000000)
        ->and($quota->is_enabled)->toBeTrue();

    // Gateway now permits quota check again.
    expect(app(AiGatewayService::class)->checkQuota($tenant->id, 100, $currentMonth)->id)
        ->toBe($quota->id);
});

it('renders the central AI quota Inertia page and seeds Kuota AI Tenant menu idempotently', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $aiQuotaMenus = Menu::query()->where('url', '/ai-quotas')->get();
    $tenantMenus = Menu::query()->where('url', '/tenants')->get();

    expect($aiQuotaMenus)->toHaveCount(1)
        ->and($aiQuotaMenus->first()->label_name)->toBe('Kuota AI Tenant')
        ->and($aiQuotaMenus->first()->route_name)->toBe('central.ai-quotas.index')
        ->and($tenantMenus)->toHaveCount(1);

    $superadmin = User::factory()->create(['name' => 'Superadmin UI']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tenant = makeCentralAiQuotaTenant($createdTenants, 'aiqui', 'Instansi Uji Panel');

    $this->actingAs($superadmin)
        ->get('http://presentify.test/ai-quotas')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/ai-quotas/index')
            ->where('summary.total_tenants', 1)
            ->has('feature_breakdown', 4)
            ->has('tenants', 1)
            ->where('tenants.0.tenant_id', $tenant->id)
            ->has('logs')
            ->has('tenant_options', 1)
            ->has('filters'));
});
