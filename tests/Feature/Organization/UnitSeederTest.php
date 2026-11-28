<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\Unit;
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

function createUnitSeederTestTenant(array &$createdTenants, string $slug): Tenant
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

it('seeds hierarchical sample units idempotently for government and school tenants', function () use (&$createdTenants) {
    $govTenant = createUnitSeederTestTenant($createdTenants, 'disdukcapil'.uniqid());
    $schoolTenant = createUnitSeederTestTenant($createdTenants, 'sman1contoh');

    tenancy()->initialize($govTenant);
    $this->seed(TenantUnitSeeder::class);
    $firstCount = Unit::query()->count();
    $deepUnit = Unit::query()->where('code', 'PIAK-OPS')->firstOrFail();

    expect($firstCount)->toBe(14)
        ->and($deepUnit->depth)->toBe(2)
        ->and(Unit::query()->where('is_active', false)->count())->toBe(1);

    // Running twice must remain idempotent.
    $this->seed(TenantUnitSeeder::class);
    expect(Unit::query()->count())->toBe($firstCount);
    tenancy()->end();

    tenancy()->initialize($schoolTenant);
    $this->seed(TenantUnitSeeder::class);

    $schoolClass = Unit::query()->where('code', 'X-IPA-1')->firstOrFail();
    expect(Unit::query()->count())->toBe(11)
        ->and($schoolClass->depth)->toBe(2);
});
