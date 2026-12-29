<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Menu;
use App\Models\Role;
use App\Services\Rbac\MenuService;
use Database\Seeders\Concerns\SeedsCrudMenus;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class TenantMenuSeeder extends Seeder
{
    use SeedsCrudMenus;

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $superadmin = Role::query()->where('name', 'superadmin_saas')->where('guard_name', 'web')->firstOrFail();
        $adminTenant = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->firstOrFail();
        $verifier = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->firstOrFail();
        $member = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();

        $allEmployees = [$superadmin, $adminTenant, $verifier, $member];
        $approvers = [$superadmin, $adminTenant, $verifier];
        $admins = [$superadmin, $adminTenant];

        $dashboardGroup = $this->seedMenuWithActions([
            'sort_num' => 10,
            'icon' => 'LayoutGrid',
            'label_name' => 'Dashboard',
            'route_name' => null,
            'url' => null,
            'permission_prefix' => 'dashboard',
        ], ['view'], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $dashboardGroup->id,
            'sort_num' => 10,
            'icon' => 'Activity',
            'label_name' => 'Kehadiran Harian',
            'route_name' => 'dashboard',
            'url' => '/dashboard',
            'permission_prefix' => 'dashboard.daily',
        ], ['view'], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $dashboardGroup->id,
            'sort_num' => 20,
            'icon' => 'CheckSquare',
            'label_name' => 'Persetujuan & Pengajuan',
            'route_name' => 'tenant.dashboard.approvals',
            'url' => '/dashboard/approvals',
            'permission_prefix' => 'dashboard.approvals',
        ], ['view'], $approvers);

        $this->seedMenuWithActions([
            'parent_id' => $dashboardGroup->id,
            'sort_num' => 30,
            'icon' => 'Shield',
            'label_name' => 'Integritas & Fraud',
            'route_name' => 'tenant.dashboard.integrity-fraud',
            'url' => '/dashboard/integrity-fraud',
            'permission_prefix' => 'dashboard.fraud',
        ], ['view'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $dashboardGroup->id,
            'sort_num' => 40,
            'icon' => 'QrCode',
            'label_name' => 'Kiosk & Sinkronisasi Offline',
            'route_name' => 'tenant.dashboard.kiosk-offline',
            'url' => '/dashboard/kiosk-offline',
            'permission_prefix' => 'dashboard.kiosk',
        ], ['view'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $dashboardGroup->id,
            'sort_num' => 50,
            'icon' => 'BarChart2',
            'label_name' => 'Analitik Unit & Disiplin',
            'route_name' => 'tenant.dashboard.unit-analytics',
            'url' => '/dashboard/unit-analytics',
            'permission_prefix' => 'dashboard.unit-analytics',
        ], ['view'], $approvers);

        $attendanceGroup = $this->seedMenuWithActions([
            'sort_num' => 20,
            'icon' => 'Clock',
            'label_name' => 'Presensi',
        ], [], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $attendanceGroup->id,
            'sort_num' => 10,
            'icon' => 'Fingerprint',
            'label_name' => 'Catat Kehadiran',
            'route_name' => 'tenant.attendance.check-in.index',
            'url' => '/attendance/check-in',
            'permission_prefix' => 'attendances',
        ], ['view', 'create'], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $attendanceGroup->id,
            'sort_num' => 20,
            'icon' => 'FileText',
            'label_name' => 'Pengajuan Izin & Cuti',
            'route_name' => 'tenant.leave-requests.index',
            'url' => '/leave-requests',
            'permission_prefix' => 'leaves',
        ], ['view', 'create', 'update', 'delete'], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $attendanceGroup->id,
            'sort_num' => 25,
            'icon' => 'Clock',
            'label_name' => 'Pengajuan Lembur',
            'route_name' => 'tenant.overtime-requests.index',
            'url' => '/overtime-requests',
            'permission_prefix' => 'overtimes',
        ], ['view', 'create', 'update', 'delete'], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $attendanceGroup->id,
            'sort_num' => 27,
            'icon' => 'FileText',
            'label_name' => 'Koreksi Presensi',
            'route_name' => 'tenant.attendance-corrections.index',
            'url' => '/attendance-corrections',
            'permission_prefix' => 'attendance_corrections',
        ], ['view', 'create', 'update', 'delete'], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $attendanceGroup->id,
            'sort_num' => 30,
            'icon' => 'BarChart2',
            'label_name' => 'Laporan Kehadiran',
            'route_name' => 'tenant.attendance.reports.index',
            'url' => '/attendance/reports',
            'permission_prefix' => 'attendance_reports',
        ], ['view', 'export'], $approvers);

        $scheduleGroup = $this->seedMenuWithActions([
            'sort_num' => 25,
            'icon' => 'Calendar',
            'label_name' => 'Jadwal & Hari Libur',
        ], [], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $scheduleGroup->id,
            'sort_num' => 10,
            'icon' => 'Clock',
            'label_name' => 'Jadwal Saya',
            'route_name' => 'tenant.schedules.mine',
            'url' => '/my-schedule',
            'permission_prefix' => 'my_schedule',
        ], ['view'], $allEmployees);

        $this->seedMenuWithActions([
            'parent_id' => $scheduleGroup->id,
            'sort_num' => 20,
            'icon' => 'Calendar',
            'label_name' => 'Roster Mingguan',
            'route_name' => 'tenant.schedules.roster.index',
            'url' => '/schedules/roster',
            'permission_prefix' => 'schedules',
        ], [
            'view',
            ['action' => 'assign', 'label' => 'Atur Jadwal'],
        ], $approvers);

        $this->seedMenuWithActions([
            'parent_id' => $scheduleGroup->id,
            'sort_num' => 30,
            'icon' => 'ListTree',
            'label_name' => 'Template Jadwal',
            'route_name' => 'tenant.schedules.templates.index',
            'url' => '/schedules/templates',
            'permission_prefix' => 'schedule_templates',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $scheduleGroup->id,
            'sort_num' => 40,
            'icon' => 'Calendar',
            'label_name' => 'Kalender Hari Libur',
            'route_name' => 'tenant.holidays.index',
            'url' => '/holidays',
            'permission_prefix' => 'holidays',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'sort_num' => 30,
            'icon' => 'CheckSquare',
            'label_name' => 'Persetujuan',
            'route_name' => 'tenant.approvals.index',
            'url' => '/approvals',
            'permission_prefix' => 'approvals',
        ], ['view', 'update'], $approvers);

        $this->seedDivider('Administrasi Instansi', 40, $admins);

        $orgGroup = $this->seedMenuWithActions([
            'sort_num' => 50,
            'icon' => 'Building2',
            'label_name' => 'Organisasi',
        ], [], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $orgGroup->id,
            'sort_num' => 10,
            'icon' => 'Network',
            'label_name' => 'Unit Kerja',
            'route_name' => 'tenant.organization.units.index',
            'url' => '/organization/units',
            'permission_prefix' => 'units',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $orgGroup->id,
            'sort_num' => 20,
            'icon' => 'Users',
            'label_name' => 'Pegawai & Anggota',
            'route_name' => 'tenant.organization.members.index',
            'url' => '/organization/members',
            'permission_prefix' => 'members',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $orgGroup->id,
            'sort_num' => 30,
            'icon' => 'UserCheck',
            'label_name' => 'Delegasi Wewenang',
            'route_name' => 'tenant.organization.delegations.index',
            'url' => '/organization/delegations',
            'permission_prefix' => 'delegations',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $legacySettingsGroup = Menu::query()
            ->whereNull('parent_id')
            ->where('is_divider', false)
            ->where('label_name', 'Pengaturan & RBAC')
            ->first();

        if ($legacySettingsGroup instanceof Menu && ! Menu::query()->whereNull('parent_id')->where('label_name', 'Pengaturan')->exists()) {
            $legacySettingsGroup->update(['label_name' => 'Pengaturan']);
        }

        $settingsGroup = $this->seedMenuWithActions([
            'sort_num' => 60,
            'icon' => 'Settings',
            'label_name' => 'Pengaturan',
        ], [], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $settingsGroup->id,
            'sort_num' => 10,
            'icon' => 'Building2',
            'label_name' => 'Profil Instansi',
            'route_name' => 'tenant.profile.edit',
            'url' => '/tenant/profile',
            'permission_prefix' => 'tenant_profile',
        ], ['view', 'update'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $settingsGroup->id,
            'sort_num' => 20,
            'icon' => 'Palette',
            'label_name' => 'Tema & Tampilan',
            'route_name' => 'tenant.theme.edit',
            'url' => '/tenant/theme',
            'permission_prefix' => 'tenant_theme',
        ], ['view', 'update'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $settingsGroup->id,
            'sort_num' => 30,
            'icon' => 'Languages',
            'label_name' => 'Kamus Terminologi',
            'route_name' => 'tenant.terminology.edit',
            'url' => '/tenant/terminology',
            'permission_prefix' => 'tenant_terminology',
        ], ['view', 'update'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $settingsGroup->id,
            'sort_num' => 40,
            'icon' => 'BookOpen',
            'label_name' => 'Kebijakan Presensi',
            'route_name' => 'tenant.policies.index',
            'url' => '/policies',
            'permission_prefix' => 'policies',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $settingsGroup->id,
            'sort_num' => 50,
            'icon' => 'GitBranch',
            'label_name' => 'Alur Persetujuan',
            'route_name' => 'tenant.workflows.index',
            'url' => '/workflows',
            'permission_prefix' => 'workflows',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $settingsGroup->id,
            'sort_num' => 55,
            'icon' => 'QrCode',
            'label_name' => 'Mode Kiosk',
            'route_name' => 'tenant.kiosk.index',
            'url' => '/kiosk',
            'permission_prefix' => 'kiosk',
        ], [['action' => 'manage', 'label' => 'Kelola']], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $settingsGroup->id,
            'sort_num' => 60,
            'icon' => 'Activity',
            'label_name' => 'Log Audit',
            'route_name' => 'tenant.audit-logs.index',
            'url' => '/audit-logs',
            'permission_prefix' => 'audit',
        ], [], $admins);

        $rbacGroup = $this->seedMenuWithActions([
            'sort_num' => 70,
            'icon' => 'Shield',
            'label_name' => 'RBAC',
        ], [], $admins);

        // Migrate any existing RBAC children when re-seeding an older database.
        Menu::query()
            ->where('parent_id', $settingsGroup->id)
            ->whereIn('permission_prefix', ['menus', 'permissions', 'roles', 'users'])
            ->update(['parent_id' => $rbacGroup->id]);

        $this->seedMenuWithActions([
            'parent_id' => $rbacGroup->id,
            'sort_num' => 10,
            'icon' => 'ListTree',
            'label_name' => 'Manajemen Menu',
            'route_name' => 'rbac.menus.index',
            'url' => '/rbac/menus',
            'permission_prefix' => 'menus',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $rbacGroup->id,
            'sort_num' => 20,
            'icon' => 'KeyRound',
            'label_name' => 'Hak Akses',
            'route_name' => 'rbac.permissions.index',
            'url' => '/rbac/permissions',
            'permission_prefix' => 'permissions',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $rbacGroup->id,
            'sort_num' => 30,
            'icon' => 'Shield',
            'label_name' => 'Peran & Matriks',
            'route_name' => 'rbac.roles.index',
            'url' => '/rbac/roles',
            'permission_prefix' => 'roles',
        ], ['view', 'create', 'update', 'delete'], $admins);

        $this->seedMenuWithActions([
            'parent_id' => $rbacGroup->id,
            'sort_num' => 40,
            'icon' => 'UserCog',
            'label_name' => 'Manajemen Pengguna',
            'route_name' => 'tenant.rbac.users.index',
            'url' => '/rbac/tenant-users',
            'permission_prefix' => 'users',
        ], ['view', 'create', 'update'], $admins);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(MenuService::class)->invalidateAllInContext();
    }
}
