<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Role;
use App\Services\Rbac\MenuService;
use Database\Seeders\Concerns\SeedsCrudMenus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class CentralMenuSeeder extends Seeder
{
    use SeedsCrudMenus;

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::transaction(function (): void {
            /** @var Role $superadmin */
            $superadmin = Role::query()
                ->where('name', 'superadmin_saas')
                ->where('guard_name', 'web')
                ->firstOrFail();

            $roles = [$superadmin];

            $this->seedDivider('Pemantauan & Analitik', 10, $roles);

            $dashboardParent = $this->seedMenuWithActions([
                'sort_num' => 20,
                'icon' => 'LayoutGrid',
                'label_name' => 'Dashboard',
                'route_name' => null,
                'url' => null,
                'permission_prefix' => 'dashboard',
            ], ['view'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $dashboardParent->id,
                'sort_num' => 10,
                'icon' => 'LayoutGrid',
                'label_name' => 'Ringkasan Eksekutif',
                'route_name' => 'dashboard',
                'url' => '/dashboard',
                'permission_prefix' => 'dashboard.executive',
            ], ['view'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $dashboardParent->id,
                'sort_num' => 20,
                'icon' => 'Building2',
                'label_name' => 'Operasional Tenant',
                'route_name' => 'central.dashboard.tenants',
                'url' => '/dashboard/tenants',
                'permission_prefix' => 'dashboard.tenants',
            ], ['view'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $dashboardParent->id,
                'sort_num' => 30,
                'icon' => 'BarChart2',
                'label_name' => 'Analitik & Kuota AI',
                'route_name' => 'central.dashboard.ai-analytics',
                'url' => '/dashboard/ai-analytics',
                'permission_prefix' => 'dashboard.ai',
            ], ['view'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $dashboardParent->id,
                'sort_num' => 40,
                'icon' => 'Shield',
                'label_name' => 'Keamanan & Audit',
                'route_name' => 'central.dashboard.security-audit',
                'url' => '/dashboard/security-audit',
                'permission_prefix' => 'dashboard.security',
            ], ['view'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $dashboardParent->id,
                'sort_num' => 50,
                'icon' => 'Activity',
                'label_name' => 'Kesehatan Sistem',
                'route_name' => 'central.dashboard.system-health',
                'url' => '/dashboard/system-health',
                'permission_prefix' => 'dashboard.health',
            ], ['view'], $roles);

            $this->seedDivider('Operasional SaaS', 30, $roles);

            $this->seedMenuWithActions([
                'sort_num' => 40,
                'icon' => 'Building2',
                'label_name' => 'Manajemen Tenant',
                'route_name' => 'central.tenants.index',
                'url' => '/tenants',
                'permission_prefix' => 'tenants',
            ], ['view', 'create', 'update', 'delete'], $roles);

            $this->seedMenuWithActions([
                'sort_num' => 50,
                'icon' => 'Activity',
                'label_name' => 'Kuota AI Tenant',
                'route_name' => 'central.ai-quotas.index',
                'url' => '/ai-quotas',
            ], [], $roles);

            $this->seedDivider('Sistem & Akses', 60, $roles);

            $rbacParent = $this->seedMenuWithActions([
                'sort_num' => 70,
                'icon' => 'Shield',
                'label_name' => 'Pengaturan RBAC',
            ], [], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $rbacParent->id,
                'sort_num' => 10,
                'icon' => 'ListTree',
                'label_name' => 'Menu',
                'route_name' => 'rbac.menus.index',
                'url' => '/rbac/menus',
                'permission_prefix' => 'menus',
            ], ['view', 'create', 'update', 'delete'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $rbacParent->id,
                'sort_num' => 20,
                'icon' => 'KeyRound',
                'label_name' => 'Hak Akses',
                'route_name' => 'rbac.permissions.index',
                'url' => '/rbac/permissions',
                'permission_prefix' => 'permissions',
            ], ['view', 'create', 'update', 'delete'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $rbacParent->id,
                'sort_num' => 30,
                'icon' => 'UserCog',
                'label_name' => 'Peran & Matriks',
                'route_name' => 'rbac.roles.index',
                'url' => '/rbac/roles',
                'permission_prefix' => 'roles',
            ], ['view', 'create', 'update', 'delete'], $roles);

            $this->seedMenuWithActions([
                'parent_id' => $rbacParent->id,
                'sort_num' => 40,
                'icon' => 'Users',
                'label_name' => 'Pengguna',
                'route_name' => 'central.rbac.users.index',
                'url' => '/rbac/central-users',
                'permission_prefix' => 'users',
            ], ['view', 'create', 'update', 'delete'], $roles);

            $this->seedMenuWithActions([
                'sort_num' => 80,
                'icon' => 'FileText',
                'label_name' => 'Audit Sistem',
                'route_name' => 'central.system-audit.index',
                'url' => '/system-audit',
            ], [], $roles);

            $this->seedMenuWithActions([
                'sort_num' => 90,
                'icon' => 'Clock',
                'label_name' => 'Monitor Antrean',
                'route_name' => 'central.queue-monitor.index',
                'url' => '/queue-monitor',
            ], [], $roles);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(MenuService::class)->invalidateAllInContext();
    }
}
