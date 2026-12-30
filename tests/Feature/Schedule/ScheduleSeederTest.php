<?php

declare(strict_types=1);

use App\Models\Holiday;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\ScheduleOverride;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use Database\Seeders\TenantHolidaySeeder;
use Database\Seeders\TenantPolicySeeder;
use Database\Seeders\TenantScheduleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

it('seeds holidays, weekly work schedules, sample assignments, and overrides idempotently for a tenant', function () use (&$createdTenants): void {
    $slug = 'seedsched'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $user = User::factory()->create(['name' => 'Pegawai Seeder Satu']);

    tenancy()->initialize($tenant);

    $piakUnit = Unit::query()->create(['name' => 'Bidang PIAK', 'code' => 'PIAK', 'is_active' => true]);
    Unit::query()->create(['name' => 'Bidang DAFDUK', 'code' => 'DAFDUK', 'is_active' => true]);

    Member::query()->create([
        'global_user_id' => $user->id,
        'unit_id' => $piakUnit->id,
        'nip' => 'SEED-001',
        'name' => 'Pegawai Seeder Satu',
        'status' => 'active',
        'is_active' => true,
    ]);

    app(TenantPolicySeeder::class)->run();
    app(TenantHolidaySeeder::class)->run();
    app(TenantScheduleSeeder::class)->run();

    $holidayCountFirst = Holiday::query()->count();
    $scheduleCountFirst = WorkSchedule::query()->count();
    $memberScheduleCountFirst = MemberSchedule::query()->count();
    $overrideCountFirst = ScheduleOverride::query()->count();

    expect($holidayCountFirst)->toBeGreaterThanOrEqual(20)
        ->and(Holiday::query()->where('is_recurring', true)->count())->toBeGreaterThanOrEqual(5)
        ->and(Holiday::query()->where('unit_id', $piakUnit->id)->count())->toBe(1)
        ->and($scheduleCountFirst)->toBe(3)
        ->and(WorkSchedule::query()->where('code', 'WS-ASN-5D')->where('is_default', true)->exists())->toBeTrue()
        ->and(WorkSchedule::query()->where('code', 'WS-PIAK-SHIFT')->where('unit_id', $piakUnit->id)->exists())->toBeTrue()
        ->and($memberScheduleCountFirst)->toBe(1)
        ->and($overrideCountFirst)->toBe(1);

    // Re-running both seeders must be 100% idempotent (zero duplicates)
    app(TenantHolidaySeeder::class)->run();
    app(TenantScheduleSeeder::class)->run();

    expect(Holiday::query()->count())->toBe($holidayCountFirst)
        ->and(WorkSchedule::query()->count())->toBe($scheduleCountFirst)
        ->and(MemberSchedule::query()->count())->toBe($memberScheduleCountFirst)
        ->and(ScheduleOverride::query()->count())->toBe($overrideCountFirst);
});
