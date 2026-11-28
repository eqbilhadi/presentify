<?php

declare(strict_types=1);

use App\Models\Delegation;
use App\Models\Member;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\Organization\DelegationService;
use Carbon\CarbonImmutable;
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

function createDelegationTestTenant(array &$createdTenants, string $slugPrefix = 'dlg'): Tenant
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

function attachDelegationUser(Tenant $tenant, ?string $roleName = null, array $extraPermissions = []): User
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

it('creates org_delegations table, isolates tenant routes, and enforces delegation permissions', function () use (&$createdTenants) {
    $tenant = createDelegationTestTenant($createdTenants);

    tenancy()->initialize($tenant);
    expect(Schema::hasColumns('org_delegations', [
        'id',
        'from_member_id',
        'to_member_id',
        'unit_id',
        'starts_at',
        'ends_at',
        'notes',
        'is_active',
    ]))->toBeTrue();
    tenancy()->end();

    $plainMember = attachDelegationUser($tenant, 'member');
    $viewer = attachDelegationUser($tenant, null, ['delegations.view']);
    $admin = attachDelegationUser($tenant, 'admin_tenant');

    // Guest redirects to tenant SSO login.
    $this->get("http://{$tenant->slug}.presentify.test/organization/delegations")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/sso/login");

    // Central domain rejects tenant-only route with 404.
    $this->actingAs($admin)
        ->get('http://presentify.test/organization/delegations')
        ->assertNotFound();

    // Member without delegations.view gets 403.
    $this->actingAs($plainMember)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/organization/delegations")
        ->assertForbidden();

    // Viewer can read index, but cannot create.
    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->get("http://{$tenant->slug}.presentify.test/organization/delegations")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/organization/delegations/index')
            ->has('delegations')
            ->has('summary')
            ->has('memberOptions')
            ->has('unitOptions')
        );

    $this->actingAs($viewer)
        ->withSession([ScopeSessions::$tenantIdKey => $tenant->id])
        ->post("http://{$tenant->slug}.presentify.test/organization/delegations", [])
        ->assertForbidden();
});

it('creates updates toggles and deletes delegations with date range and overlap validation', function () use (&$createdTenants) {
    $tenant = createDelegationTestTenant($createdTenants);
    $admin = attachDelegationUser($tenant, 'admin_tenant');
    $userA = User::factory()->create(['name' => 'Kepala Bidang']);
    $userB = User::factory()->create(['name' => 'Pelaksana Tugas']);

    tenancy()->initialize($tenant);
    $unit = Unit::query()->create(['name' => 'Bidang Kependudukan', 'code' => 'KPD']);
    $fromMember = Member::query()->create([
        'global_user_id' => $userA->id,
        'nip' => '19850101001',
        'name' => $userA->name,
        'unit_id' => $unit->id,
        'status' => 'active',
        'is_active' => true,
    ]);
    $toMember = Member::query()->create([
        'global_user_id' => $userB->id,
        'nip' => '19900101001',
        'name' => $userB->name,
        'unit_id' => $unit->id,
        'status' => 'active',
        'is_active' => true,
    ]);
    tenancy()->end();

    $session = [ScopeSessions::$tenantIdKey => $tenant->id];
    $startsAt = now()->subHour()->format('Y-m-d\TH:i');
    $endsAt = now()->addDays(3)->format('Y-m-d\TH:i');

    // Reject same from_member_id and to_member_id.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/delegations", [
            'from_member_id' => $fromMember->id,
            'to_member_id' => $fromMember->id,
            'unit_id' => $unit->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ])
        ->assertSessionHasErrors('to_member_id');

    // Reject ends_at <= starts_at.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/delegations", [
            'from_member_id' => $fromMember->id,
            'to_member_id' => $toMember->id,
            'unit_id' => $unit->id,
            'starts_at' => $endsAt,
            'ends_at' => $startsAt,
        ])
        ->assertSessionHasErrors('ends_at');

    // Valid creation.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/delegations", [
            'from_member_id' => $fromMember->id,
            'to_member_id' => $toMember->id,
            'unit_id' => $unit->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'notes' => 'Cuti tahunan pimpinan',
            'is_active' => true,
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/delegations");

    tenancy()->initialize($tenant);
    $delegation = Delegation::query()->firstOrFail();
    expect($delegation->notes)->toBe('Cuti tahunan pimpinan')
        ->and($delegation->isCurrentlyActive())->toBeTrue();
    tenancy()->end();

    // Overlapping active delegation must be rejected.
    $this->actingAs($admin)
        ->withSession($session)
        ->post("http://{$tenant->slug}.presentify.test/organization/delegations", [
            'from_member_id' => $fromMember->id,
            'to_member_id' => $toMember->id,
            'unit_id' => $unit->id,
            'starts_at' => now()->format('Y-m-d\TH:i'),
            'ends_at' => now()->addDays(2)->format('Y-m-d\TH:i'),
            'is_active' => true,
        ])
        ->assertSessionHasErrors('starts_at');

    // Update delegation notes & extend end date.
    $this->actingAs($admin)
        ->withSession($session)
        ->put("http://{$tenant->slug}.presentify.test/organization/delegations/{$delegation->id}", [
            'from_member_id' => $fromMember->id,
            'to_member_id' => $toMember->id,
            'unit_id' => $unit->id,
            'starts_at' => $startsAt,
            'ends_at' => now()->addDays(5)->format('Y-m-d\TH:i'),
            'notes' => 'Diperpanjang 2 hari',
            'is_active' => true,
        ])
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/delegations");

    // Toggle status (revoke and reactivate).
    $this->actingAs($admin)
        ->withSession($session)
        ->patch("http://{$tenant->slug}.presentify.test/organization/delegations/{$delegation->id}/toggle-status")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/delegations");

    tenancy()->initialize($tenant);
    expect($delegation->fresh()?->is_active)->toBeFalse()
        ->and($delegation->fresh()?->notes)->toBe('Diperpanjang 2 hari');
    tenancy()->end();

    // Delete delegation.
    $this->actingAs($admin)
        ->withSession($session)
        ->delete("http://{$tenant->slug}.presentify.test/organization/delegations/{$delegation->id}")
        ->assertRedirect("http://{$tenant->slug}.presentify.test/organization/delegations");

    tenancy()->initialize($tenant);
    expect(Delegation::query()->find($delegation->id))->toBeNull();
    tenancy()->end();
});

it('evaluates supervisor approval scope across led units, descendants, and active temporary delegations', function () use (&$createdTenants) {
    $tenant = createDelegationTestTenant($createdTenants, 'dlgscope');
    tenancy()->initialize($tenant);

    $service = app(DelegationService::class);

    $userBoss = User::factory()->create(['name' => 'Kepala Dinas']);
    $userPlt = User::factory()->create(['name' => 'Plt Kabid']);
    $userStaff = User::factory()->create(['name' => 'Staf Seksi']);

    $boss = Member::query()->create([
        'global_user_id' => $userBoss->id,
        'nip' => '19790101001',
        'name' => $userBoss->name,
        'status' => 'active',
        'is_active' => true,
    ]);
    $plt = Member::query()->create([
        'global_user_id' => $userPlt->id,
        'nip' => '19890101001',
        'name' => $userPlt->name,
        'status' => 'active',
        'is_active' => true,
    ]);
    $staff = Member::query()->create([
        'global_user_id' => $userStaff->id,
        'nip' => '19960101001',
        'name' => $userStaff->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $root = Unit::query()->create(['name' => 'Dinas Pusat', 'leader_member_id' => $boss->id]);
    $division = Unit::query()->create(['parent_id' => $root->id, 'name' => 'Bidang Data']);
    $section = Unit::query()->create(['parent_id' => $division->id, 'name' => 'Seksi Statistik']);
    $otherRoot = Unit::query()->create(['name' => 'Unit Independen']);

    $boss->update(['unit_id' => $root->id]);
    $plt->update(['unit_id' => $division->id]);
    $staff->update(['unit_id' => $section->id]);

    // Before delegation: boss covers root + division + section; plt covers nothing.
    expect($service->getAuthorizedUnitIdsForMember($boss))->toBe([$root->id, $division->id, $section->id])
        ->and($service->getAuthorizedUnitIdsForMember($plt))->toBe([])
        ->and($service->canApproveForMember($boss, $staff))->toBeTrue()
        ->and($service->canApproveForMember($plt, $staff))->toBeFalse();

    $now = CarbonImmutable::now();

    $delegation = $service->create([
        'from_member_id' => $boss->id,
        'to_member_id' => $plt->id,
        'unit_id' => $division->id,
        'starts_at' => $now->subDay()->toIso8601String(),
        'ends_at' => $now->addDays(2)->toIso8601String(),
        'notes' => 'Plt selama dinas luar',
    ]);

    // During active delegation: plt covers division + section (descendant), not root or otherRoot, and cannot self-approve.
    expect($service->getAuthorizedUnitIdsForMember($plt, $now))->toBe([$division->id, $section->id])
        ->and($service->canApproveForUnit($plt, $section, $now))->toBeTrue()
        ->and($service->canApproveForUnit($plt, $root, $now))->toBeFalse()
        ->and($service->canApproveForUnit($plt, $otherRoot, $now))->toBeFalse()
        ->and($service->canApproveForMember($plt, $staff, $now))->toBeTrue()
        ->and($service->canApproveForMember($plt, $plt, $now))->toBeFalse();

    // Outside active window (after ends_at): delegated authority automatically expires.
    $afterExpiry = $now->addDays(4);
    expect($service->getAuthorizedUnitIdsForMember($plt, $afterExpiry))->toBe([])
        ->and($service->canApproveForMember($plt, $staff, $afterExpiry))->toBeFalse();

    // Revoking immediately removes authority even inside date range.
    $service->toggleStatus($delegation);
    expect($service->getAuthorizedUnitIdsForMember($plt, $now))->toBe([]);
});
