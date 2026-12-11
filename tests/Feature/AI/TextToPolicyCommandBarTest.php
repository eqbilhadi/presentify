<?php

declare(strict_types=1);

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\Drivers\MockAiDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    MockAiDriver::resetFake();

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
 * @return array{
 *     tenant: Tenant,
 *     baseUrl: string,
 *     unit: Unit,
 *     adminUser: User,
 *     aiOnlyUser: User,
 *     policyOnlyUser: User,
 *     staffUser: User,
 * }
 */
function setupPolicyDraftTenant(array &$createdTenants, string $prefix): array
{
    $slug = $prefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $adminUser = User::factory()->create(['name' => 'Admin '.$prefix]);
    $aiOnlyUser = User::factory()->create(['name' => 'Analis AI '.$prefix]);
    $policyOnlyUser = User::factory()->create(['name' => 'Operator Policy '.$prefix]);
    $staffUser = User::factory()->create(['name' => 'Pegawai '.$prefix]);

    foreach ([$adminUser, $aiOnlyUser, $policyOnlyUser, $staffUser] as $user) {
        TenantUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);

    $adminRole = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->firstOrFail();
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();

    $aiCommandPermission = Permission::query()->where('name', 'ai.command_bar.use')->where('guard_name', 'web')->firstOrFail();
    $policiesCreatePermission = Permission::query()->where('name', 'policies.create')->where('guard_name', 'web')->firstOrFail();

    $aiOnlyRole = Role::query()->create(['name' => 'ai_only_role', 'guard_name' => 'web']);
    $aiOnlyRole->givePermissionTo($aiCommandPermission);

    $policyOnlyRole = Role::query()->create(['name' => 'policy_only_role', 'guard_name' => 'web']);
    $policyOnlyRole->givePermissionTo($policiesCreatePermission);

    $adminUser->assignRole($adminRole);
    $aiOnlyUser->assignRole($aiOnlyRole);
    $policyOnlyUser->assignRole($policyOnlyRole);
    $staffUser->assignRole($memberRole);

    $unit = Unit::query()->create([
        'name' => 'Instalasi Gawat Darurat',
        'code' => 'IGD',
        'is_active' => true,
    ]);

    Member::query()->create([
        'global_user_id' => $adminUser->id,
        'unit_id' => $unit->id,
        'nip' => 'ADM-'.$prefix,
        'name' => $adminUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Default Instansi',
        'code' => 'POL-FIXED-AI',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'allowed_methods' => [AttendancePolicy::METHOD_GPS_SELFIE],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 120,
            'fixed' => [
                'start_time' => '08:00',
                'end_time' => '16:30',
                'break_minutes' => 60,
            ],
            'geofence' => [
                'enabled' => false,
                'latitude' => null,
                'longitude' => null,
                'radius_meters' => 150,
            ],
            'allowed_ips' => [],
        ],
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return [
        'tenant' => $tenant,
        'baseUrl' => "http://{$tenant->slug}.presentify.test",
        'unit' => $unit,
        'adminUser' => $adminUser,
        'aiOnlyUser' => $aiOnlyUser,
        'policyOnlyUser' => $policyOnlyUser,
        'staffUser' => $staffUser,
    ];
}

it('enforces domain isolation and dual permissions (ai.command_bar.use + policies.create)', function () use (&$createdTenants): void {
    $ctx = setupPolicyDraftTenant($createdTenants, 'poldraftauth');
    $payload = ['instruction' => 'Buat kebijakan kerja jam tetap 08:00 sampai 16:00 Senin sampai Jumat WIB.'];

    // Central domain must return 404.
    $this->actingAs($ctx['adminUser'])
        ->postJson('http://presentify.test/ai/command/policy-draft', $payload)
        ->assertNotFound();

    // Staff without either permission gets 403.
    $this->actingAs($ctx['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", $payload)
        ->assertForbidden();

    // User with only ai.command_bar.use (without policies.create) gets 403.
    $this->actingAs($ctx['aiOnlyUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", $payload)
        ->assertForbidden();

    // User with only policies.create (without ai.command_bar.use) gets 403.
    $this->actingAs($ctx['policyOnlyUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", $payload)
        ->assertForbidden();

    // Validation error when instruction is too short.
    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", ['instruction' => 'singkat'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['instruction']);
});

it('generates StorePolicyRequest-compliant drafts without persisting and allows saving via POST /policies', function () use (&$createdTenants): void {
    $ctx = setupPolicyDraftTenant($createdTenants, 'poldraftok');

    // 1. Fixed policy draft with coordinates & duplicate code resolution against existing POL-FIXED-AI.
    $fixedResponse = $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", [
            'instruction' => 'Kebijakan jam tetap 07:30 sampai 16:00 WITA Senin-Jumat, toleransi 10 menit, bulanan 90 menit, metode GPS selfie dan WiFi, geofence koordinat -8.6705, 115.2126 radius 100 meter.',
        ])
        ->assertOk()
        ->assertJsonPath('draft.work_pattern', AttendancePolicy::PATTERN_FIXED)
        ->assertJsonPath('draft.code', 'POL-FIXED-AI-2')
        ->assertJsonPath('draft.rules_json.timezone', 'Asia/Makassar')
        ->assertJsonPath('draft.rules_json.late_tolerance_minutes', 10)
        ->assertJsonPath('draft.rules_json.monthly_late_tolerance_minutes', 90)
        ->assertJsonPath('draft.rules_json.geofence.enabled', true)
        ->assertJsonPath('draft.rules_json.geofence.radius_meters', 100)
        ->assertJsonPath('draft.rules_json.fixed.start_time', '07:30')
        ->assertJsonPath('draft.rules_json.fixed.end_time', '16:00');

    // 2. Shift policy draft with 3 shifts including crosses_midnight.
    $shiftResponse = $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", [
            'instruction' => 'Aturan shift bergilir IGD 7 hari termasuk jaga malam, metode QR kiosk, toleransi 5 menit.',
        ])
        ->assertOk()
        ->assertJsonPath('draft.work_pattern', AttendancePolicy::PATTERN_SHIFT)
        ->assertJsonPath('draft.rules_json.working_days', [1, 2, 3, 4, 5, 6, 7])
        ->assertJsonPath('draft.rules_json.shifts.2.crosses_midnight', true);

    // 3. Flexi policy draft.
    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", [
            'instruction' => 'Kebijakan flexi-time 8 jam kerja harian untuk tim remote WFA dengan browser remote.',
        ])
        ->assertOk()
        ->assertJsonPath('draft.work_pattern', AttendancePolicy::PATTERN_FLEXI)
        ->assertJsonPath('draft.rules_json.flexi.required_daily_minutes', 480)
        ->assertJsonPath('draft.rules_json.allowed_methods', [AttendancePolicy::METHOD_BROWSER_REMOTE]);

    // Confirm none of the 3 draft calls persisted to att_policies (still only 1 seeded default policy).
    tenancy()->initialize($ctx['tenant']);
    expect(AttendancePolicy::query()->count())->toBe(1);

    $audit = AuditTrail::query()
        ->where('auditable_type', AiUsageLog::class)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->metadata_json['event'] ?? null)->toBe('ai_command_policy_draft');
    tenancy()->end();

    // Central DB logs usage under feature policy_draft.
    $usageCount = AiUsageLog::query()
        ->where('tenant_id', $ctx['tenant']->id)
        ->where('feature', AiUsageLog::FEATURE_POLICY_DRAFT)
        ->where('status', AiUsageLog::STATUS_SUCCESS)
        ->count();

    expect($usageCount)->toBe(3);

    // Posting the generated fixed draft directly to POST /policies succeeds cleanly.
    /** @var array<string, mixed> $fixedDraft */
    $fixedDraft = $fixedResponse->json('draft');

    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$ctx['baseUrl']}/policies", $fixedDraft)
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    /** @var array<string, mixed> $shiftDraft */
    $shiftDraft = $shiftResponse->json('draft');

    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$ctx['baseUrl']}/policies", $shiftDraft)
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    tenancy()->initialize($ctx['tenant']);
    expect(AttendancePolicy::query()->count())->toBe(3);
    tenancy()->end();
});

it('validates unit_id against active tenant units and enforces tenant AI quota limits', function () use (&$createdTenants): void {
    $ctx = setupPolicyDraftTenant($createdTenants, 'poldraftquota');

    // AI returns valid active unit_id -> preserved.
    MockAiDriver::fake(fn (): AiResponse => new AiResponse(
        text: '{}',
        json: [
            'name' => 'Kebijakan Unit IGD',
            'code' => 'POL-IGD',
            'unit_id' => $ctx['unit']->id,
            'work_pattern' => 'fixed',
            'rules_json' => [
                'timezone' => 'Asia/Jakarta',
                'allowed_methods' => ['gps_selfie'],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 10,
                'monthly_late_tolerance_minutes' => 60,
                'fixed' => ['start_time' => '08:00', 'end_time' => '16:00', 'break_minutes' => 60],
                'geofence' => ['enabled' => false, 'latitude' => null, 'longitude' => null, 'radius_meters' => 150],
            ],
        ],
        model: 'mock-unit-check',
        promptTokens: 20,
        completionTokens: 20,
    ));

    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", [
            'instruction' => 'Buat aturan kerja khusus untuk Instalasi Gawat Darurat.',
        ])
        ->assertOk()
        ->assertJsonPath('draft.unit_id', $ctx['unit']->id)
        ->assertJsonPath('warnings', []);

    // Exhausted tenant AI quota must return 429.
    MockAiDriver::resetFake();
    AiQuota::query()->updateOrCreate(
        ['tenant_id' => $ctx['tenant']->id, 'period_month' => now()->format('Y-m')],
        ['monthly_token_limit' => 5, 'tokens_used' => 5, 'is_enabled' => true],
    );

    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/policy-draft", [
            'instruction' => 'Buat aturan jam kerja tetap standar instansi 08:00 sampai 16:30.',
        ])
        ->assertStatus(429);
});
