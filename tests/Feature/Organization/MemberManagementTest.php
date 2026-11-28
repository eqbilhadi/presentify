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

function createMemberTestTenant(array &$createdTenants, string $slugPrefix = 'mbr'): Tenant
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

function attachMemberTestUser(Tenant $tenant, ?string $roleName = null, array $extraPermissions = []): User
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

it('adds device_fingerprint and is_active columns on org_members and enforces member route permissions', function () use (&$createdTenants) {
    $tenant = createMemberTestTenant($createdTenants);

    tenancy()->initialize($tenant);
    expect(Schema::hasColumns('org_members', [
        'id',
        'global_user_id',
        'unit_id',
        'nip',
        'device_fingerprint',
        'is_active',
    ]))->toBeTrue();
    tenancy()->end();

    $plainMember = attachMemberTestUser($tenant, 'member');
    $viewer = attachMemberTestUser($tenant, null, ['members.view']);
    $admin = attachMemberTestUser($tenant, 'admin_tenant');

    // Guest redirects to tenant SSO login.
    $this->get("http://{$tenant->slug}.presentify.test/organization/members")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/sso/login");

    // Central domain rejects tenant-only route with 404.
    $this->actingAs($admin)
        ->get('http://presentify.test/organization/members')
        ->assertNotFound();

    // User without members.view gets 403.
    $this->actingAs($plainMember)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/organization/members")
        ->assertForbidden();

    // Viewer can load members index, but cannot create.
    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/organization/members")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/organization/members/index')
            ->has('members')
            ->has('summary')
            ->has('unitOptions')
            ->has('roleOptions')
        );

    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->post("http://{$tenant->slug}.presentify.test/organization/members", [
            'name' => 'Pegawai Baru',
            'email' => 'pegawai@presentify.test',
        ])
        ->assertForbidden();
});

it('creates members from new or existing global users, validates local NIP uniqueness, and assigns tenant roles and unit', function () use (&$createdTenants) {
    $tenant = createMemberTestTenant($createdTenants);
    $admin = attachMemberTestUser($tenant, 'admin_tenant');

    $existingGlobalUser = User::factory()->create([
        'name' => 'Siti Rahma',
        'email' => 'siti.rahma@presentify.test',
    ]);

    tenancy()->initialize($tenant);
    $rootUnit = Unit::query()->create(['name' => 'Sekretariat', 'code' => 'SEK']);
    $subUnit = Unit::query()->create(['parent_id' => $rootUnit->id, 'name' => 'Subbagian Umum', 'code' => 'SEK-UMM']);
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();
    $verifierRole = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->firstOrFail();
    tenancy()->end();

    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Create member from existing global user without password.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/members", [
            'name' => 'Siti Rahma',
            'email' => 'siti.rahma@presentify.test',
            'nip' => '19910202001',
            'position' => 'Analis SDM',
            'unit_id' => $subUnit->id,
            'is_active' => true,
            'role_ids' => [$memberRole->id],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/members");

    tenancy()->initialize($tenant);
    $sitiMember = Member::query()->where('global_user_id', $existingGlobalUser->id)->firstOrFail();
    $existingGlobalUser->unsetRelation('roles');
    expect($sitiMember->unit_id)->toBe($subUnit->id)
        ->and($sitiMember->nip)->toBe('19910202001')
        ->and($sitiMember->is_active)->toBeTrue()
        ->and($existingGlobalUser->hasRole('member'))->toBeTrue();
    tenancy()->end();

    expect(TenantUser::query()
        ->where('tenant_id', $tenant->id)
        ->where('user_id', $existingGlobalUser->id)
        ->where('is_active', true)
        ->exists())->toBeTrue();

    // Duplicate NIP in same tenant must fail validation.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/members", [
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@presentify.test',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'nip' => '19910202001',
            'unit_id' => $rootUnit->id,
            'is_active' => true,
            'role_ids' => [$memberRole->id],
        ])
        ->assertSessionHasErrors('nip');

    // Create new global user + member with unique NIP.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/members", [
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@presentify.test',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'nip' => '19910202002',
            'position' => 'Kepala Subbagian',
            'unit_id' => $rootUnit->id,
            'is_active' => true,
            'role_ids' => [$verifierRole->id],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/members");

    // Filter by root unit with include_subunits=true finds both Siti (subUnit) and Budi (rootUnit).
    $this->actingAs($admin)
        ->withSession($session)
        ->get("http://{$tenant->slug}.presentify.test/organization/members?unit_id={$rootUnit->id}&include_subunits=1")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/organization/members/index')
            ->has('members', 2)
        );
});

it('updates member unit placement, roles, and protects self-deactivation or unit leader deletion', function () use (&$createdTenants) {
    $tenant = createMemberTestTenant($createdTenants);
    $admin = attachMemberTestUser($tenant, 'admin_tenant');
    $otherUser = User::factory()->create(['name' => 'Andi Wijaya', 'email' => 'andi@presentify.test']);

    tenancy()->initialize($tenant);
    $unitA = Unit::query()->create(['name' => 'Unit Alpha', 'code' => 'ALP']);
    $unitB = Unit::query()->create(['name' => 'Unit Beta', 'code' => 'BET']);
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();
    $verifierRole = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->firstOrFail();

    $adminMember = Member::query()->create([
        'global_user_id' => $admin->id,
        'nip' => '19800101001',
        'name' => $admin->name,
        'unit_id' => $unitA->id,
        'status' => 'active',
        'is_active' => true,
    ]);

    $andiMember = Member::query()->create([
        'global_user_id' => $otherUser->id,
        'nip' => '19920101001',
        'name' => $otherUser->name,
        'unit_id' => $unitA->id,
        'status' => 'active',
        'is_active' => true,
    ]);
    $unitB->update(['leader_member_id' => $andiMember->id]);
    tenancy()->end();

    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Quick unit placement update.
    $this->actingAs($admin)
        ->withSession($session)
        ->patch("http://{$tenant->slug}.presentify.test/organization/members/{$andiMember->id}/unit", [
            'unit_id' => $unitB->id,
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/members");

    tenancy()->initialize($tenant);
    expect($andiMember->fresh()?->unit_id)->toBe($unitB->id);
    tenancy()->end();

    // Update member roles and status.
    $this->actingAs($admin)
        ->withSession($session)
        ->put("http://{$tenant->slug}.presentify.test/organization/members/{$andiMember->id}", [
            'name' => 'Andi Wijaya Senior',
            'nip' => '19920101001',
            'position' => 'Koordinator',
            'unit_id' => $unitB->id,
            'is_active' => true,
            'role_ids' => [$verifierRole->id, $memberRole->id],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/members");

    tenancy()->initialize($tenant);
    $otherUser->unsetRelation('roles');
    expect($andiMember->fresh()?->name)->toBe('Andi Wijaya Senior')
        ->and($otherUser->hasRole('verifier'))->toBeTrue();
    tenancy()->end();

    // Cannot deactivate own membership.
    tenancy()->initialize($tenant);
    $adminRoleId = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->value('id');
    tenancy()->end();

    $this->actingAs($admin)
        ->withSession($session)
        ->put("http://{$tenant->slug}.presentify.test/organization/members/{$adminMember->id}", [
            'name' => $admin->name,
            'nip' => '19800101001',
            'unit_id' => $unitA->id,
            'is_active' => false,
            'role_ids' => [$adminRoleId],
        ])
        ->assertSessionHasErrors('is_active');

    // Cannot delete member who is currently a unit leader.
    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/organization/members/{$andiMember->id}")
        ->assertSessionHasErrors('member');

    // Unset leader and delete member cleanly.
    tenancy()->initialize($tenant);
    $unitB->update(['leader_member_id' => null]);
    tenancy()->end();

    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/organization/members/{$andiMember->id}")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/members");

    tenancy()->initialize($tenant);
    expect(Member::query()->find($andiMember->id))->toBeNull();
    tenancy()->end();
});

it('lists unmapped active tenant users and creates a member directly from tenant_user_id', function () use (&$createdTenants) {
    $tenant = createMemberTestTenant($createdTenants, 'mbrtu');
    $otherTenant = createMemberTestTenant($createdTenants, 'mbrot');
    $admin = attachMemberTestUser($tenant, 'admin_tenant');

    $unmappedUser = attachMemberTestUser($tenant, 'verifier');
    $inactiveTenantUser = User::factory()->create(['name' => 'Nonaktif Tenant']);
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $inactiveTenantUser->id,
        'is_active' => false,
    ]);
    $foreignUser = attachMemberTestUser($otherTenant, 'member');

    tenancy()->initialize($tenant);
    $unit = Unit::query()->create(['name' => 'Bidang Layanan', 'code' => 'LYN']);
    $verifierRoleId = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->value('id');
    tenancy()->end();

    $session = [ScopeSessions::$tenantIdKey => $tenant->id];

    // Index must list admin and unmappedUser in availableTenantUsers, excluding inactive and foreign users.
    $this->actingAs($admin)
        ->withSession($session)
        ->get("http://{$tenant->slug}.presentify.test/organization/members")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/organization/members/index')
            ->has('availableTenantUsers', 2)
            ->where('availableTenantUsers', function ($users) use ($unmappedUser, $inactiveTenantUser, $foreignUser) {
                $ids = collect($users)->pluck('user_id')->all();

                return in_array($unmappedUser->id, $ids, true)
                    && ! in_array($inactiveTenantUser->id, $ids, true)
                    && ! in_array($foreignUser->id, $ids, true);
            })
        );

    // Reject tenant_user_id from another tenant.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/members", [
            'tenant_user_id' => $foreignUser->id,
            'name' => $foreignUser->name,
            'unit_id' => $unit->id,
            'role_ids' => [$verifierRoleId],
        ])
        ->assertSessionHasErrors('tenant_user_id');

    // Create member directly from tenant_user_id without email or password.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/members", [
            'tenant_user_id' => $unmappedUser->id,
            'name' => $unmappedUser->name,
            'nip' => '19930303001',
            'position' => 'Verifikator Lapangan',
            'unit_id' => $unit->id,
            'is_active' => true,
            'role_ids' => [$verifierRoleId],
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/members");

    tenancy()->initialize($tenant);
    $createdMember = Member::query()->where('global_user_id', $unmappedUser->id)->firstOrFail();
    expect($createdMember->nip)->toBe('19930303001')
        ->and($createdMember->unit_id)->toBe($unit->id)
        ->and($createdMember->is_active)->toBeTrue();
    tenancy()->end();

    // Once mapped, unmappedUser must no longer appear in availableTenantUsers.
    $this->actingAs($admin)
        ->withSession($session)
        ->get("http://{$tenant->slug}.presentify.test/organization/members")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('availableTenantUsers', 1)
        );
});
