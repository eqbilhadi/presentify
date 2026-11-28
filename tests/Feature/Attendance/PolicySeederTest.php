<?php

declare(strict_types=1);

use App\Models\AttendancePolicy;
use App\Models\Tenant;
use App\Models\Unit;
use Database\Seeders\TenantPolicySeeder;
use Database\Seeders\TenantUnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\PermissionRegistrar;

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

function createPolicySeederTestTenant(array &$createdTenants, string $slug): Tenant
{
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

it('seeds sample attendance policies idempotently for government and school tenants', function () use (&$createdTenants) {
    $govTenant = createPolicySeederTestTenant($createdTenants, 'disdukcapil'.uniqid());
    $schoolTenant = createPolicySeederTestTenant($createdTenants, 'sman1contoh');

    tenancy()->initialize($govTenant);
    $this->seed(TenantUnitSeeder::class);
    $this->seed(TenantPolicySeeder::class);

    $piakUnitId = Unit::query()->where('code', 'PIAK')->value('id');
    $shiftPolicy = AttendancePolicy::query()->where('code', 'SHIFT-PIAK')->firstOrFail();

    expect(AttendancePolicy::query()->count())->toBe(4)
        ->and(AttendancePolicy::query()->where('is_default', true)->count())->toBe(1)
        ->and(AttendancePolicy::query()->where('is_active', false)->count())->toBe(1)
        ->and($shiftPolicy->unit_id)->toBe($piakUnitId);

    // Running twice must remain idempotent.
    $this->seed(TenantPolicySeeder::class);
    expect(AttendancePolicy::query()->count())->toBe(4);
    tenancy()->end();

    tenancy()->initialize($schoolTenant);
    $this->seed(TenantUnitSeeder::class);
    $this->seed(TenantPolicySeeder::class);

    expect(AttendancePolicy::query()->count())->toBe(3)
        ->and(AttendancePolicy::query()->where('code', 'GURU-REG')->value('is_default'))->toBeTruthy();
});
