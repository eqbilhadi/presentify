<?php

declare(strict_types=1);

use App\Models\Menu;
use App\Models\MenuAction;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\MenuService;
use Database\Seeders\TenantMenuSeeder;
use Database\Seeders\TenantRolesAndPermissionsSeeder;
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

function createTenantForSidebarTest(array &$createdTenants, string $prefix = 'tsidebar'): Tenant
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

it('seeds granular tenant dashboard permissions matching the role matrix', function () use (&$createdTenants): void {
    $tenant = createTenantForSidebarTest($createdTenants, 'tperm');

    $admin = User::factory()->create();
    $verifier = User::factory()->create();
    $member = User::factory()->create();
    $kiosk = User::factory()->create();

    tenancy()->initialize($tenant);
    try {
        $admin->assignRole('admin_tenant');
        $verifier->assignRole('verifier');
        $member->assignRole('member');
        $kiosk->assignRole('kiosk');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $allDashboardPermissions = [
            'dashboard.daily.view',
            'dashboard.approvals.view',
            'dashboard.fraud.view',
            'dashboard.kiosk.view',
            'dashboard.unit-analytics.view',
        ];

        foreach ($allDashboardPermissions as $permissionName) {
            expect(Permission::query()->where('name', $permissionName)->count())->toBe(1)
                ->and(MenuAction::query()->where('permission_name', $permissionName)->count())->toBe(1)
                ->and($admin->can($permissionName))->toBeTrue()
                ->and($kiosk->can($permissionName))->toBeFalse();
        }

        expect($verifier->can('dashboard.daily.view'))->toBeTrue()
            ->and($verifier->can('dashboard.approvals.view'))->toBeTrue()
            ->and($verifier->can('dashboard.unit-analytics.view'))->toBeTrue()
            ->and($verifier->can('dashboard.fraud.view'))->toBeFalse()
            ->and($verifier->can('dashboard.kiosk.view'))->toBeFalse();

        expect($member->can('dashboard.daily.view'))->toBeTrue()
            ->and($member->can('dashboard.approvals.view'))->toBeFalse()
            ->and($member->can('dashboard.fraud.view'))->toBeFalse()
            ->and($member->can('dashboard.kiosk.view'))->toBeFalse()
            ->and($member->can('dashboard.unit-analytics.view'))->toBeFalse();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});

it('shows role-scoped collapsible dashboard child menus via MenuService for admin_tenant, verifier, member, and kiosk', function () use (&$createdTenants): void {
    $tenant = createTenantForSidebarTest($createdTenants, 'tmenu');

    $admin = User::factory()->create();
    $verifier = User::factory()->create();
    $member = User::factory()->create();
    $kiosk = User::factory()->create();

    tenancy()->initialize($tenant);
    try {
        $admin->assignRole('admin_tenant');
        $verifier->assignRole('verifier');
        $member->assignRole('member');
        $kiosk->assignRole('kiosk');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $menuService = app(MenuService::class);

        $adminTree = $menuService->getMenusForUser($admin);
        $adminDashboard = collect($adminTree)->firstWhere('label_name', 'Dashboard');

        expect($adminDashboard)->not->toBeNull()
            ->and($adminDashboard['url'])->toBeNull()
            ->and($adminDashboard['route_name'])->toBeNull()
            ->and(array_map(static fn (array $child): array => [
                'label' => $child['label_name'],
                'url' => $child['url'],
                'route_name' => $child['route_name'],
                'permission_prefix' => $child['permission_prefix'],
            ], $adminDashboard['children']))->toBe([
                [
                    'label' => 'Kehadiran Harian',
                    'url' => '/dashboard',
                    'route_name' => 'dashboard',
                    'permission_prefix' => 'dashboard.daily',
                ],
                [
                    'label' => 'Persetujuan & Pengajuan',
                    'url' => '/dashboard/approvals',
                    'route_name' => 'tenant.dashboard.approvals',
                    'permission_prefix' => 'dashboard.approvals',
                ],
                [
                    'label' => 'Integritas & Fraud',
                    'url' => '/dashboard/integrity-fraud',
                    'route_name' => 'tenant.dashboard.integrity-fraud',
                    'permission_prefix' => 'dashboard.fraud',
                ],
                [
                    'label' => 'Kiosk & Sinkronisasi Offline',
                    'url' => '/dashboard/kiosk-offline',
                    'route_name' => 'tenant.dashboard.kiosk-offline',
                    'permission_prefix' => 'dashboard.kiosk',
                ],
                [
                    'label' => 'Analitik Unit & Disiplin',
                    'url' => '/dashboard/unit-analytics',
                    'route_name' => 'tenant.dashboard.unit-analytics',
                    'permission_prefix' => 'dashboard.unit-analytics',
                ],
            ]);

        $verifierTree = $menuService->getMenusForUser($verifier);
        $verifierDashboard = collect($verifierTree)->firstWhere('label_name', 'Dashboard');

        expect($verifierDashboard)->not->toBeNull()
            ->and(array_column($verifierDashboard['children'], 'label_name'))->toBe([
                'Kehadiran Harian',
                'Persetujuan & Pengajuan',
                'Analitik Unit & Disiplin',
            ]);

        $memberTree = $menuService->getMenusForUser($member);
        $memberDashboard = collect($memberTree)->firstWhere('label_name', 'Dashboard');

        expect($memberDashboard)->not->toBeNull()
            ->and(array_column($memberDashboard['children'], 'label_name'))->toBe([
                'Kehadiran Harian',
            ]);

        expect($menuService->getMenusForUser($kiosk))->toBe([]);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});

it('upgrades legacy flat tenant dashboard cleanly and stays idempotent when re-seeded', function () use (&$createdTenants): void {
    $tenant = createTenantForSidebarTest($createdTenants, 'tidemp');

    tenancy()->initialize($tenant);
    try {
        $dashboardParent = Menu::query()
            ->whereNull('parent_id')
            ->where('permission_prefix', 'dashboard')
            ->firstOrFail();

        // Simulate a legacy tenant database before Milestone 21.3.
        $dashboardParent->update([
            'route_name' => 'dashboard',
            'url' => '/dashboard',
        ]);
        Menu::query()->where('parent_id', $dashboardParent->id)->delete();

        $this->seed(TenantRolesAndPermissionsSeeder::class);
        $this->seed(TenantMenuSeeder::class);

        $menuCount = Menu::query()->count();
        $actionCount = MenuAction::query()->count();
        $permCount = Permission::query()->count();

        $this->seed(TenantRolesAndPermissionsSeeder::class);
        $this->seed(TenantMenuSeeder::class);

        expect(Menu::query()->whereNull('parent_id')->where('permission_prefix', 'dashboard')->count())->toBe(1)
            ->and($dashboardParent->fresh()?->url)->toBeNull()
            ->and($dashboardParent->fresh()?->route_name)->toBeNull()
            ->and(Menu::query()->where('parent_id', $dashboardParent->id)->count())->toBe(5)
            ->and(Menu::query()->count())->toBe($menuCount)
            ->and(MenuAction::query()->count())->toBe($actionCount)
            ->and(Permission::query()->count())->toBe($permCount);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});
