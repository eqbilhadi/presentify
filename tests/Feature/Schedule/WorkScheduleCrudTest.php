<?php

declare(strict_types=1);

use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
function createWorkScheduleCrudTenant(array &$createdTenants, string $prefix = 'wstpl'): Tenant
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

/**
 * @return array<string, array<string, mixed>>
 */
function sampleWeeklyPayload(bool $shortFriday = true): array
{
    $regular = [
        'is_working_day' => true,
        'mode' => WorkSchedule::MODE_FIXED,
        'start_time' => '08:00',
        'end_time' => '16:30',
        'break_minutes' => 60,
        'crosses_midnight' => false,
        'shift_code' => null,
        'earliest_check_in' => null,
        'latest_check_in' => null,
        'required_daily_minutes' => 450,
        'late_tolerance_minutes' => 15,
    ];

    $friday = $shortFriday ? [
        'is_working_day' => true,
        'mode' => WorkSchedule::MODE_FIXED,
        'start_time' => '08:00',
        'end_time' => '15:00',
        'break_minutes' => 90,
        'crosses_midnight' => false,
        'shift_code' => null,
        'earliest_check_in' => null,
        'latest_check_in' => null,
        'required_daily_minutes' => 330,
        'late_tolerance_minutes' => 10,
    ] : $regular;

    $off = [
        'is_working_day' => false,
        'mode' => WorkSchedule::MODE_OFF,
        'start_time' => null,
        'end_time' => null,
        'break_minutes' => 0,
        'crosses_midnight' => false,
        'shift_code' => null,
        'earliest_check_in' => null,
        'latest_check_in' => null,
        'required_daily_minutes' => 0,
        'late_tolerance_minutes' => null,
    ];

    return [
        '1' => $regular,
        '2' => $regular,
        '3' => $regular,
        '4' => $regular,
        '5' => $friday,
        '6' => $off,
        '7' => $off,
    ];
}

it('allows admin_tenant to list, create, update, toggle status, and delete work schedule templates with protection guards', function () use (&$createdTenants): void {
    $tenant = createWorkScheduleCrudTenant($createdTenants, 'wsadmin');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    $adminUser = User::factory()->create(['name' => 'Admin Jadwal']);
    TenantUser::query()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $adminUser->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);
    try {
        $adminUser->assignRole('admin_tenant');
        $unit = Unit::query()->create(['name' => 'Pelayanan', 'code' => 'PLY', 'is_active' => true]);
        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Umum',
            'code' => 'UMUM',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
            'rules_json' => [
                'timezone' => 'Asia/Jakarta',
                'fixed' => ['start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
                'shifts' => [
                    [
                        'code' => 'PAGI',
                        'name' => 'Shift Pagi',
                        'start_time' => '07:00',
                        'end_time' => '15:00',
                        'crosses_midnight' => false,
                    ],
                ],
            ],
        ]);
        $member = Member::query()->create([
            'global_user_id' => $adminUser->id,
            'unit_id' => $unit->id,
            'nip' => 'ADM-001',
            'name' => 'Admin Jadwal',
            'status' => 'active',
            'is_active' => true,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // Create global default template
    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/schedules/templates", [
            'name' => 'Reguler 5 Hari (Jumat Pendek)',
            'code' => 'reg_5d_jp',
            'description' => 'Jadwal standar instansi dengan Jumat pulang 15:00.',
            'unit_id' => null,
            'policy_id' => $policy->id,
            'is_default' => true,
            'is_active' => true,
            'weekly_days_json' => sampleWeeklyPayload(true),
        ])
        ->assertRedirect("{$host}/schedules/templates");

    // Create unit-scoped template
    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/schedules/templates", [
            'name' => 'Pelayanan Shift Pagi',
            'code' => 'PLY-SHIFT',
            'unit_id' => $unit->id,
            'policy_id' => $policy->id,
            'is_default' => false,
            'is_active' => true,
            'weekly_days_json' => array_replace(sampleWeeklyPayload(false), [
                '6' => [
                    'is_working_day' => true,
                    'mode' => WorkSchedule::MODE_SHIFT,
                    'shift_code' => 'PAGI',
                    'start_time' => null,
                    'end_time' => null,
                    'break_minutes' => 60,
                    'crosses_midnight' => false,
                ],
            ]),
        ])
        ->assertRedirect("{$host}/schedules/templates");

    // Verify Inertia index response
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/schedules/templates")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/templates/index')
            ->has('templates', 2)
            ->where('summary.total', 2)
            ->where('summary.active', 2)
            ->where('summary.default_count', 1)
            ->where('summary.unit_scoped', 1)
            ->where('templates.0.code', 'REG_5D_JP')
            ->where('templates.0.is_default', true)
            ->where('templates.0.weekly_days_json.5.end_time', '15:00')
        );

    tenancy()->initialize($tenant);
    $defaultSchedule = WorkSchedule::query()->where('code', 'REG_5D_JP')->firstOrFail();
    $unitSchedule = WorkSchedule::query()->where('code', 'PLY-SHIFT')->firstOrFail();
    tenancy()->end();
    DB::purge('tenant');

    // Default global template cannot be deactivated or deleted
    $this->withoutVite()
        ->actingAs($adminUser)
        ->patch("{$host}/schedules/templates/{$defaultSchedule->id}/toggle-status")
        ->assertSessionHasErrors('is_active');

    $this->withoutVite()
        ->actingAs($adminUser)
        ->delete("{$host}/schedules/templates/{$defaultSchedule->id}")
        ->assertSessionHasErrors('template');

    // Update unit schedule name & toggle status
    $this->withoutVite()
        ->actingAs($adminUser)
        ->put("{$host}/schedules/templates/{$unitSchedule->id}", [
            'name' => 'Pelayanan 6 Hari Diperbarui',
            'code' => 'PLY-SHIFT',
            'unit_id' => $unit->id,
            'policy_id' => $policy->id,
            'is_default' => false,
            'is_active' => true,
            'weekly_days_json' => sampleWeeklyPayload(false),
        ])
        ->assertRedirect("{$host}/schedules/templates");

    $this->withoutVite()
        ->actingAs($adminUser)
        ->patch("{$host}/schedules/templates/{$unitSchedule->id}/toggle-status")
        ->assertRedirect("{$host}/schedules/templates");

    tenancy()->initialize($tenant);
    $unitSchedule->refresh();
    expect($unitSchedule->name)->toBe('Pelayanan 6 Hari Diperbarui')
        ->and($unitSchedule->is_active)->toBeFalse();

    // Assign unitSchedule to member -> delete must be blocked
    $assignment = MemberSchedule::query()->create([
        'member_id' => $member->id,
        'work_schedule_id' => $unitSchedule->id,
        'effective_from' => '2026-12-01',
    ]);
    tenancy()->end();
    DB::purge('tenant');

    $this->withoutVite()
        ->actingAs($adminUser)
        ->delete("{$host}/schedules/templates/{$unitSchedule->id}")
        ->assertSessionHasErrors('template');

    // Remove assignment -> delete succeeds
    tenancy()->initialize($tenant);
    $assignment->delete();
    tenancy()->end();
    DB::purge('tenant');

    $this->withoutVite()
        ->actingAs($adminUser)
        ->delete("{$host}/schedules/templates/{$unitSchedule->id}")
        ->assertRedirect("{$host}/schedules/templates");

    tenancy()->initialize($tenant);
    expect(WorkSchedule::query()->whereKey($unitSchedule->id)->exists())->toBeFalse();
    tenancy()->end();
});

it('validates weekly_days_json structure strictly and blocks verifier and member with 403', function () use (&$createdTenants): void {
    $tenant = createWorkScheduleCrudTenant($createdTenants, 'wsval');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    $adminUser = User::factory()->create(['name' => 'Admin']);
    $verifierUser = User::factory()->create(['name' => 'Verifikator']);
    $memberUser = User::factory()->create(['name' => 'Pegawai']);

    foreach ([$adminUser, $verifierUser, $memberUser] as $u) {
        TenantUser::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $u->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);
    try {
        $adminUser->assignRole('admin_tenant');
        $verifierUser->assignRole('verifier');
        $memberUser->assignRole('member');
        $unit = Unit::query()->create(['name' => 'Umum', 'code' => 'UMM', 'is_active' => true]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // 1. Validation failures: is_default with unit_id, all-off week, invalid flexi bounds
    $allOff = [];
    for ($d = 1; $d <= 7; $d++) {
        $allOff[(string) $d] = ['is_working_day' => false, 'mode' => WorkSchedule::MODE_OFF];
    }

    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/schedules/templates", [
            'name' => 'Salah Semua Libur',
            'code' => 'ALL-OFF',
            'unit_id' => $unit->id,
            'is_default' => true,
            'weekly_days_json' => $allOff,
        ])
        ->assertSessionHasErrors(['is_default', 'weekly_days_json']);

    $badFlexi = sampleWeeklyPayload(true);
    $badFlexi['1'] = [
        'is_working_day' => true,
        'mode' => WorkSchedule::MODE_FLEXI,
        'earliest_check_in' => '10:00',
        'latest_check_in' => '08:00',
        'required_daily_minutes' => 480,
    ];

    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/schedules/templates", [
            'name' => 'Salah Flexi',
            'code' => 'BAD-FLEXI',
            'weekly_days_json' => $badFlexi,
        ])
        ->assertSessionHasErrors(['weekly_days_json.1.latest_check_in']);

    // 2. RBAC: verifier and member receive 403
    foreach ([$verifierUser, $memberUser] as $unauthorizedUser) {
        $this->withoutVite()
            ->actingAs($unauthorizedUser)
            ->get("{$host}/schedules/templates")
            ->assertForbidden();

        $this->withoutVite()
            ->actingAs($unauthorizedUser)
            ->post("{$host}/schedules/templates", [
                'name' => 'Ditolak',
                'code' => 'NO-ACCESS',
                'weekly_days_json' => sampleWeeklyPayload(true),
            ])
            ->assertForbidden();
    }
});
