<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class TenantRolesAndPermissionsSeeder extends Seeder
{
    /** @var array<int, string> */
    private const DEFAULT_ROLES = [
        'superadmin_saas',
        'admin_tenant',
        'verifier',
        'member',
        'kiosk',
    ];

    /** @var array<int, array{name: string, group: string}> */
    private const STANDALONE_PERMISSIONS = [
        ['name' => 'attendance.override', 'group' => 'Presensi'],
        ['name' => 'attendance.bypass_geofence', 'group' => 'Presensi'],
        ['name' => 'device.reset', 'group' => 'Perangkat & Kiosk'],
        ['name' => 'kiosk.qr.display', 'group' => 'Perangkat & Kiosk'],
        ['name' => 'kiosk.scan', 'group' => 'Perangkat & Kiosk'],
        ['name' => 'leave.approve_all_units', 'group' => 'Persetujuan'],
        ['name' => 'ai.command_bar.use', 'group' => 'AI & Audit'],
        ['name' => 'audit.view', 'group' => 'AI & Audit'],
    ];

    /** @var array<int, string> */
    private const DASHBOARD_PERMISSIONS = [
        'dashboard.daily.view',
        'dashboard.approvals.view',
        'dashboard.fraud.view',
        'dashboard.kiosk.view',
        'dashboard.unit-analytics.view',
    ];

    /** @var array<int, string> */
    private const SCHEDULE_PERMISSIONS = [
        'schedule_templates.view',
        'schedule_templates.create',
        'schedule_templates.update',
        'schedule_templates.delete',
        'holidays.view',
        'holidays.create',
        'holidays.update',
        'holidays.delete',
        'schedules.view',
        'schedules.assign',
        'my_schedule.view',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /** @var array<string, Role> $roles */
        $roles = [];

        foreach (self::DEFAULT_ROLES as $roleName) {
            $roles[$roleName] = Role::query()->updateOrCreate(
                ['name' => $roleName, 'guard_name' => 'web'],
            );
        }

        /** @var array<string, string> $permissionIdsByName */
        $permissionIdsByName = [];

        foreach (self::STANDALONE_PERMISSIONS as $definition) {
            $permission = Permission::query()->updateOrCreate(
                ['name' => $definition['name'], 'guard_name' => 'web'],
                ['group' => $definition['group']],
            );
            $permissionIdsByName[$definition['name']] = $permission->id;
        }

        /** @var array<string, string> $dashboardPermissionIds */
        $dashboardPermissionIds = [];

        foreach (self::DASHBOARD_PERMISSIONS as $permissionName) {
            // Preserve menu-bound null group when TenantMenuSeeder already attached a MenuAction.
            $permission = Permission::query()->firstOrCreate(
                ['name' => $permissionName, 'guard_name' => 'web'],
                ['group' => 'Dashboard'],
            );
            $dashboardPermissionIds[$permissionName] = $permission->id;
        }

        /** @var array<string, string> $schedulePermissionIds */
        $schedulePermissionIds = [];

        foreach (self::SCHEDULE_PERMISSIONS as $permissionName) {
            $permission = Permission::query()->firstOrCreate(
                ['name' => $permissionName, 'guard_name' => 'web'],
                ['group' => 'Jadwal & Hari Libur'],
            );
            $schedulePermissionIds[$permissionName] = $permission->id;
        }

        $allStandaloneIds = array_values($permissionIdsByName);
        $allDashboardIds = array_values($dashboardPermissionIds);
        $allScheduleIds = array_values($schedulePermissionIds);

        $roles['superadmin_saas']->permissions()->syncWithoutDetaching(
            array_merge($allStandaloneIds, $allDashboardIds, $allScheduleIds),
        );
        $roles['admin_tenant']->permissions()->syncWithoutDetaching(
            array_merge($allStandaloneIds, $allDashboardIds, $allScheduleIds),
        );

        $roles['verifier']->permissions()->syncWithoutDetaching([
            $dashboardPermissionIds['dashboard.daily.view'],
            $dashboardPermissionIds['dashboard.approvals.view'],
            $dashboardPermissionIds['dashboard.unit-analytics.view'],
            $schedulePermissionIds['schedules.view'],
            $schedulePermissionIds['schedules.assign'],
            $schedulePermissionIds['my_schedule.view'],
        ]);

        $roles['member']->permissions()->syncWithoutDetaching([
            $dashboardPermissionIds['dashboard.daily.view'],
            $schedulePermissionIds['my_schedule.view'],
        ]);

        $roles['kiosk']->permissions()->syncWithoutDetaching([
            $permissionIdsByName['kiosk.qr.display'],
            $permissionIdsByName['kiosk.scan'],
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
