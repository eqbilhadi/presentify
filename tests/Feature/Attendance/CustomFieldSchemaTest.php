<?php

declare(strict_types=1);

use App\Models\AttendancePolicy;
use App\Models\LeaveRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Attendance\CustomFieldBuilderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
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

function createCustomFieldTestTenant(array &$createdTenants, string $slugPrefix = 'cfld'): Tenant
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

function attachCustomFieldUser(Tenant $tenant, ?string $roleName = null, array $extraPermissions = []): User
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

function seedSampleAttendancePolicy(Tenant $tenant): AttendancePolicy
{
    tenancy()->initialize($tenant);

    $policy = AttendancePolicy::query()->create([
        'name' => 'Kebijakan Default',
        'code' => 'DEF',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'is_default' => true,
        'is_active' => true,
        'rules_json' => [
            'allowed_methods' => ['gps_selfie'],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 120,
            'fixed' => ['start_time' => '08:00', 'end_time' => '16:30'],
        ],
    ]);

    tenancy()->end();

    return $policy;
}

it('enforces domain isolation and permissions on custom field schema routes', function () use (&$createdTenants) {
    $tenant = createCustomFieldTestTenant($createdTenants);
    $policy = seedSampleAttendancePolicy($tenant);

    $member = attachCustomFieldUser($tenant, 'member');
    $viewer = attachCustomFieldUser($tenant, null, ['policies.view']);
    $admin = attachCustomFieldUser($tenant, 'admin_tenant');

    // Guest redirects to SSO login.
    $this->get("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/sso/login");

    // Central domain rejects with 404.
    $this->actingAs($admin)
        ->get("http://presentify.test/policies/{$policy->id}/custom-fields")
        ->assertNotFound();

    // Member without policies.view gets 403.
    $this->actingAs($member)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields")
        ->assertForbidden();

    // Viewer can read editor, but cannot update.
    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/policies/custom-fields')
            ->has('editor.policy')
            ->has('editor.fields')
            ->has('editor.json_schema')
            ->has('editor.field_type_options')
            ->has('editor.presets')
        );

    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->put("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields", [
            'fields' => [],
        ])
        ->assertForbidden();
});

it('validates saves resets and builds dynamic validation rules and json schema for custom fields', function () use (&$createdTenants) {
    $tenant = createCustomFieldTestTenant($createdTenants);
    $policy = seedSampleAttendancePolicy($tenant);
    $admin = attachCustomFieldUser($tenant, 'admin_tenant');
    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Invalid key regex, duplicate keys, and select without options must fail validation.
    $this->actingAs($admin)
        ->withSession($session)
        ->put("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields", [
            'fields' => [
                [
                    'key' => '123-invalid',
                    'label' => 'Field Salah',
                    'type' => 'select',
                    'required' => true,
                    'options' => [],
                    'order' => 0,
                ],
                [
                    'key' => '123-invalid',
                    'label' => 'Field Duplikat',
                    'type' => 'text',
                    'required' => false,
                    'order' => 1,
                ],
            ],
        ])
        ->assertSessionHasErrors([
            'fields.0.key',
            'fields.0.options',
            'fields.1.key',
        ]);

    // Save valid multi-type custom fields schema.
    $this->actingAs($admin)
        ->withSession($session)
        ->put("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields", [
            'fields' => [
                [
                    'key' => 'nomor_spt',
                    'label' => 'Nomor SPT',
                    'type' => 'text',
                    'required' => true,
                    'placeholder' => '094/100/SPT/2026',
                    'validation' => ['max_length' => 50],
                    'order' => 0,
                ],
                [
                    'key' => 'jenis_dinas',
                    'label' => 'Jenis Dinas',
                    'type' => 'select',
                    'required' => true,
                    'options' => [
                        ['value' => 'dalam_kota', 'label' => 'Dalam Kota'],
                        ['value' => 'luar_kota', 'label' => 'Luar Kota'],
                    ],
                    'order' => 1,
                ],
                [
                    'key' => 'estimasi_jarak',
                    'label' => 'Estimasi Jarak (Km)',
                    'type' => 'number',
                    'required' => false,
                    'validation' => ['min' => 1, 'max' => 500],
                    'order' => 2,
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields");

    tenancy()->initialize($tenant);
    $policy->refresh();

    /** @var CustomFieldBuilderService $service */
    $service = app(CustomFieldBuilderService::class);
    $schema = $service->toJsonSchema($policy->custom_fields_schema ?? []);

    expect($policy->custom_fields_schema)->toHaveCount(3)
        ->and($schema['required'])->toBe(['nomor_spt', 'jenis_dinas'])
        ->and($schema['properties']['jenis_dinas']['enum'])->toBe(['dalam_kota', 'luar_kota'])
        ->and($schema['properties']['estimasi_jarak']['minimum'])->toBe(1);

    // Dynamic validation rules generated from schema must enforce required & enum rules.
    $rules = $service->buildValidationRules($policy);
    $invalidSubmission = Validator::make([
        'custom_data' => [
            'jenis_dinas' => 'invalid_choice',
            'estimasi_jarak' => 999,
        ],
    ], $rules);

    expect($invalidSubmission->fails())->toBeTrue()
        ->and($invalidSubmission->errors()->keys())->toContain(
            'custom_data.nomor_spt',
            'custom_data.jenis_dinas',
            'custom_data.estimasi_jarak',
        );

    $validSubmission = Validator::make([
        'custom_data' => [
            'nomor_spt' => '094/200/SPT/2026',
            'jenis_dinas' => 'luar_kota',
            'estimasi_jarak' => 120,
        ],
    ], $rules);

    expect($validSubmission->passes())->toBeTrue();
    tenancy()->end();

    // Reset schema back to null.
    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields");

    tenancy()->initialize($tenant);
    expect($policy->fresh()?->custom_fields_schema)->toBeNull();
    tenancy()->end();
});

it('scopes custom fields and dynamic validation rules by leave request type', function () use (&$createdTenants) {
    $tenant = createCustomFieldTestTenant($createdTenants, 'cfscope');
    $admin = attachCustomFieldUser($tenant, 'admin_tenant');
    $policy = seedSampleAttendancePolicy($tenant);

    $this->actingAs($admin)
        ->withoutMiddleware(ScopeSessions::class)
        ->put("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields", [
            'fields' => [
                [
                    'key' => 'nomor_spt',
                    'label' => 'Nomor SPT',
                    'type' => 'text',
                    'required' => true,
                    'request_types' => [LeaveRequest::TYPE_OFFICIAL_TRAVEL],
                    'order' => 0,
                ],
                [
                    'key' => 'kontak_darurat',
                    'label' => 'Kontak Darurat',
                    'type' => 'text',
                    'required' => true,
                    'request_types' => [],
                    'order' => 1,
                ],
            ],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/policies/{$policy->id}/custom-fields");

    tenancy()->initialize($tenant);
    $policy->refresh();

    /** @var CustomFieldBuilderService $service */
    $service = app(CustomFieldBuilderService::class);

    $sickRules = $service->buildValidationRules($policy, 'custom_data', LeaveRequest::TYPE_SICK);
    expect($sickRules)->toHaveKeys(['custom_data', 'custom_data.kontak_darurat'])
        ->not->toHaveKey('custom_data.nomor_spt');

    $travelRules = $service->buildValidationRules($policy, 'custom_data', LeaveRequest::TYPE_OFFICIAL_TRAVEL);
    expect($travelRules)->toHaveKeys(['custom_data', 'custom_data.kontak_darurat', 'custom_data.nomor_spt']);
    tenancy()->end();
});
