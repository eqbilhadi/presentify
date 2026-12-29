<?php

declare(strict_types=1);

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\Attendance;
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
use Carbon\CarbonImmutable;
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
function createScheduleIntegrationTenant(array &$createdTenants, string $prefix = 'schabs'): Tenant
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

/**
 * @return array{0: User, 1: Member}
 */
function createScheduleIntegrationMember(
    Tenant $tenant,
    string $name,
    int $unitId,
    string $roleName,
    string $nip,
): array {
    $user = User::factory()->create(['name' => $name]);
    TenantUser::query()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);
    $user->assignRole($roleName);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'unit_id' => $unitId,
        'nip' => $nip,
        'name' => $name,
        'position' => 'Staf',
        'status' => 'active',
        'is_active' => true,
    ]);

    return [$user, $member];
}

/**
 * @return array<string, array<string, mixed>>
 */
function buildWeeklyDays(bool $includeSaturday): array
{
    $workDay = [
        'is_working_day' => true,
        'mode' => WorkSchedule::MODE_FIXED,
        'start_time' => '08:00',
        'end_time' => '16:30',
        'break_minutes' => 60,
        'crosses_midnight' => false,
    ];
    $offDay = [
        'is_working_day' => false,
        'mode' => WorkSchedule::MODE_OFF,
    ];

    return [
        '1' => $workDay,
        '2' => $workDay,
        '3' => $workDay,
        '4' => $workDay,
        '5' => $workDay,
        '6' => $includeSaturday ? $workDay : $offDay,
        '7' => $offDay,
    ];
}

it('marks absent per member schedule on Saturday and skips holidays unless overridden by working or shift roster', function () use (&$createdTenants): void {
    $tenant = createScheduleIntegrationTenant($createdTenants, 'abssched');

    tenancy()->initialize($tenant);

    $unit = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);

    $policy = AttendancePolicy::query()->create([
        'name' => 'Kebijakan Standar',
        'code' => 'STD-ABS',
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
            'late_tolerance_minutes' => 15,
            'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
        ],
    ]);

    $fiveDaySchedule = WorkSchedule::query()->create([
        'name' => 'Reguler 5 Hari',
        'code' => 'REG-5D',
        'policy_id' => $policy->id,
        'weekly_days_json' => buildWeeklyDays(false),
        'is_default' => false,
        'is_active' => true,
    ]);

    $sixDaySchedule = WorkSchedule::query()->create([
        'name' => 'Operasional 6 Hari',
        'code' => 'OPS-6D',
        'policy_id' => $policy->id,
        'weekly_days_json' => buildWeeklyDays(true),
        'is_default' => false,
        'is_active' => true,
    ]);

    [, $sixDayMember] = createScheduleIntegrationMember($tenant, 'Pegawai Enam Hari', $unit->id, 'member', 'EMP-6D');
    [, $fiveDayMember] = createScheduleIntegrationMember($tenant, 'Pegawai Lima Hari', $unit->id, 'member', 'EMP-5D');
    [, $satOverrideWorkMember] = createScheduleIntegrationMember($tenant, 'Pegawai Override Masuk', $unit->id, 'member', 'EMP-OW');
    [, $satOverrideOffMember] = createScheduleIntegrationMember($tenant, 'Pegawai Override Off', $unit->id, 'member', 'EMP-OO');
    [, $fallbackMember] = createScheduleIntegrationMember($tenant, 'Pegawai Fallback', $unit->id, 'member', 'EMP-FB');

    MemberSchedule::query()->create([
        'member_id' => $sixDayMember->id,
        'work_schedule_id' => $sixDaySchedule->id,
        'effective_from' => '2026-12-01',
    ]);
    MemberSchedule::query()->create([
        'member_id' => $fiveDayMember->id,
        'work_schedule_id' => $fiveDaySchedule->id,
        'effective_from' => '2026-12-01',
    ]);
    MemberSchedule::query()->create([
        'member_id' => $satOverrideWorkMember->id,
        'work_schedule_id' => $fiveDaySchedule->id,
        'effective_from' => '2026-12-01',
    ]);
    MemberSchedule::query()->create([
        'member_id' => $satOverrideOffMember->id,
        'work_schedule_id' => $sixDaySchedule->id,
        'effective_from' => '2026-12-01',
    ]);

    // Saturday 2026-12-12 overrides
    ScheduleOverride::query()->create([
        'member_id' => $satOverrideWorkMember->id,
        'schedule_date' => '2026-12-12',
        'override_type' => ScheduleOverride::TYPE_WORKING,
        'start_time' => '09:00',
        'end_time' => '14:00',
        'break_minutes' => 0,
        'reason' => 'Piket layanan Sabtu',
    ]);
    ScheduleOverride::query()->create([
        'member_id' => $satOverrideOffMember->id,
        'schedule_date' => '2026-12-12',
        'override_type' => ScheduleOverride::TYPE_OFF,
        'reason' => 'Tukar hari libur',
    ]);

    // Friday 2026-12-25 national holiday + one member forced to work night shift via override
    Holiday::query()->create([
        'name' => 'Hari Raya Natal',
        'holiday_date' => '2026-12-25',
        'holiday_type' => Holiday::TYPE_NATIONAL,
        'is_recurring' => false,
    ]);
    ScheduleOverride::query()->create([
        'member_id' => $satOverrideWorkMember->id,
        'schedule_date' => '2026-12-25',
        'override_type' => ScheduleOverride::TYPE_SHIFT,
        'shift_code' => 'MALAM',
        'reason' => 'Jaga keamanan hari libur',
    ]);

    tenancy()->end();

    // Run command for Saturday 2026-12-12 without --include-weekends
    $this->artisan('attendance:mark-absent', [
        '--date' => '2026-12-12',
        '--tenant' => $tenant->slug,
    ])->assertSuccessful();

    // Run command for National Holiday Friday 2026-12-25
    $this->artisan('attendance:mark-absent', [
        '--date' => '2026-12-25',
        '--tenant' => $tenant->slug,
    ])->assertSuccessful();

    tenancy()->initialize($tenant);

    $saturdayAbsentIds = Attendance::query()
        ->whereDate('attendance_date', '2026-12-12')
        ->where('status', Attendance::STATUS_ABSENT)
        ->pluck('member_id')
        ->all();

    expect($saturdayAbsentIds)->toHaveCount(2)
        ->and($saturdayAbsentIds)->toContain($sixDayMember->id, $satOverrideWorkMember->id)
        ->and($saturdayAbsentIds)->not->toContain($fiveDayMember->id, $satOverrideOffMember->id, $fallbackMember->id);

    $satOverrideAttendance = Attendance::query()
        ->where('member_id', $satOverrideWorkMember->id)
        ->whereDate('attendance_date', '2026-12-12')
        ->first();
    expect($satOverrideAttendance?->integrity_flags['auto_absent']['schedule_source'] ?? null)
        ->toBe(ResolvedDaySchedule::SOURCE_OVERRIDE);

    $holidayAbsences = Attendance::query()
        ->whereDate('attendance_date', '2026-12-25')
        ->get();

    expect($holidayAbsences)->toHaveCount(1)
        ->and($holidayAbsences[0]->member_id)->toBe($satOverrideWorkMember->id)
        ->and($holidayAbsences[0]->status)->toBe(Attendance::STATUS_ABSENT)
        ->and($holidayAbsences[0]->work_pattern)->toBe(AttendancePolicy::PATTERN_SHIFT)
        ->and($holidayAbsences[0]->shift_code)->toBe('MALAM');
});

it('excludes scheduled off and holiday members from daily dashboard not_checked_in list and personal pending status', function () use (&$createdTenants): void {
    $tenant = createScheduleIntegrationTenant($createdTenants, 'dashsched');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Layanan Publik', 'code' => 'PUB', 'is_active' => true]);

        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'code' => 'DEF-DASH',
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
                        'code' => 'PAGI',
                        'name' => 'Shift Pagi',
                        'start_time' => '07:00',
                        'end_time' => '15:00',
                        'crosses_midnight' => false,
                    ],
                ],
            ],
        ]);

        $sixDaySchedule = WorkSchedule::query()->create([
            'name' => 'Jadwal 6 Hari',
            'code' => 'DASH-6D',
            'policy_id' => $policy->id,
            'weekly_days_json' => buildWeeklyDays(true),
            'is_default' => false,
            'is_active' => true,
        ]);

        // 4 active members total:
        // - admin (5-day fallback -> OFF on Saturday)
        // - satPresent (6-day -> checked in Saturday)
        // - satPending (6-day -> NOT checked in Saturday)
        // - memberOff (5-day fallback -> OFF on Saturday; also tested in self scope)
        [$adminUser] = createScheduleIntegrationMember($tenant, 'Admin Jadwal', $unit->id, 'admin_tenant', 'ADM-10');
        [, $satPresent] = createScheduleIntegrationMember($tenant, 'Budi Masuk Sabtu', $unit->id, 'member', 'PGW-11');
        [, $satPending] = createScheduleIntegrationMember($tenant, 'Sari Belum Sabtu', $unit->id, 'member', 'PGW-12');
        [$memberOffUser] = createScheduleIntegrationMember($tenant, 'Rina Libur Sabtu', $unit->id, 'member', 'PGW-13');

        MemberSchedule::query()->create([
            'member_id' => $satPresent->id,
            'work_schedule_id' => $sixDaySchedule->id,
            'effective_from' => '2026-12-01',
        ]);
        MemberSchedule::query()->create([
            'member_id' => $satPending->id,
            'work_schedule_id' => $sixDaySchedule->id,
            'effective_from' => '2026-12-01',
        ]);

        // Saturday 2026-12-12: satPresent checks in on time
        Attendance::query()->create([
            'member_id' => $satPresent->id,
            'unit_id' => $unit->id,
            'policy_id' => $policy->id,
            'attendance_date' => '2026-12-12',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse('2026-12-12 07:50:00', 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        // Friday 2026-12-25: National holiday, except satPending has shift override
        Holiday::query()->create([
            'name' => 'Hari Libur Nasional',
            'holiday_date' => '2026-12-25',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => false,
        ]);
        ScheduleOverride::query()->create([
            'member_id' => $satPending->id,
            'schedule_date' => '2026-12-25',
            'override_type' => ScheduleOverride::TYPE_SHIFT,
            'shift_code' => 'PAGI',
            'reason' => 'Piket layanan libur',
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // 1. Admin views Saturday 2026-12-12
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/dashboard?date=2026-12-12")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('metrics.total_members', 4)
            ->where('metrics.present_count', 1)
            ->where('metrics.scheduled_off_count', 2)
            ->where('metrics.holiday_count', 0)
            ->where('metrics.not_checked_in_count', 1)
            ->where('metrics.attendance_rate', 50)
            ->where('not_checked_in_total', 1)
            ->has('not_checked_in', 1)
            ->where('not_checked_in.0.name', 'Sari Belum Sabtu')
        );

    // 2. Admin views National Holiday 2026-12-25
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/dashboard?date=2026-12-25")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('metrics.total_members', 4)
            ->where('metrics.holiday_count', 3)
            ->where('metrics.scheduled_off_count', 0)
            ->where('metrics.not_checked_in_count', 1)
            ->where('not_checked_in_total', 1)
            ->has('not_checked_in', 1)
            ->where('not_checked_in.0.name', 'Sari Belum Sabtu')
        );

    // 3. Regular member views own dashboard on Saturday (scheduled_off) and Holiday (holiday)
    $this->withoutVite()
        ->actingAs($memberOffUser)
        ->get("{$host}/dashboard?date=2026-12-12")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('scope', 'self')
            ->where('personal_today.status', 'scheduled_off')
            ->where('personal_today.status_label', 'Hari Libur Jadwal')
            ->where('metrics.scheduled_off_count', 1)
            ->where('metrics.not_checked_in_count', 0)
        );

    $this->withoutVite()
        ->actingAs($memberOffUser)
        ->get("{$host}/dashboard?date=2026-12-25")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('scope', 'self')
            ->where('personal_today.status', Attendance::STATUS_HOLIDAY)
            ->where('personal_today.status_label', 'Hari Libur (Hari Libur Nasional)')
            ->where('metrics.holiday_count', 1)
            ->where('metrics.not_checked_in_count', 0)
        );
});
