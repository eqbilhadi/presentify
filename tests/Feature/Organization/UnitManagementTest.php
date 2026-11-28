<?php

declare(strict_types=1);

use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

function createUnitUiTestTenant(array &$createdTenants, string $slugPrefix = 'unitui'): Tenant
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

function attachUnitUiUser(Tenant $tenant, ?string $roleName = null, array $extraPermissions = []): User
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
            ['group' => 'Organisasi'],
        );
        $user->givePermissionTo($permission);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return $user;
}

it('isolates organization unit routes to tenant domains and enforces unit permissions', function () use (&$createdTenants) {
    $tenant = createUnitUiTestTenant($createdTenants);
    $member = attachUnitUiUser($tenant, 'member');
    $viewer = attachUnitUiUser($tenant, null, ['units.view']);
    $admin = attachUnitUiUser($tenant, 'admin_tenant');

    // Guest on tenant domain redirects to SSO login.
    $this->get("http://{$tenant->slug}.presentify.test/organization/units")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/sso/login");

    // Central domain rejects tenant-only route with 404.
    $this->actingAs($admin)
        ->get('http://presentify.test/organization/units')
        ->assertNotFound();

    // Member without units.view gets 403.
    $this->actingAs($member)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/organization/units")
        ->assertForbidden();

    // Viewer can read index, but cannot create.
    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/organization/units")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/organization/units/index')
            ->has('tree')
            ->has('summary')
            ->has('parentOptions')
            ->has('leaderOptions')
        );

    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->post("http://{$tenant->slug}.presentify.test/organization/units", [
            'name' => 'Unit Baru',
        ])
        ->assertForbidden();
});

it('creates updates and filters organization unit tree with leader and parent options', function () use (&$createdTenants) {
    $tenant = createUnitUiTestTenant($createdTenants);
    $admin = attachUnitUiUser($tenant, 'admin_tenant');

    tenancy()->initialize($tenant);
    $leader = Member::query()->create([
        'global_user_id' => $admin->id,
        'nip' => '19880101001',
        'name' => 'Kepala Dinas',
        'position' => 'Kepala',
        'status' => 'active',
    ]);
    tenancy()->end();

    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Create root unit.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/units", [
            'name' => 'Sekretariat',
            'code' => 'SEK',
            'leader_member_id' => $leader->id,
            'is_active' => true,
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/units");

    tenancy()->initialize($tenant);
    $root = Unit::query()->where('code', 'SEK')->firstOrFail();
    tenancy()->end();

    // Create child unit.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/units", [
            'parent_id' => $root->id,
            'name' => 'Subbagian Umum',
            'code' => 'UMM',
            'is_active' => true,
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/units");

    // Duplicate code must fail validation.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/units", [
            'name' => 'Unit Duplikat',
            'code' => 'UMM',
        ])
        ->assertSessionHasErrors('code');

    tenancy()->initialize($tenant);
    $child = Unit::query()->where('code', 'UMM')->firstOrFail();
    tenancy()->end();

    // Update child unit.
    $this->actingAs($admin)
        ->withSession($session)
        ->put("http://{$tenant->slug}.presentify.test/organization/units/{$child->id}", [
            'parent_id' => $root->id,
            'name' => 'Subbagian Tata Usaha',
            'code' => 'TU',
            'is_active' => false,
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/units");

    $this->actingAs($admin)
        ->withSession($session)
        ->get("http://{$tenant->slug}.presentify.test/organization/units?search=Tata+Usaha&status=inactive")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/organization/units/index')
            ->where('summary.total_units', 2)
            ->where('summary.active_units', 1)
            ->where('tree.0.id', $root->id)
            ->where('tree.0.matches_filter', false)
            ->where('tree.0.children.0.id', $child->id)
            ->where('tree.0.children.0.name', 'Subbagian Tata Usaha')
            ->where('tree.0.children.0.matches_filter', true)
        );
});

it('moves units safely and blocks circular moves or unsafe deletions', function () use (&$createdTenants) {
    $tenant = createUnitUiTestTenant($createdTenants);
    $admin = attachUnitUiUser($tenant, 'admin_tenant');
    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    tenancy()->initialize($tenant);
    $dirA = Unit::query()->create(['name' => 'Direktorat A', 'code' => 'DA']);
    $divA = Unit::query()->create(['parent_id' => $dirA->id, 'name' => 'Divisi A1', 'code' => 'DA1']);
    $leaf = Unit::query()->create(['parent_id' => $divA->id, 'name' => 'Seksi A1', 'code' => 'SA1']);
    $dirB = Unit::query()->create(['name' => 'Direktorat B', 'code' => 'DB']);

    $member = Member::query()->create([
        'global_user_id' => $admin->id,
        'nip' => '19950101001',
        'name' => 'Pegawai Uji',
        'unit_id' => $leaf->id,
        'status' => 'active',
    ]);
    tenancy()->end();

    // Circular move (moving dirA under leaf) must be rejected.
    $this->actingAs($admin)
        ->withSession($session)
        ->patch("http://{$tenant->slug}.presentify.test/organization/units/{$dirA->id}/move", [
            'parent_id' => $leaf->id,
        ])
        ->assertSessionHasErrors('parent_id');

    // Valid move (moving divA under dirB) updates divA and leaf paths.
    $this->actingAs($admin)
        ->withSession($session)
        ->patch("http://{$tenant->slug}.presentify.test/organization/units/{$divA->id}/move", [
            'parent_id' => $dirB->id,
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/units");

    tenancy()->initialize($tenant);
    expect($divA->fresh()?->path)->toBe("{$dirB->id}/{$divA->id}")
        ->and($leaf->fresh()?->path)->toBe("{$dirB->id}/{$divA->id}/{$leaf->id}")
        ->and($leaf->fresh()?->depth)->toBe(2);
    tenancy()->end();

    // Cannot delete unit with children.
    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/organization/units/{$divA->id}")
        ->assertSessionHasErrors('unit');

    // Cannot delete unit with assigned members.
    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/organization/units/{$leaf->id}")
        ->assertSessionHasErrors('unit');

    // Reassign member and delete leaf cleanly.
    tenancy()->initialize($tenant);
    $member->update(['unit_id' => $dirB->id]);
    tenancy()->end();

    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/organization/units/{$leaf->id}")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/units");

    tenancy()->initialize($tenant);
    expect(Unit::query()->find($leaf->id))->toBeNull();
    tenancy()->end();
});
