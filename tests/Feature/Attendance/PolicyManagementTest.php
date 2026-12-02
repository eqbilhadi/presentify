<?php

declare(strict_types=1);

use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\Attendance\PolicyManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants) {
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

function createPolicyTestTenant(array &$createdTenants, string $slugPrefix = 'pol'): Tenant
{
    $slug = $slugPrefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

function attachPolicyUser(Tenant $tenant, ?string $roleName = null, array $extraPermissions = []): User
{
    $user = User::factory()->create();

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);

    if ($roleName !== null) {
        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->firstOrFail();
        $user->assignRole($role);
    }

    foreach ($extraPermissions as $permissionName) {
        $permission = Permission::query()->firstOrCreate(
            ['name' => $permissionName, 'guard_name' => 'web'],
            ['group' => 'Presensi'],
        );
        $user->givePermissionTo($permission);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return $user;
}

it('creates att_policies table, isolates routes to tenant domains, and enforces policy permissions', function () use (&$createdTenants) {
    $tenant = createPolicyTestTenant($createdTenants);

    tenancy()->initialize($tenant);
    expect(Schema::hasColumns('att_policies', [
        'id',
        'name',
        'code',
        'unit_id',
        'target_position',
        'work_pattern',
        'rules_json',
        'custom_fields_schema',
        'priority',
        'is_default',
        'is_active',
    ]))->toBeTrue();
    tenancy()->end();

    $member = attachPolicyUser($tenant, 'member');
    $viewer = attachPolicyUser($tenant, null, ['policies.view']);
    $admin = attachPolicyUser($tenant, 'admin_tenant');

    // Guest redirects to SSO login.
    $this->get("http://{$tenant->slug}.presentify.test/policies")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/sso/login");

    // Central domain rejects tenant-only route with 404.
    $this->actingAs($admin)
        ->get('http://presentify.test/policies')
        ->assertNotFound();

    // Member without policies.view gets 403.
    $this->actingAs($member)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/policies")
        ->assertForbidden();

    // Viewer can read index, but cannot create.
    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/policies")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/policies/index')
            ->has('policies')
            ->has('summary')
            ->has('unitOptions')
            ->has('patternOptions')
            ->has('methodOptions')
            ->has('timezoneOptions')
        );

    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->post("http://{$tenant->slug}.presentify.test/policies", [])
        ->assertForbidden();
});

it('creates updates toggles and deletes attendance policies across fixed shift and flexi patterns', function () use (&$createdTenants) {
    $tenant = createPolicyTestTenant($createdTenants);
    $admin = attachPolicyUser($tenant, 'admin_tenant');

    tenancy()->initialize($tenant);
    $unit = Unit::query()->create(['name' => 'IGD & Rawat Inap', 'code' => 'IGD']);
    tenancy()->end();

    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Create default fixed policy.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/policies", [
            'name' => 'Jam Kantor Standar',
            'code' => 'KANTOR-STD',
            'work_pattern' => 'fixed',
            'priority' => 100,
            'is_default' => true,
            'is_active' => true,
            'rules_json' => [
                'allowed_methods' => ['gps_selfie', 'qr_kiosk'],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 15,
                'monthly_late_tolerance_minutes' => 120,
                'fixed' => [
                    'start_time' => '08:00',
                    'end_time' => '16:30',
                    'break_minutes' => 60,
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies");

    // Create shift policy for specific unit.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/policies", [
            'name' => 'Shift Jaga 24 Jam',
            'code' => 'SHIFT-IGD',
            'unit_id' => $unit->id,
            'work_pattern' => 'shift',
            'priority' => 50,
            'is_default' => false,
            'is_active' => true,
            'rules_json' => [
                'allowed_methods' => ['qr_kiosk', 'wifi_ip'],
                'working_days' => [1, 2, 3, 4, 5, 6, 7],
                'late_tolerance_minutes' => 10,
                'monthly_late_tolerance_minutes' => 60,
                'shifts' => [
                    [
                        'code' => 'PAGI',
                        'name' => 'Shift Pagi',
                        'start_time' => '07:00',
                        'end_time' => '14:00',
                        'crosses_midnight' => false,
                    ],
                    [
                        'code' => 'MALAM',
                        'name' => 'Shift Malam',
                        'start_time' => '21:00',
                        'end_time' => '07:00',
                        'crosses_midnight' => true,
                    ],
                ],
                'allowed_ips' => ['192.168.10.1', '10.0.0.0/24'],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies");

    tenancy()->initialize($tenant);
    $defaultPolicy = AttendancePolicy::query()->where('code', 'KANTOR-STD')->firstOrFail();
    $shiftPolicy = AttendancePolicy::query()->where('code', 'SHIFT-IGD')->firstOrFail();
    expect($defaultPolicy->is_default)->toBeTrue()
        ->and($shiftPolicy->work_pattern)->toBe('shift')
        ->and($shiftPolicy->allowedMethods())->toBe(['qr_kiosk', 'wifi_ip']);
    tenancy()->end();

    // Cannot deactivate or delete default policy directly.
    $this->actingAs($admin)
        ->withSession($session)
        ->patch("http://{$tenant->slug}.presentify.test/policies/{$defaultPolicy->id}/toggle-status")
        ->assertSessionHasErrors('policy');

    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/policies/{$defaultPolicy->id}")
        ->assertSessionHasErrors('policy');

    // Update shift policy to flexi-time & promote it as new default -> old default demoted.
    $this->actingAs($admin)
        ->withSession($session)
        ->put("http://{$tenant->slug}.presentify.test/policies/{$shiftPolicy->id}", [
            'name' => 'Kebijakan Flexi Baru',
            'code' => 'FLEXI-01',
            'unit_id' => null,
            'work_pattern' => 'flexi',
            'priority' => 20,
            'is_default' => true,
            'is_active' => true,
            'rules_json' => [
                'allowed_methods' => ['browser_remote', 'gps_selfie'],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 0,
                'monthly_late_tolerance_minutes' => 0,
                'flexi' => [
                    'required_daily_minutes' => 480,
                    'earliest_check_in' => '06:30',
                    'latest_check_in' => '10:30',
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies");

    tenancy()->initialize($tenant);
    expect($shiftPolicy->fresh()?->is_default)->toBeTrue()
        ->and($defaultPolicy->fresh()?->is_default)->toBeFalse();
    tenancy()->end();

    // Now old default can be toggled & deleted cleanly.
    $this->actingAs($admin)
        ->withSession($session)
        ->patch("http://{$tenant->slug}.presentify.test/policies/{$defaultPolicy->id}/toggle-status")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies");

    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/policies/{$defaultPolicy->id}")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies");
});

it('resolves the most specific active policy by unit lineage, target position, and default fallback', function () use (&$createdTenants) {
    $tenant = createPolicyTestTenant($createdTenants, 'polres');
    tenancy()->initialize($tenant);

    $service = app(PolicyManagementService::class);

    $rootUnit = Unit::query()->create(['name' => 'Direktorat Operasi']);
    $childUnit = Unit::query()->create(['parent_id' => $rootUnit->id, 'name' => 'Divisi Lapangan']);

    $baseRules = $service->defaultRulesTemplate();

    $defaultPolicy = $service->create([
        'name' => 'Default Instansi',
        'code' => 'DEF',
        'work_pattern' => 'fixed',
        'is_default' => true,
        'rules_json' => $baseRules,
    ]);

    $rootPolicy = $service->create([
        'name' => 'Aturan Direktorat Operasi',
        'code' => 'OPS',
        'unit_id' => $rootUnit->id,
        'work_pattern' => 'fixed',
        'rules_json' => $baseRules,
    ]);

    $positionPolicy = $service->create([
        'name' => 'Aturan Khusus Kurir Lapangan',
        'code' => 'KURIR',
        'unit_id' => $childUnit->id,
        'target_position' => 'Kurir',
        'work_pattern' => 'flexi',
        'rules_json' => $baseRules,
    ]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $userC = User::factory()->create();

    $staffUnassigned = Member::query()->create([
        'global_user_id' => $userA->id,
        'name' => 'Staf Umum',
        'status' => 'active',
        'is_active' => true,
    ]);

    $staffChildGeneral = Member::query()->create([
        'global_user_id' => $userB->id,
        'name' => 'Admin Divisi',
        'position' => 'Admin',
        'unit_id' => $childUnit->id,
        'status' => 'active',
        'is_active' => true,
    ]);

    $staffCourier = Member::query()->create([
        'global_user_id' => $userC->id,
        'name' => 'Petugas Kurir',
        'position' => 'Kurir',
        'unit_id' => $childUnit->id,
        'status' => 'active',
        'is_active' => true,
    ]);

    expect($service->resolvePolicyForMember($staffUnassigned)?->id)->toBe($defaultPolicy->id)
        ->and($service->resolvePolicyForMember($staffChildGeneral)?->id)->toBe($rootPolicy->id)
        ->and($service->resolvePolicyForMember($staffCourier)?->id)->toBe($positionPolicy->id);
});

it('validates and persists office geofence coordinates and radius when geofence is enabled', function () use (&$createdTenants) {
    $tenant = createPolicyTestTenant($createdTenants, 'polgeo');
    $admin = attachPolicyUser($tenant, 'admin_tenant');
    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Missing latitude/longitude when geofence is enabled fails validation.
    $this->actingAs($admin)
        ->withSession($session)
        ->postJson("http://{$tenant->slug}.presentify.test/policies", [
            'name' => 'Kebijakan Geofence Tidak Lengkap',
            'work_pattern' => 'fixed',
            'rules_json' => [
                'allowed_methods' => ['gps_selfie'],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 15,
                'monthly_late_tolerance_minutes' => 120,
                'fixed' => [
                    'start_time' => '08:00',
                    'end_time' => '16:30',
                    'break_minutes' => 60,
                ],
                'geofence' => [
                    'enabled' => true,
                    'latitude' => null,
                    'longitude' => null,
                    'radius_meters' => 150,
                ],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'rules_json.geofence.latitude',
            'rules_json.geofence.longitude',
        ]);

    // Valid geofence coordinates & radius are saved cleanly.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/policies", [
            'name' => 'Kebijakan Geofence Kantor',
            'code' => 'GEO-01',
            'work_pattern' => 'fixed',
            'rules_json' => [
                'allowed_methods' => ['gps_selfie'],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 15,
                'monthly_late_tolerance_minutes' => 120,
                'fixed' => [
                    'start_time' => '08:00',
                    'end_time' => '16:30',
                    'break_minutes' => 60,
                ],
                'geofence' => [
                    'enabled' => true,
                    'latitude' => -6.922851,
                    'longitude' => 109.12606,
                    'radius_meters' => 200,
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies");

    tenancy()->initialize($tenant);
    $policy = AttendancePolicy::query()->where('code', 'GEO-01')->firstOrFail();
    expect($policy->rules_json['geofence']['enabled'] ?? null)->toBeTrue()
        ->and((float) ($policy->rules_json['geofence']['latitude'] ?? 0))->toBe(-6.922851)
        ->and((float) ($policy->rules_json['geofence']['longitude'] ?? 0))->toBe(109.12606)
        ->and((int) ($policy->rules_json['geofence']['radius_meters'] ?? 0))->toBe(200);
    tenancy()->end();
});

it('validates and stores policy timezone option and falls back to application timezone', function () use (&$createdTenants) {
    $tenant = createPolicyTestTenant($createdTenants, 'poltz');
    $admin = attachPolicyUser($tenant, 'admin_tenant');
    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    $this->actingAs($admin)
        ->withSession($session)
        ->postJson("http://{$tenant->slug}.presentify.test/policies", [
            'name' => 'Kebijakan Timezone Invalid',
            'work_pattern' => 'fixed',
            'rules_json' => [
                'timezone' => 'Mars/Phobos',
                'allowed_methods' => ['gps_selfie'],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 15,
                'monthly_late_tolerance_minutes' => 120,
                'fixed' => [
                    'start_time' => '07:30',
                    'end_time' => '16:00',
                    'break_minutes' => 60,
                ],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['rules_json.timezone']);

    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/policies", [
            'name' => 'Kebijakan WITA Makassar',
            'code' => 'TZ-WITA',
            'work_pattern' => 'fixed',
            'rules_json' => [
                'timezone' => 'Asia/Makassar',
                'allowed_methods' => ['gps_selfie'],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 15,
                'monthly_late_tolerance_minutes' => 120,
                'fixed' => [
                    'start_time' => '07:30',
                    'end_time' => '16:00',
                    'break_minutes' => 60,
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies");

    tenancy()->initialize($tenant);
    $policy = AttendancePolicy::query()->where('code', 'TZ-WITA')->firstOrFail();
    expect($policy->timezone())->toBe('Asia/Makassar')
        ->and($policy->rules_json['timezone'] ?? null)->toBe('Asia/Makassar');
    tenancy()->end();
});
