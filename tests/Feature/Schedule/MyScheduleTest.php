<?php

declare(strict_types=1);

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\AttendancePolicy;
use App\Models\Holiday;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\ScheduleOverride;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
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
function createMyScheduleTenant(array &$createdTenants, string $prefix = 'mysch'): Tenant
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

it('shows personal weekly schedule with holidays, overrides, weekly summary, and check-in todaySchedule prop', function () use (&$createdTenants): void {
    $tenant = createMyScheduleTenant($createdTenants, 'myview');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    $memberUser = User::factory()->create(['name' => 'Pegawai Jadwal']);
    $unlinkedUser = User::factory()->create(['name' => 'Akun Tanpa Pegawai']);
    $kioskUser = User::factory()->create(['name' => 'Akun Kiosk']);

    foreach ([$memberUser, $unlinkedUser, $kioskUser] as $u) {
        TenantUser::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $u->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);
    try {
        $memberUser->assignRole('member');
        $unlinkedUser->assignRole('member');
        $kioskUser->assignRole('kiosk');

        $unit = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);

        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'code' => 'MY-DEF',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
            'rules_json' => [
                'timezone' => 'Asia/Jakarta',
                'working_days' => [1, 2, 3, 4, 5],
                'fixed' => ['start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
                'shifts' => [
                    [
                        'code' => 'MALAM',
                        'name' => 'Shift Malam',
                        'start_time' => '21:00',
                        'end_time' => '07:00',
                        'crosses_midnight' => true,
                    ],
                ],
                'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
            ],
        ]);

        $regular = [
            'is_working_day' => true,
            'mode' => WorkSchedule::MODE_FIXED,
            'start_time' => '08:00',
            'end_time' => '16:30',
            'break_minutes' => 60,
            'crosses_midnight' => false,
        ];
        $shortFriday = [
            'is_working_day' => true,
            'mode' => WorkSchedule::MODE_FIXED,
            'start_time' => '08:00',
            'end_time' => '15:00',
            'break_minutes' => 90,
            'crosses_midnight' => false,
        ];
        $off = ['is_working_day' => false, 'mode' => WorkSchedule::MODE_OFF];

        $template = WorkSchedule::query()->create([
            'name' => 'Reguler Jumat Pendek',
            'code' => 'MY-REG',
            'policy_id' => $policy->id,
            'weekly_days_json' => [
                '1' => $regular,
                '2' => $regular,
                '3' => $regular,
                '4' => $regular,
                '5' => $shortFriday,
                '6' => $off,
                '7' => $off,
            ],
            'is_default' => true,
            'is_active' => true,
        ]);

        $member = Member::query()->create([
            'global_user_id' => $memberUser->id,
            'unit_id' => $unit->id,
            'nip' => 'PGW-MY-1',
            'name' => 'Pegawai Jadwal',
            'position' => 'Analis',
            'status' => 'active',
            'is_active' => true,
        ]);

        MemberSchedule::query()->create([
            'member_id' => $member->id,
            'work_schedule_id' => $template->id,
            'effective_from' => '2026-12-01',
        ]);

        Holiday::query()->create([
            'name' => 'Hari Libur Nasional Uji',
            'holiday_date' => '2026-12-09',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => false,
        ]);

        ScheduleOverride::query()->create([
            'member_id' => $member->id,
            'schedule_date' => '2026-12-12',
            'override_type' => ScheduleOverride::TYPE_SHIFT,
            'shift_code' => 'MALAM',
            'break_minutes' => 60,
            'reason' => 'Piket malam Sabtu',
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // 1. Linked member sees 7 resolved days with holiday, short Friday, and Saturday night shift override
    // Week 2026-12-07..13:
    // Mon(450) + Tue(450) + Wed(Holiday) + Thu(450) + Fri(330) + Sat(Override MALAM 21:00-07:00 - 60 = 540) + Sun(Off)
    // Working = 5 days, Holiday = 1, Off = 1, Override = 1, Total required = 450+450+450+330+540 = 2220
    $this->withoutVite()
        ->actingAs($memberUser)
        ->get("{$host}/my-schedule?week_start=2026-12-07")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/mine')
            ->where('member.name', 'Pegawai Jadwal')
            ->where('weekStart', '2026-12-07')
            ->where('weekEnd', '2026-12-13')
            ->where('currentMemberSchedule.work_schedule_name', 'Reguler Jumat Pendek')
            ->has('days', 7)
            ->where('days.2.is_holiday', true)
            ->where('days.2.holiday_name', 'Hari Libur Nasional Uji')
            ->where('days.4.end_time', '15:00')
            ->where('days.5.source', ResolvedDaySchedule::SOURCE_OVERRIDE)
            ->where('days.5.shift_code', 'MALAM')
            ->where('days.5.crosses_midnight', true)
            ->where('summary.working_days_count', 5)
            ->where('summary.holiday_days_count', 1)
            ->where('summary.off_days_count', 1)
            ->where('summary.override_days_count', 1)
            ->where('summary.total_required_minutes', 2220)
        );

    // 2. Unlinked member receives graceful empty state (member = null)
    $this->withoutVite()
        ->actingAs($unlinkedUser)
        ->get("{$host}/my-schedule")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/mine')
            ->where('member', null)
            ->where('summary', null)
            ->has('days', 0)
        );

    // 3. Kiosk role lacks my_schedule.view -> 403
    $this->withoutVite()
        ->actingAs($kioskUser)
        ->get("{$host}/my-schedule")
        ->assertForbidden();

    // 4. Check-in page receives todaySchedule prop for linked member
    $this->withoutVite()
        ->actingAs($memberUser)
        ->get("{$host}/attendance/check-in")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/check-in')
            ->has('todaySchedule')
            ->where('todaySchedule.source', ResolvedDaySchedule::SOURCE_MEMBER_SCHEDULE)
        );
});
