<?php

declare(strict_types=1);

use App\Models\Holiday;
use App\Models\Member;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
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
function createHolidayCrudTenant(array &$createdTenants, string $prefix = 'holcrud'): Tenant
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

it('allows admin_tenant to manage holidays with year filtering, recurring visibility, unit vs global scope, and duplicate protection', function () use (&$createdTenants): void {
    $tenant = createHolidayCrudTenant($createdTenants, 'holadm');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    $adminUser = User::factory()->create(['name' => 'Admin Kalender']);
    TenantUser::query()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $adminUser->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);
    try {
        $adminUser->assignRole('admin_tenant');
        $unitCabang = Unit::query()->create(['name' => 'Cabang Bali', 'code' => 'BLI', 'is_active' => true]);
        Member::query()->create([
            'global_user_id' => $adminUser->id,
            'unit_id' => $unitCabang->id,
            'nip' => 'ADM-HOL',
            'name' => 'Admin Kalender',
            'status' => 'active',
            'is_active' => true,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // 1. Create global recurring national holiday
    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/holidays", [
            'name' => 'Hari Kemerdekaan RI',
            'holiday_date' => '2026-08-17',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => true,
            'unit_id' => null,
            'notes' => 'Libur nasional tahunan.',
        ])
        ->assertRedirect("{$host}/holidays?year=2026");

    // 2. Duplicate global date must be rejected
    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/holidays", [
            'name' => 'Duplikat 17 Agustus',
            'holiday_date' => '2026-08-17',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => false,
            'unit_id' => null,
        ])
        ->assertSessionHasErrors('holiday_date');

    // 3. Same date scoped to a specific unit is allowed (different scope)
    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/holidays", [
            'name' => 'Upacara Adat Cabang Bali',
            'holiday_date' => '2026-08-17',
            'holiday_type' => Holiday::TYPE_COMPANY,
            'is_recurring' => false,
            'unit_id' => $unitCabang->id,
            'notes' => 'Khusus unit Cabang Bali.',
        ])
        ->assertRedirect("{$host}/holidays?year=2026");

    // 4. Create non-recurring joint leave in 2026
    $this->withoutVite()
        ->actingAs($adminUser)
        ->post("{$host}/holidays", [
            'name' => 'Cuti Bersama Akhir Tahun',
            'holiday_date' => '2026-12-26',
            'holiday_type' => Holiday::TYPE_JOINT_LEAVE,
            'is_recurring' => false,
            'unit_id' => null,
        ])
        ->assertRedirect("{$host}/holidays?year=2026");

    // 5. Filter year 2026 -> 3 holidays
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/holidays?year=2026")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/holidays/index')
            ->has('holidays', 3)
            ->where('summary.total', 3)
            ->where('summary.national_count', 1)
            ->where('summary.joint_leave_count', 1)
            ->where('summary.company_count', 1)
            ->where('summary.recurring_count', 1)
        );

    // 6. Filter year 2027 -> recurring 17 Aug appears with effective_date 2027-08-17, non-recurring excluded
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/holidays?year=2027")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/holidays/index')
            ->has('holidays', 1)
            ->where('holidays.0.name', 'Hari Kemerdekaan RI')
            ->where('holidays.0.effective_date', '2027-08-17')
            ->where('holidays.0.is_recurring', true)
        );

    // 7. Filter by unit_id and type
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/holidays?year=2026&unit_id={$unitCabang->id}&type=company")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/holidays/index')
            ->has('holidays', 1)
            ->where('holidays.0.name', 'Upacara Adat Cabang Bali')
        );

    // 8. Update and delete unit holiday
    tenancy()->initialize($tenant);
    $unitHoliday = Holiday::query()->where('unit_id', $unitCabang->id)->firstOrFail();
    tenancy()->end();
    DB::purge('tenant');

    $this->withoutVite()
        ->actingAs($adminUser)
        ->put("{$host}/holidays/{$unitHoliday->id}", [
            'name' => 'Upacara Adat Cabang Bali Diperbarui',
            'holiday_date' => '2026-08-18',
            'holiday_type' => Holiday::TYPE_COMPANY,
            'is_recurring' => false,
            'unit_id' => $unitCabang->id,
            'notes' => 'Dipindah sehari.',
        ])
        ->assertRedirect("{$host}/holidays?year=2026");

    tenancy()->initialize($tenant);
    $unitHoliday->refresh();
    expect($unitHoliday->name)->toBe('Upacara Adat Cabang Bali Diperbarui')
        ->and($unitHoliday->holiday_date->toDateString())->toBe('2026-08-18');
    tenancy()->end();
    DB::purge('tenant');

    $this->withoutVite()
        ->actingAs($adminUser)
        ->delete("{$host}/holidays/{$unitHoliday->id}")
        ->assertRedirect("{$host}/holidays?year=2026");

    tenancy()->initialize($tenant);
    expect(Holiday::query()->whereKey($unitHoliday->id)->exists())->toBeFalse();
    tenancy()->end();
});

it('blocks verifier and member from accessing or mutating holiday endpoints with 403', function () use (&$createdTenants): void {
    $tenant = createHolidayCrudTenant($createdTenants, 'holrbac');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    $verifierUser = User::factory()->create(['name' => 'Verifikator']);
    $memberUser = User::factory()->create(['name' => 'Pegawai']);

    foreach ([$verifierUser, $memberUser] as $u) {
        TenantUser::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $u->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);
    try {
        $verifierUser->assignRole('verifier');
        $memberUser->assignRole('member');
        $holiday = Holiday::query()->create([
            'name' => 'Tahun Baru',
            'holiday_date' => '2026-01-01',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => true,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    foreach ([$verifierUser, $memberUser] as $unauthorizedUser) {
        $this->withoutVite()
            ->actingAs($unauthorizedUser)
            ->get("{$host}/holidays")
            ->assertForbidden();

        $this->withoutVite()
            ->actingAs($unauthorizedUser)
            ->post("{$host}/holidays", [
                'name' => 'Ditolak',
                'holiday_date' => '2026-05-01',
                'holiday_type' => Holiday::TYPE_NATIONAL,
            ])
            ->assertForbidden();

        $this->withoutVite()
            ->actingAs($unauthorizedUser)
            ->put("{$host}/holidays/{$holiday->id}", [
                'name' => 'Ubah Ditolak',
                'holiday_date' => '2026-01-01',
                'holiday_type' => Holiday::TYPE_NATIONAL,
            ])
            ->assertForbidden();

        $this->withoutVite()
            ->actingAs($unauthorizedUser)
            ->delete("{$host}/holidays/{$holiday->id}")
            ->assertForbidden();
    }
});
