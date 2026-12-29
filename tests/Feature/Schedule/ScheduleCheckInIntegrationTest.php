<?php

declare(strict_types=1);

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\ScheduleOverride;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Attendance\AttendanceCheckInService;
use Carbon\CarbonImmutable;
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

/**
 * @param  array<int, Tenant>  $createdTenants
 */
function createTenantForScheduleCheckIn(array &$createdTenants, string $prefix = 'tschci'): Tenant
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

it('evaluates short Friday check-out vs regular Monday check-out using dynamic weekly WorkSchedule', function () use (&$createdTenants): void {
    $tenant = createTenantForScheduleCheckIn($createdTenants, 'tschfri');

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Administrasi', 'code' => 'ADM', 'is_active' => true]);
        $user = User::factory()->create(['name' => 'Staf Administrasi']);
        $user->assignRole('member');
        $member = Member::query()->create([
            'global_user_id' => $user->id,
            'name' => 'Staf Administrasi',
            'nip' => 'ADM-100',
            'unit_id' => $unit->id,
            'status' => 'active',
            'is_active' => true,
        ]);

        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Browser Remote',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => [
                'timezone' => 'Asia/Jakarta',
                'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 0,
                'monthly_late_tolerance_minutes' => 0,
                'fixed' => ['start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
            ],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        WorkSchedule::query()->create([
            'name' => 'Reguler Jumat Pendek',
            'code' => 'REG-FRI',
            'unit_id' => $unit->id,
            'policy_id' => $policy->id,
            'weekly_days_json' => [
                '1' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
                '5' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '08:00', 'end_time' => '15:00', 'break_minutes' => 90],
            ],
            'is_default' => false,
            'is_active' => true,
        ]);

        $checkInService = app(AttendanceCheckInService::class);

        // Friday 2026-08-14: check-in 07:55, check-out 15:05 -> NOT early leave because Friday ends at 15:00
        $fridayCheckIn = $checkInService->checkIn(
            member: $member,
            payload: ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE],
            at: CarbonImmutable::parse('2026-08-14 07:55:00', 'Asia/Jakarta'),
            skipDeviceBinding: true,
        );

        expect($fridayCheckIn->integrity_flags['schedule_source'] ?? null)->toBe(ResolvedDaySchedule::SOURCE_UNIT_SCHEDULE)
            ->and($fridayCheckIn->status)->toBe(Attendance::STATUS_PRESENT);

        $fridayCheckOut = $checkInService->checkOut(
            member: $member,
            payload: ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE],
            at: CarbonImmutable::parse('2026-08-14 15:05:00', 'Asia/Jakarta'),
            skipDeviceBinding: true,
        );

        expect($fridayCheckOut->early_leave_minutes)->toBe(0)
            ->and($fridayCheckOut->status)->toBe(Attendance::STATUS_PRESENT);

        // Monday 2026-08-17: check-in 07:55, check-out 15:05 -> early leave 85 minutes because Monday ends at 16:30
        $checkInService->checkIn(
            member: $member,
            payload: ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE],
            at: CarbonImmutable::parse('2026-08-17 07:55:00', 'Asia/Jakarta'),
            skipDeviceBinding: true,
        );

        $mondayCheckOut = $checkInService->checkOut(
            member: $member,
            payload: ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE],
            at: CarbonImmutable::parse('2026-08-17 15:05:00', 'Asia/Jakarta'),
            skipDeviceBinding: true,
        );

        expect($mondayCheckOut->early_leave_minutes)->toBe(85)
            ->and($mondayCheckOut->status)->toBe(Attendance::STATUS_EARLY_LEAVE);

        // Workspace exposes today_schedule payload
        $workspace = $checkInService->getWorkspaceData($member, CarbonImmutable::parse('2026-08-14 07:50:00', 'Asia/Jakarta'));
        expect($workspace['today_schedule'])->not->toBeNull()
            ->and($workspace['today_schedule']['source'])->toBe(ResolvedDaySchedule::SOURCE_UNIT_SCHEDULE)
            ->and($workspace['today_schedule']['end_time'])->toBe('15:00');
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});

it('evaluates overnight shift roster override and backward-compatible policy fallback on check-in/out', function () use (&$createdTenants): void {
    $tenant = createTenantForScheduleCheckIn($createdTenants, 'tschsft');

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Keamanan', 'code' => 'SEC', 'is_active' => true]);
        $user = User::factory()->create(['name' => 'Petugas Malam']);
        $user->assignRole('member');
        $member = Member::query()->create([
            'global_user_id' => $user->id,
            'name' => 'Petugas Malam',
            'nip' => 'SEC-001',
            'unit_id' => $unit->id,
            'status' => 'active',
            'is_active' => true,
        ]);

        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => [
                'timezone' => 'Asia/Jakarta',
                'allowed_methods' => [AttendancePolicy::METHOD_BROWSER_REMOTE],
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 5,
                'monthly_late_tolerance_minutes' => 30,
                'fixed' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60],
            ],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        // Overnight shift override on 2026-08-20 (21:00 -> 07:00 next day)
        ScheduleOverride::query()->create([
            'member_id' => $member->id,
            'schedule_date' => '2026-08-20',
            'override_type' => ScheduleOverride::TYPE_SHIFT,
            'shift_code' => 'MALAM',
            'start_time' => '21:00',
            'end_time' => '07:00',
            'break_minutes' => 60,
            'crosses_midnight' => true,
            'policy_id' => $policy->id,
            'reason' => 'Jaga malam khusus',
        ]);

        $checkInService = app(AttendanceCheckInService::class);

        // Check-in 21:20 (20 min late, exceeds 5 min daily tolerance) -> late_minutes = 20, shift_code = MALAM
        $nightCheckIn = $checkInService->checkIn(
            member: $member,
            payload: ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE],
            at: CarbonImmutable::parse('2026-08-20 21:20:00', 'Asia/Jakarta'),
            skipDeviceBinding: true,
        );

        expect($nightCheckIn->work_pattern)->toBe(AttendancePolicy::PATTERN_SHIFT)
            ->and($nightCheckIn->shift_code)->toBe('MALAM')
            ->and($nightCheckIn->status)->toBe(Attendance::STATUS_LATE)
            ->and($nightCheckIn->late_minutes)->toBe(20)
            ->and($nightCheckIn->integrity_flags['schedule_source'] ?? null)->toBe(ResolvedDaySchedule::SOURCE_OVERRIDE);

        // Check-out next morning 07:05 -> no early leave, net worked = 585 - 60 = 525 mins
        $nightCheckOut = $checkInService->checkOut(
            member: $member,
            payload: ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE],
            at: CarbonImmutable::parse('2026-08-21 07:05:00', 'Asia/Jakarta'),
            skipDeviceBinding: true,
        );

        expect($nightCheckOut->early_leave_minutes)->toBe(0)
            ->and($nightCheckOut->worked_minutes)->toBe(525);

        // Regular day without override/schedule falls back cleanly to att_policies (policy_fallback)
        $fallbackCheckIn = $checkInService->checkIn(
            member: $member,
            payload: ['method' => AttendancePolicy::METHOD_BROWSER_REMOTE],
            at: CarbonImmutable::parse('2026-08-24 07:50:00', 'Asia/Jakarta'),
            skipDeviceBinding: true,
        );

        expect($fallbackCheckIn->work_pattern)->toBe(AttendancePolicy::PATTERN_FIXED)
            ->and($fallbackCheckIn->status)->toBe(Attendance::STATUS_PRESENT)
            ->and($fallbackCheckIn->integrity_flags['schedule_source'] ?? null)->toBe(ResolvedDaySchedule::SOURCE_POLICY_FALLBACK);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});
