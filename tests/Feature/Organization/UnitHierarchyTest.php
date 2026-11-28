<?php

declare(strict_types=1);

use App\Models\Member;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\Organization\UnitHierarchyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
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

function createOrganizationTestTenant(array &$createdTenants, string $slugPrefix = 'org'): Tenant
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

it('creates org_units table in tenant database and computes materialized path and depth automatically', function () use (&$createdTenants) {
    $tenant = createOrganizationTestTenant($createdTenants);
    tenancy()->initialize($tenant);

    expect(Schema::hasTable('org_units'))->toBeTrue()
        ->and(Schema::hasColumns('org_units', [
            'id',
            'parent_id',
            'path',
            'depth',
            'name',
            'code',
            'leader_member_id',
            'is_active',
        ]))->toBeTrue();

    $root = Unit::query()->create(['name' => 'Sekretariat', 'code' => 'SEK']);
    $division = Unit::query()->create(['parent_id' => $root->id, 'name' => 'Bidang Kepegawaian', 'code' => 'KEP']);
    $subDivision = Unit::query()->create(['parent_id' => $division->id, 'name' => 'Subbidang Presensi', 'code' => 'PRE']);

    expect($root->path)->toBe((string) $root->id)
        ->and($root->depth)->toBe(0)
        ->and($division->path)->toBe("{$root->id}/{$division->id}")
        ->and($division->depth)->toBe(1)
        ->and($subDivision->path)->toBe("{$root->id}/{$division->id}/{$subDivision->id}")
        ->and($subDivision->depth)->toBe(2);

    // Updating non-parent attributes keeps path and depth intact.
    $division->update(['name' => 'Bidang SDM']);
    $division->refresh();

    expect($division->path)->toBe("{$root->id}/{$division->id}")
        ->and($division->depth)->toBe(1);
});

it('queries descendants and ancestors in a single SQL query without prefix collisions', function () use (&$createdTenants) {
    $tenant = createOrganizationTestTenant($createdTenants);
    tenancy()->initialize($tenant);

    $service = app(UnitHierarchyService::class);

    $unit1 = Unit::query()->create(['name' => 'Unit Satu', 'code' => 'U1']);
    $child1A = Unit::query()->create(['parent_id' => $unit1->id, 'name' => 'Divisi Alpha', 'code' => 'U1-A']);
    $grandChild = Unit::query()->create(['parent_id' => $child1A->id, 'name' => 'Seksi Beta', 'code' => 'U1-A-B']);

    // Create additional root units to reach id >= 10 and test prefix collision ("1" vs "10").
    $unit10 = null;
    for ($i = 0; $i < 8; $i++) {
        $unit10 = Unit::query()->create(['name' => "Unit Tambahan {$i}"]);
    }
    /** @var Unit $unit10 */
    $unit10Child = Unit::query()->create(['parent_id' => $unit10->id, 'name' => 'Anak Unit Sepuluh']);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $descendants = $service->descendantsOf($unit1);
    $descendantQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($descendantQueries)->toHaveCount(1)
        ->and($descendants->pluck('id')->all())->toBe([$child1A->id, $grandChild->id])
        ->and($descendants->pluck('id')->all())->not->toContain($unit10->id, $unit10Child->id);

    $withSelf = Unit::query()->descendantsOf($unit1, includeSelf: true)->get();
    expect($withSelf->pluck('id')->all())->toBe([$unit1->id, $child1A->id, $grandChild->id]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $ancestors = $service->ancestorsOf($grandChild);
    $ancestorQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($ancestorQueries)->toHaveCount(1)
        ->and($ancestors->pluck('id')->all())->toBe([$unit1->id, $child1A->id]);

    $ancestorsWithSelf = Unit::query()->ancestorsOf($grandChild, includeSelf: true)->get();
    expect($ancestorsWithSelf->pluck('id')->all())->toBe([$unit1->id, $child1A->id, $grandChild->id])
        ->and($service->ancestorsOf($unit1))->toHaveCount(0)
        ->and($service->isDescendantOf($grandChild, $unit1))->toBeTrue()
        ->and($service->isDescendantOf($unit10Child, $unit1))->toBeFalse();
});

it('recalculates subtree path and depth atomically when moving a unit and blocks circular moves', function () use (&$createdTenants) {
    $tenant = createOrganizationTestTenant($createdTenants);
    tenancy()->initialize($tenant);

    $service = app(UnitHierarchyService::class);

    $rootA = Unit::query()->create(['name' => 'Direktorat A']);
    $branch = Unit::query()->create(['parent_id' => $rootA->id, 'name' => 'Bagian Umum']);
    $leaf = Unit::query()->create(['parent_id' => $branch->id, 'name' => 'Subbagian Arsip']);
    $rootB = Unit::query()->create(['name' => 'Direktorat B']);

    // Move branch under rootB.
    $movedBranch = $service->moveUnit($branch, $rootB->id);
    $leaf->refresh();

    expect($movedBranch->parent_id)->toBe($rootB->id)
        ->and($movedBranch->path)->toBe("{$rootB->id}/{$branch->id}")
        ->and($movedBranch->depth)->toBe(1)
        ->and($leaf->path)->toBe("{$rootB->id}/{$branch->id}/{$leaf->id}")
        ->and($leaf->depth)->toBe(2);

    // Move branch to root (parent_id = null).
    $movedToRoot = $service->moveUnit($movedBranch, null);
    $leaf->refresh();

    expect($movedToRoot->parent_id)->toBeNull()
        ->and($movedToRoot->path)->toBe((string) $branch->id)
        ->and($movedToRoot->depth)->toBe(0)
        ->and($leaf->path)->toBe("{$branch->id}/{$leaf->id}")
        ->and($leaf->depth)->toBe(1);

    // Prevent self-parenting and circular dependency.
    expect(fn () => $service->moveUnit($movedToRoot, $movedToRoot->id))
        ->toThrow(ValidationException::class);

    expect(fn () => $service->moveUnit($movedToRoot, $leaf->id))
        ->toThrow(ValidationException::class);

    $movedToRoot->refresh();
    $leaf->refresh();

    expect($movedToRoot->parent_id)->toBeNull()
        ->and($leaf->path)->toBe("{$branch->id}/{$leaf->id}");
});

it('links leader and members to unit and isolates units across tenants', function () use (&$createdTenants) {
    $tenantA = createOrganizationTestTenant($createdTenants, 'orga');
    $tenantB = createOrganizationTestTenant($createdTenants, 'orgb');

    $user = User::factory()->create();

    tenancy()->initialize($tenantA);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'nip' => '19900101001',
        'name' => $user->name,
        'status' => 'active',
    ]);

    $unit = Unit::query()->create([
        'name' => 'Unit Operasional',
        'code' => 'OPR',
        'leader_member_id' => $member->id,
    ]);

    $member->update(['unit_id' => $unit->id]);

    expect($unit->leader?->id)->toBe($member->id)
        ->and($unit->members()->pluck('id')->all())->toBe([$member->id])
        ->and($member->fresh()?->unit?->id)->toBe($unit->id);

    tenancy()->initialize($tenantB);

    expect(Unit::query()->count())->toBe(0);
});
