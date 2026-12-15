<?php

declare(strict_types=1);

use App\Models\Menu;
use App\Models\MenuAction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\MenuService;
use Database\Seeders\CentralMenuSeeder;
use Database\Seeders\CentralRolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

afterEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('seeds granular central dashboard permissions and syncs them to superadmin_saas', function (): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);

    $expectedPermissions = [
        'dashboard.executive.view',
        'dashboard.tenants.view',
        'dashboard.ai.view',
        'dashboard.security.view',
        'dashboard.health.view',
    ];

    $superadmin = User::factory()->create();
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach ($expectedPermissions as $permissionName) {
        expect(Permission::query()->where('name', $permissionName)->exists())->toBeTrue()
            ->and($superadmin->can($permissionName))->toBeTrue();
    }

    $this->seed(CentralMenuSeeder::class);
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    foreach ($expectedPermissions as $permissionName) {
        expect(Permission::query()->where('name', $permissionName)->count())->toBe(1)
            ->and(MenuAction::query()->where('permission_name', $permissionName)->count())->toBe(1);
    }
});

it('builds the restructured 3-group central sidebar tree via MenuService without duplicates or truncated labels', function (): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tree = app(MenuService::class)->getMenusForUser($superadmin);

    expect(array_map(static fn (array $node): array => [
        'label' => $node['label_name'],
        'is_divider' => $node['is_divider'],
    ], $tree))->toBe([
        ['label' => 'Pemantauan & Analitik', 'is_divider' => true],
        ['label' => 'Dashboard', 'is_divider' => false],
        ['label' => 'Operasional SaaS', 'is_divider' => true],
        ['label' => 'Manajemen Tenant', 'is_divider' => false],
        ['label' => 'Kuota AI Tenant', 'is_divider' => false],
        ['label' => 'Sistem & Akses', 'is_divider' => true],
        ['label' => 'Pengaturan RBAC', 'is_divider' => false],
        ['label' => 'Audit Sistem', 'is_divider' => false],
        ['label' => 'Monitor Antrean', 'is_divider' => false],
    ]);

    $dashboardNode = $tree[1];
    expect($dashboardNode['url'])->toBeNull()
        ->and($dashboardNode['route_name'])->toBeNull()
        ->and(array_map(static fn (array $child): array => [
            'label' => $child['label_name'],
            'url' => $child['url'],
            'route_name' => $child['route_name'],
            'permission_prefix' => $child['permission_prefix'],
        ], $dashboardNode['children']))->toBe([
            [
                'label' => 'Ringkasan Eksekutif',
                'url' => '/dashboard',
                'route_name' => 'dashboard',
                'permission_prefix' => 'dashboard.executive',
            ],
            [
                'label' => 'Operasional Tenant',
                'url' => '/dashboard/tenants',
                'route_name' => 'central.dashboard.tenants',
                'permission_prefix' => 'dashboard.tenants',
            ],
            [
                'label' => 'Analitik & Kuota AI',
                'url' => '/dashboard/ai-analytics',
                'route_name' => 'central.dashboard.ai-analytics',
                'permission_prefix' => 'dashboard.ai',
            ],
            [
                'label' => 'Keamanan & Audit',
                'url' => '/dashboard/security-audit',
                'route_name' => 'central.dashboard.security-audit',
                'permission_prefix' => 'dashboard.security',
            ],
            [
                'label' => 'Kesehatan Sistem',
                'url' => '/dashboard/system-health',
                'route_name' => 'central.dashboard.system-health',
                'permission_prefix' => 'dashboard.health',
            ],
        ]);

    $rbacNode = $tree[6];
    $rbacChildLabels = array_column($rbacNode['children'], 'label_name');

    expect($rbacChildLabels)->toBe([
        'Menu',
        'Hak Akses',
        'Peran & Matriks',
        'Pengguna',
    ])->and($rbacChildLabels)->not->toContain('Manajemen Menu', 'Manajemen Pengguna');

    // Verify all seeded labels remain concise enough to avoid sidebar truncation and contain no duplicates.
    $allLabels = Menu::query()->pluck('label_name')->all();
    expect(count($allLabels))->toBe(count(array_unique($allLabels)));

    foreach ($allLabels as $label) {
        expect(mb_strlen($label))->toBeLessThanOrEqual(24);
    }
});

it('upgrades legacy flat central dashboard and long RBAC labels cleanly without creating duplicates', function (): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);

    $superadminRole = Role::query()->where('name', 'superadmin_saas')->firstOrFail();

    $legacyDashboard = Menu::query()->create([
        'parent_id' => null,
        'sort_num' => 10,
        'icon' => 'LayoutGrid',
        'label_name' => 'Dashboard',
        'route_name' => 'dashboard',
        'url' => '/dashboard',
        'permission_prefix' => 'dashboard',
        'is_active' => true,
        'is_divider' => false,
    ]);
    $legacyDashboard->roles()->attach($superadminRole->id);

    $legacyRbac = Menu::query()->create([
        'parent_id' => null,
        'sort_num' => 40,
        'icon' => 'Shield',
        'label_name' => 'Pengaturan RBAC',
        'is_active' => true,
        'is_divider' => false,
    ]);
    $legacyRbac->roles()->attach($superadminRole->id);

    $legacyMenusItem = Menu::query()->create([
        'parent_id' => $legacyRbac->id,
        'sort_num' => 10,
        'icon' => 'ListTree',
        'label_name' => 'Manajemen Menu',
        'route_name' => 'rbac.menus.index',
        'url' => '/rbac/menus',
        'permission_prefix' => 'menus',
        'is_active' => true,
        'is_divider' => false,
    ]);
    $legacyMenusItem->roles()->attach($superadminRole->id);

    $legacyUsersItem = Menu::query()->create([
        'parent_id' => $legacyRbac->id,
        'sort_num' => 40,
        'icon' => 'Users',
        'label_name' => 'Manajemen Pengguna',
        'route_name' => 'central.rbac.users.index',
        'url' => '/rbac/central-users',
        'permission_prefix' => 'users',
        'is_active' => true,
        'is_divider' => false,
    ]);
    $legacyUsersItem->roles()->attach($superadminRole->id);

    $this->seed(CentralMenuSeeder::class);

    expect(Menu::query()->whereNull('parent_id')->where('permission_prefix', 'dashboard')->count())->toBe(1)
        ->and($legacyDashboard->fresh()?->url)->toBeNull()
        ->and($legacyMenusItem->fresh()?->label_name)->toBe('Menu')
        ->and($legacyUsersItem->fresh()?->label_name)->toBe('Pengguna')
        ->and(Menu::query()->where('permission_prefix', 'menus')->count())->toBe(1)
        ->and(Menu::query()->where('permission_prefix', 'users')->count())->toBe(1);
});

it('omits empty group dividers when rendering central sidebar for restricted roles', function (): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $auditorRole = Role::query()->create(['name' => 'central_auditor', 'guard_name' => 'web']);
    $auditMenu = Menu::query()->where('url', '/system-audit')->firstOrFail();
    $dividers = Menu::query()->where('is_divider', true)->pluck('id')->all();

    $auditorRole->menus()->sync(array_merge([$auditMenu->id], $dividers));

    $auditor = User::factory()->create();
    $auditor->assignRole($auditorRole);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tree = app(MenuService::class)->getMenusForUser($auditor);

    expect(array_map(static fn (array $node): array => [
        'label' => $node['label_name'],
        'is_divider' => $node['is_divider'],
    ], $tree))->toBe([
        ['label' => 'Sistem & Akses', 'is_divider' => true],
        ['label' => 'Audit Sistem', 'is_divider' => false],
    ]);
});
