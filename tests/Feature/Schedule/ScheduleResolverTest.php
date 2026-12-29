<?php

declare(strict_types=1);

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\AttendancePolicy;
use App\Models\Delegation;
use App\Models\Holiday;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\ScheduleOverride;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Schedule\ScheduleResolverService;
use App\Services\Schedule\ScheduleScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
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
function createTenantForResolverTest(array &$createdTenants, string $prefix = 'tresolv'): Tenant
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
function createMemberForResolverTest(string $name, ?int $unitId, string $roleName, string $nip): array
{
    $user = User::factory()->create(['name' => $name]);
    $user->assignRole($roleName);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'name' => $name,
        'nip' => $nip,
        'position' => 'Staf',
        'unit_id' => $unitId,
        'status' => 'active',
        'is_active' => true,
    ]);

    return [$user, $member];
}

it('resolves all five schedule priority tiers accurately including holiday conflict, recurring holidays, unit inheritance, and effective dates', function () use (&$createdTenants): void {
    $tenant = createTenantForResolverTest($createdTenants, 'tprio');

    tenancy()->initialize($tenant);
    try {
        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => [
                'timezone' => 'Asia/Jakarta',
                'working_days' => [1, 2, 3, 4, 5],
                'late_tolerance_minutes' => 15,
                'fixed' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 60],
                'shifts' => [
                    ['code' => 'MALAM', 'name' => 'Shift Malam', 'start_time' => '21:00', 'end_time' => '07:00', 'crosses_midnight' => true],
                ],
            ],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $unitParent = Unit::query()->create(['name' => 'Pelayanan Medis', 'code' => 'MED', 'is_active' => true]);
        $unitChild = Unit::query()->create(['name' => 'IGD', 'code' => 'IGD', 'parent_id' => $unitParent->id, 'is_active' => true]);
        $unitOther = Unit::query()->create(['name' => 'Keuangan', 'code' => 'FIN', 'is_active' => true]);

        [, $memberIgd] = createMemberForResolverTest('Perawat IGD', $unitChild->id, 'member', 'IGD-01');
        [, $memberFin] = createMemberForResolverTest('Staf Keuangan', $unitOther->id, 'member', 'FIN-01');

        $resolver = app(ScheduleResolverService::class);

        // Tier 5: Pure policy_fallback when no schedules or holidays exist
        // 2026-08-10 is Monday (ISO 1), 2026-08-15 is Saturday (ISO 6)
        $fallbackMon = $resolver->resolveForMemberOnDate($memberFin, CarbonImmutable::parse('2026-08-10'));
        $fallbackSat = $resolver->resolveForMemberOnDate($memberFin, CarbonImmutable::parse('2026-08-15'));

        expect($fallbackMon->source)->toBe(ResolvedDaySchedule::SOURCE_POLICY_FALLBACK)
            ->and($fallbackMon->isWorkingDay)->toBeTrue()
            ->and($fallbackMon->startTime)->toBe('08:00')
            ->and($fallbackMon->endTime)->toBe('17:00')
            ->and($fallbackMon->lateToleranceMinutes)->toBe(15)
            ->and($fallbackSat->source)->toBe(ResolvedDaySchedule::SOURCE_POLICY_FALLBACK)
            ->and($fallbackSat->isWorkingDay)->toBeFalse();

        // Tier 4b: Global default work schedule (Friday ends 15:00)
        WorkSchedule::query()->create([
            'name' => 'Standar Jumat Pendek',
            'code' => 'STD-JUMAT',
            'unit_id' => null,
            'policy_id' => $policy->id,
            'weekly_days_json' => [
                '1' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '08:00', 'end_time' => '16:30', 'break_minutes' => 60],
                '5' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '08:00', 'end_time' => '15:00', 'break_minutes' => 90],
                '6' => ['is_working_day' => false, 'mode' => 'off'],
            ],
            'is_default' => true,
            'is_active' => true,
        ]);

        // 2026-08-14 is Friday (ISO 5)
        $defaultFri = $resolver->resolveForMemberOnDate($memberFin, CarbonImmutable::parse('2026-08-14'));
        expect($defaultFri->source)->toBe(ResolvedDaySchedule::SOURCE_DEFAULT_SCHEDULE)
            ->and($defaultFri->endTime)->toBe('15:00')
            ->and($defaultFri->breakMinutes)->toBe(90);

        // Tier 4a: Unit schedule on parent unit inherited by child unit (IGD), not sibling unit (Keuangan)
        WorkSchedule::query()->create([
            'name' => 'Jadwal Medis 6 Hari',
            'code' => 'MED-6D',
            'unit_id' => $unitParent->id,
            'policy_id' => $policy->id,
            'weekly_days_json' => [
                '1' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '07:30', 'end_time' => '14:30', 'break_minutes' => 30],
                '6' => ['is_working_day' => true, 'mode' => 'fixed', 'start_time' => '07:30', 'end_time' => '12:30', 'break_minutes' => 0],
            ],
            'is_default' => false,
            'is_active' => true,
        ]);

        $unitInheritedSat = $resolver->resolveForMemberOnDate($memberIgd, CarbonImmutable::parse('2026-08-15'));
        $siblingSat = $resolver->resolveForMemberOnDate($memberFin, CarbonImmutable::parse('2026-08-15'));

        expect($unitInheritedSat->source)->toBe(ResolvedDaySchedule::SOURCE_UNIT_SCHEDULE)
            ->and($unitInheritedSat->isWorkingDay)->toBeTrue()
            ->and($unitInheritedSat->startTime)->toBe('07:30')
            ->and($unitInheritedSat->endTime)->toBe('12:30')
            ->and($siblingSat->source)->toBe(ResolvedDaySchedule::SOURCE_DEFAULT_SCHEDULE)
            ->and($siblingSat->isWorkingDay)->toBeFalse();

        // Tier 3: Individual member schedule with effective_from/effective_to window
        MemberSchedule::query()->create([
            'member_id' => $memberIgd->id,
            'custom_weekly_days_json' => [
                '1' => ['is_working_day' => true, 'mode' => 'flexi', 'earliest_check_in' => '06:00', 'latest_check_in' => '09:00', 'required_daily_minutes' => 420],
            ],
            'effective_from' => '2026-08-10',
            'effective_to' => '2026-08-16',
        ]);

        $memberMonInRange = $resolver->resolveForMemberOnDate($memberIgd, CarbonImmutable::parse('2026-08-10'));
        $memberMonBefore = $resolver->resolveForMemberOnDate($memberIgd, CarbonImmutable::parse('2026-08-03'));

        expect($memberMonInRange->source)->toBe(ResolvedDaySchedule::SOURCE_MEMBER_SCHEDULE)
            ->and($memberMonInRange->workPattern)->toBe(WorkSchedule::MODE_FLEXI)
            ->and($memberMonInRange->requiredDailyMinutes)->toBe(420)
            ->and($memberMonBefore->source)->toBe(ResolvedDaySchedule::SOURCE_UNIT_SCHEDULE)
            ->and($memberMonBefore->startTime)->toBe('07:30');

        // Tier 2: Holidays (recurring national holiday stored in 2024 + unit-scoped holiday on parent unit)
        Holiday::query()->create([
            'holiday_date' => '2024-08-17',
            'name' => 'Hari Kemerdekaan RI',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => true,
            'unit_id' => null,
        ]);

        Holiday::query()->create([
            'holiday_date' => '2026-08-12',
            'name' => 'Sterilisasi Ruang Medis',
            'holiday_type' => Holiday::TYPE_COMPANY,
            'is_recurring' => false,
            'unit_id' => $unitParent->id,
        ]);

        $nationalHoliday = $resolver->resolveForMemberOnDate($memberFin, CarbonImmutable::parse('2026-08-17'));
        $unitHolidayForIgd = $resolver->resolveForMemberOnDate($memberIgd, CarbonImmutable::parse('2026-08-12'));
        $unitHolidayForFin = $resolver->resolveForMemberOnDate($memberFin, CarbonImmutable::parse('2026-08-12'));

        expect($nationalHoliday->source)->toBe(ResolvedDaySchedule::SOURCE_HOLIDAY)
            ->and($nationalHoliday->isHoliday)->toBeTrue()
            ->and($nationalHoliday->isWorkingDay)->toBeFalse()
            ->and($nationalHoliday->holidayName)->toBe('Hari Kemerdekaan RI')
            ->and($unitHolidayForIgd->source)->toBe(ResolvedDaySchedule::SOURCE_HOLIDAY)
            ->and($unitHolidayForIgd->holidayName)->toBe('Sterilisasi Ruang Medis')
            ->and($unitHolidayForFin->source)->not->toBe(ResolvedDaySchedule::SOURCE_HOLIDAY);

        // Tier 1: Roster override beats BOTH recurring national holiday (shift assignment) and regular workday (off)
        ScheduleOverride::query()->create([
            'member_id' => $memberIgd->id,
            'schedule_date' => '2026-08-17',
            'override_type' => ScheduleOverride::TYPE_SHIFT,
            'shift_code' => 'MALAM',
            'policy_id' => $policy->id,
            'reason' => 'Jaga IGD Hari Kemerdekaan',
        ]);

        ScheduleOverride::query()->create([
            'member_id' => $memberFin->id,
            'schedule_date' => '2026-08-14',
            'override_type' => ScheduleOverride::TYPE_OFF,
            'reason' => 'Kompensasi piket akhir pekan',
        ]);

        $overrideShiftOnHoliday = $resolver->resolveForMemberOnDate($memberIgd, CarbonImmutable::parse('2026-08-17'));
        $overrideOffOnFriday = $resolver->resolveForMemberOnDate($memberFin, CarbonImmutable::parse('2026-08-14'));

        expect($overrideShiftOnHoliday->source)->toBe(ResolvedDaySchedule::SOURCE_OVERRIDE)
            ->and($overrideShiftOnHoliday->isWorkingDay)->toBeTrue()
            ->and($overrideShiftOnHoliday->isHoliday)->toBeFalse()
            ->and($overrideShiftOnHoliday->workPattern)->toBe(WorkSchedule::MODE_SHIFT)
            ->and($overrideShiftOnHoliday->shiftCode)->toBe('MALAM')
            ->and($overrideShiftOnHoliday->shiftName)->toBe('Shift Malam')
            ->and($overrideShiftOnHoliday->startTime)->toBe('21:00')
            ->and($overrideShiftOnHoliday->endTime)->toBe('07:00')
            ->and($overrideShiftOnHoliday->crossesMidnight)->toBeTrue()
            ->and($overrideShiftOnHoliday->requiredDailyMinutes)->toBe(600)
            ->and($overrideOffOnFriday->source)->toBe(ResolvedDaySchedule::SOURCE_OVERRIDE)
            ->and($overrideOffOnFriday->isWorkingDay)->toBeFalse()
            ->and($overrideOffOnFriday->workPattern)->toBe(WorkSchedule::MODE_OFF);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});

it('resolves multi-member weekly range in batch without N+1 queries matching single-day resolution', function () use (&$createdTenants): void {
    $tenant = createTenantForResolverTest($createdTenants, 'tbatch');

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);
        $members = collect();

        for ($i = 1; $i <= 5; $i++) {
            [, $member] = createMemberForResolverTest("Pegawai {$i}", $unit->id, 'member', "PGW-0{$i}");
            $members->push($member);
        }

        $resolver = app(ScheduleResolverService::class);
        $from = CarbonImmutable::parse('2026-09-07');
        $to = CarbonImmutable::parse('2026-09-13');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = $resolver->resolveForMembersInRange($members, $from, $to);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Batch resolution over 5 members x 7 days (35 slots) must run in a fixed small number of queries (<= 8).
        expect($queryCount)->toBeLessThanOrEqual(8)
            ->and($batch)->toHaveCount(5);

        foreach ($members as $member) {
            expect($batch[$member->id])->toHaveCount(7);
            $singleMon = $resolver->resolveForMemberOnDate($member, $from);
            expect($batch[$member->id]['2026-09-07']->toArray())->toBe($singleMon->toArray());
        }
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});

it('enforces ScheduleScopeService boundaries for admin_tenant, verifier with delegations, and member', function () use (&$createdTenants): void {
    $tenant = createTenantForResolverTest($createdTenants, 'tscope');

    tenancy()->initialize($tenant);
    try {
        $unitOps = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);
        $unitSubOps = Unit::query()->create(['name' => 'Sub Lapangan', 'code' => 'LPG', 'parent_id' => $unitOps->id, 'is_active' => true]);
        $unitDelegated = Unit::query()->create(['name' => 'Humas', 'code' => 'HMS', 'is_active' => true]);
        $unitOther = Unit::query()->create(['name' => 'Hukum', 'code' => 'HKM', 'is_active' => true]);

        [$adminUser] = createMemberForResolverTest('Admin Tenant', $unitOps->id, 'admin_tenant', 'ADM-01');
        [$verifierUser, $verifierMember] = createMemberForResolverTest('Kepala Ops', $unitOps->id, 'verifier', 'VRF-01');
        $unitOps->update(['leader_member_id' => $verifierMember->id]);

        [, $humasChief] = createMemberForResolverTest('Kepala Humas', $unitDelegated->id, 'verifier', 'VRF-02');
        [, $subMember] = createMemberForResolverTest('Staf Lapangan', $unitSubOps->id, 'member', 'PGW-01');
        [, $delegatedMember] = createMemberForResolverTest('Staf Humas', $unitDelegated->id, 'member', 'PGW-02');
        [$otherUser, $otherMember] = createMemberForResolverTest('Staf Hukum', $unitOther->id, 'member', 'PGW-03');

        Delegation::query()->create([
            'from_member_id' => $humasChief->id,
            'to_member_id' => $verifierMember->id,
            'unit_id' => $unitDelegated->id,
            'starts_at' => CarbonImmutable::now()->subHour(),
            'ends_at' => CarbonImmutable::now()->addDay(),
            'is_active' => true,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $scopeService = app(ScheduleScopeService::class);

        expect($scopeService->canManageMember($adminUser, $otherMember))->toBeTrue()
            ->and($scopeService->canManageMember($verifierUser, $subMember))->toBeTrue()
            ->and($scopeService->canManageMember($verifierUser, $delegatedMember))->toBeTrue()
            ->and($scopeService->canManageMember($verifierUser, $otherMember))->toBeFalse()
            ->and($scopeService->canManageMember($otherUser, $otherMember))->toBeFalse();

        expect(fn () => $scopeService->assertCanManageMember($verifierUser, $otherMember))
            ->toThrow(AuthorizationException::class);

        $verifierVisibleQuery = Member::query()->active();
        $scopeService->scopeManageableMembers($verifierVisibleQuery, $verifierUser);
        $visibleIds = $verifierVisibleQuery->pluck('id')->all();

        expect($visibleIds)->toContain($subMember->id)
            ->and($visibleIds)->toContain($delegatedMember->id)
            ->and($visibleIds)->not->toContain($otherMember->id);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});
