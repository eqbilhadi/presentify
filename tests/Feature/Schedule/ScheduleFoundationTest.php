<?php

declare(strict_types=1);

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\AttendancePolicy;
use App\Models\Holiday;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\Menu;
use App\Models\MenuAction;
use App\Models\Permission;
use App\Models\ScheduleOverride;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Rbac\MenuService;
use Database\Seeders\TenantMenuSeeder;
use Database\Seeders\TenantRolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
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

/**
 * @param  array<int, Tenant>  $createdTenants
 */
function createTenantForScheduleFoundation(array &$createdTenants, string $prefix = 'tschfnd'): Tenant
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

it('creates all four tenant schedule tables, models, relations, and ResolvedDaySchedule DTO', function () use (&$createdTenants): void {
    $tenant = createTenantForScheduleFoundation($createdTenants, 'tschdb');

    tenancy()->initialize($tenant);
    try {
        expect(Schema::hasTable('att_holidays'))->toBeTrue()
            ->and(Schema::hasTable('att_work_schedules'))->toBeTrue()
            ->and(Schema::hasTable('att_member_schedules'))->toBeTrue()
            ->and(Schema::hasTable('att_schedule_overrides'))->toBeTrue();

        $unit = Unit::query()->create(['name' => 'Pelayanan', 'code' => 'PLY', 'is_active' => true]);
        $user = User::factory()->create(['name' => 'Operator Jadwal']);
        $member = Member::query()->create([
            'global_user_id' => $user->id,
            'name' => 'Operator Jadwal',
            'nip' => 'OPR-001',
            'unit_id' => $unit->id,
            'status' => 'active',
            'is_active' => true,
        ]);

        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $holiday = Holiday::query()->create([
            'holiday_date' => '2026-08-17',
            'name' => 'Hari Kemerdekaan RI',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => true,
            'unit_id' => null,
            'created_by_member_id' => $member->id,
        ]);

        $workSchedule = WorkSchedule::query()->create([
            'name' => 'Reguler Jumat Pendek',
            'code' => 'REG-JUMAT',
            'unit_id' => $unit->id,
            'policy_id' => $policy->id,
            'weekly_days_json' => [
                '1' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '08:00', 'end_time' => '16:30'],
                '5' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '08:00', 'end_time' => '15:00'],
                '6' => ['is_working_day' => false, 'mode' => 'off'],
                '7' => ['is_working_day' => false, 'mode' => 'off'],
            ],
            'is_default' => true,
            'is_active' => true,
        ]);

        $memberSchedule = MemberSchedule::query()->create([
            'member_id' => $member->id,
            'work_schedule_id' => $workSchedule->id,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'assigned_by_member_id' => $member->id,
        ]);

        $override = ScheduleOverride::query()->create([
            'member_id' => $member->id,
            'schedule_date' => '2026-08-17',
            'override_type' => ScheduleOverride::TYPE_SHIFT,
            'shift_code' => 'MALAM',
            'start_time' => '21:00',
            'end_time' => '07:00',
            'break_minutes' => 60,
            'crosses_midnight' => true,
            'policy_id' => $policy->id,
            'reason' => 'Piket hari kemerdekaan',
            'assigned_by_member_id' => $member->id,
        ]);

        expect($holiday->createdByMember?->id)->toBe($member->id)
            ->and($holiday->is_recurring)->toBeTrue()
            ->and($workSchedule->unit?->id)->toBe($unit->id)
            ->and($workSchedule->policy?->id)->toBe($policy->id)
            ->and($workSchedule->memberSchedules()->count())->toBe(1)
            ->and($memberSchedule->workSchedule?->code)->toBe('REG-JUMAT')
            ->and(MemberSchedule::query()->effectiveOn('2026-06-15')->count())->toBe(1)
            ->and($override->crosses_midnight)->toBeTrue()
            ->and($override->member->id)->toBe($member->id);

        // Unique constraint on (member_id, schedule_date)
        expect(fn () => ScheduleOverride::query()->create([
            'member_id' => $member->id,
            'schedule_date' => '2026-08-17',
            'override_type' => ScheduleOverride::TYPE_OFF,
        ]))->toThrow(QueryException::class);

        $dto = new ResolvedDaySchedule(
            date: '2026-08-17',
            dayOfWeekIso: 1,
            source: ResolvedDaySchedule::SOURCE_OVERRIDE,
            isWorkingDay: true,
            isHoliday: false,
            holidayName: null,
            workPattern: WorkSchedule::MODE_SHIFT,
            shiftCode: 'MALAM',
            shiftName: 'Shift Malam',
            startTime: '21:00',
            endTime: '07:00',
            crossesMidnight: true,
            breakMinutes: 60,
            earliestCheckIn: null,
            latestCheckIn: null,
            requiredDailyMinutes: 540,
            lateToleranceMinutes: 10,
            policy: $policy,
            workScheduleId: $workSchedule->id,
            workScheduleName: $workSchedule->name,
            overrideId: $override->id,
            overrideReason: $override->reason,
        );

        $serialized = $dto->toArray();
        expect($serialized['source'])->toBe('override')
            ->and($serialized['policy_id'])->toBe($policy->id)
            ->and($serialized['crosses_midnight'])->toBeTrue()
            ->and($serialized['override_id'])->toBe($override->id);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});

it('seeds schedule RBAC permissions and role-scoped sidebar menus idempotently', function () use (&$createdTenants): void {
    $tenant = createTenantForScheduleFoundation($createdTenants, 'tschrbac');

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

        $allSchedulePermissions = [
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

        foreach ($allSchedulePermissions as $permissionName) {
            expect(Permission::query()->where('name', $permissionName)->count())->toBe(1)
                ->and(MenuAction::query()->where('permission_name', $permissionName)->count())->toBe(1)
                ->and($admin->can($permissionName))->toBeTrue()
                ->and($kiosk->can($permissionName))->toBeFalse();
        }

        expect($verifier->can('schedules.view'))->toBeTrue()
            ->and($verifier->can('schedules.assign'))->toBeTrue()
            ->and($verifier->can('my_schedule.view'))->toBeTrue()
            ->and($verifier->can('schedule_templates.view'))->toBeFalse()
            ->and($verifier->can('holidays.view'))->toBeFalse();

        expect($member->can('my_schedule.view'))->toBeTrue()
            ->and($member->can('schedules.view'))->toBeFalse()
            ->and($member->can('schedules.assign'))->toBeFalse()
            ->and($member->can('schedule_templates.view'))->toBeFalse()
            ->and($member->can('holidays.view'))->toBeFalse();

        $menuService = app(MenuService::class);

        $adminScheduleGroup = collect($menuService->getMenusForUser($admin))
            ->firstWhere('label_name', 'Jadwal & Hari Libur');
        expect($adminScheduleGroup)->not->toBeNull()
            ->and(array_column($adminScheduleGroup['children'], 'label_name'))->toBe([
                'Jadwal Saya',
                'Roster Mingguan',
                'Template Jadwal',
                'Kalender Hari Libur',
            ]);

        $verifierScheduleGroup = collect($menuService->getMenusForUser($verifier))
            ->firstWhere('label_name', 'Jadwal & Hari Libur');
        expect($verifierScheduleGroup)->not->toBeNull()
            ->and(array_column($verifierScheduleGroup['children'], 'label_name'))->toBe([
                'Jadwal Saya',
                'Roster Mingguan',
            ]);

        $memberScheduleGroup = collect($menuService->getMenusForUser($member))
            ->firstWhere('label_name', 'Jadwal & Hari Libur');
        expect($memberScheduleGroup)->not->toBeNull()
            ->and(array_column($memberScheduleGroup['children'], 'label_name'))->toBe([
                'Jadwal Saya',
            ]);

        // Re-seeding stays idempotent without duplicates
        $menuCount = Menu::query()->count();
        $actionCount = MenuAction::query()->count();
        $permCount = Permission::query()->count();

        $this->seed(TenantRolesAndPermissionsSeeder::class);
        $this->seed(TenantMenuSeeder::class);

        expect(Menu::query()->count())->toBe($menuCount)
            ->and(MenuAction::query()->count())->toBe($actionCount)
            ->and(Permission::query()->count())->toBe($permCount);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});
