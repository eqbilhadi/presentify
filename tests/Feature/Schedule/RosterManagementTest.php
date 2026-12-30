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
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
function createRosterTestTenant(array &$createdTenants, string $prefix = 'roster'): Tenant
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
function createRosterMember(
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
function rosterSampleDays(string $endTime = '16:30'): array
{
    $work = [
        'is_working_day' => true,
        'mode' => WorkSchedule::MODE_FIXED,
        'start_time' => '08:00',
        'end_time' => $endTime,
        'break_minutes' => 60,
        'crosses_midnight' => false,
    ];
    $off = [
        'is_working_day' => false,
        'mode' => WorkSchedule::MODE_OFF,
    ];

    return [
        '1' => $work,
        '2' => $work,
        '3' => $work,
        '4' => $work,
        '5' => $work,
        '6' => $off,
        '7' => $off,
    ];
}

it('serves scoped weekly matrix, auto-closes prior member schedules, manages overrides, and blocks out-of-scope verifier with 403', function () use (&$createdTenants): void {
    $tenant = createRosterTestTenant($createdTenants, 'rmtx');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    tenancy()->initialize($tenant);
    try {
        $unitA = Unit::query()->create(['name' => 'Divisi TI', 'code' => 'TI', 'is_active' => true]);
        $unitAChild = Unit::query()->create(['name' => 'Sub Aplikasi', 'code' => 'APP', 'parent_id' => $unitA->id, 'is_active' => true]);
        $unitDelegated = Unit::query()->create(['name' => 'Divisi Data', 'code' => 'DTA', 'is_active' => true]);
        $unitExternal = Unit::query()->create(['name' => 'Divisi Hukum', 'code' => 'HKM', 'is_active' => true]);

        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'code' => 'RST-DEF',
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
            ],
        ]);

        $tplA = WorkSchedule::query()->create([
            'name' => 'Reguler A',
            'code' => 'REG-A',
            'policy_id' => $policy->id,
            'weekly_days_json' => rosterSampleDays('16:30'),
            'is_default' => false,
            'is_active' => true,
        ]);

        $tplB = WorkSchedule::query()->create([
            'name' => 'Reguler B',
            'code' => 'REG-B',
            'policy_id' => $policy->id,
            'weekly_days_json' => rosterSampleDays('17:30'),
            'is_default' => false,
            'is_active' => true,
        ]);

        [$adminUser] = createRosterMember($tenant, 'Admin Roster', $unitA->id, 'admin_tenant', 'ADM-01');
        [$verifierUser, $verifierMember] = createRosterMember($tenant, 'Verifikator TI', $unitA->id, 'verifier', 'VRF-01');
        $unitA->update(['leader_member_id' => $verifierMember->id]);

        [, $delegatorMember] = createRosterMember($tenant, 'Kepala Data', $unitDelegated->id, 'verifier', 'VRF-02');
        [$memberUser, $childMember] = createRosterMember($tenant, 'Staff Aplikasi', $unitAChild->id, 'member', 'NIP-APP');
        [, $externalMember] = createRosterMember($tenant, 'Staff Hukum', $unitExternal->id, 'member', 'NIP-HKM');

        Delegation::query()->create([
            'from_member_id' => $delegatorMember->id,
            'to_member_id' => $verifierMember->id,
            'unit_id' => $unitDelegated->id,
            'starts_at' => CarbonImmutable::now('Asia/Jakarta')->subHour(),
            'ends_at' => CarbonImmutable::now('Asia/Jakarta')->addDays(2),
            'is_active' => true,
        ]);

        Holiday::query()->create([
            'name' => 'Hari Libur Uji',
            'holiday_date' => '2026-12-09',
            'holiday_type' => Holiday::TYPE_NATIONAL,
            'is_recurring' => false,
        ]);

        $initialSchedule = MemberSchedule::query()->create([
            'member_id' => $childMember->id,
            'work_schedule_id' => $tplA->id,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
        ]);

        $externalOverride = ScheduleOverride::query()->create([
            'member_id' => $externalMember->id,
            'schedule_date' => '2026-12-08',
            'override_type' => ScheduleOverride::TYPE_OFF,
            'reason' => 'Libur eksternal',
        ]);

        $externalMemberSchedule = MemberSchedule::query()->create([
            'member_id' => $externalMember->id,
            'work_schedule_id' => $tplA->id,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // 1. Admin sees all 5 members in matrix
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/schedules/roster?week_start=2026-12-09")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/roster/index')
            ->where('scope', 'all')
            ->where('weekStart', '2026-12-07')
            ->where('weekEnd', '2026-12-13')
            ->has('days', 7)
            ->has('rows', 5)
            ->where('summary.total_members', 5)
        );

    // 2. Verifier sees only 4 in-scope members (TI + APP + DTA, excludes HKM)
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->get("{$host}/schedules/roster?week_start=2026-12-07")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/schedules/roster/index')
            ->where('scope', 'unit')
            ->has('rows', 4)
        );

    // 3. Regular member gets 403
    $this->withoutVite()
        ->actingAs($memberUser)
        ->get("{$host}/schedules/roster")
        ->assertForbidden();

    // 4. Verifier assigns new weekly schedule starting 2026-12-14 -> auto-closes previous schedule to 2026-12-13
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/member-schedule", [
            'member_id' => $childMember->id,
            'work_schedule_id' => $tplB->id,
            'effective_from' => '2026-12-14',
            'notes' => 'Pindah ke jadwal B',
            'week_start' => '2026-12-07',
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-07");

    tenancy()->initialize($tenant);
    $initialSchedule->refresh();
    $newSchedule = MemberSchedule::query()
        ->where('member_id', $childMember->id)
        ->whereDate('effective_from', '2026-12-14')
        ->first();
    expect($initialSchedule->effective_to?->toDateString())->toBe('2026-12-13')
        ->and($newSchedule)->not->toBeNull()
        ->and($newSchedule?->work_schedule_id)->toBe($tplB->id)
        ->and($newSchedule?->effective_to)->toBeNull();
    tenancy()->end();
    DB::purge('tenant');

    // 5. Verifier upserts and deletes override for in-scope childMember
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/overrides", [
            'member_id' => $childMember->id,
            'schedule_date' => '2026-12-09',
            'override_type' => ScheduleOverride::TYPE_SHIFT,
            'shift_code' => 'MALAM',
            'reason' => 'Piket hari libur',
            'week_start' => '2026-12-07',
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-07");

    tenancy()->initialize($tenant);
    $createdOverride = ScheduleOverride::query()
        ->where('member_id', $childMember->id)
        ->whereDate('schedule_date', '2026-12-09')
        ->firstOrFail();
    tenancy()->end();
    DB::purge('tenant');

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->delete("{$host}/schedules/roster/overrides/{$createdOverride->id}?week_start=2026-12-07")
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-07");

    tenancy()->initialize($tenant);
    expect(ScheduleOverride::query()->whereKey($createdOverride->id)->exists())->toBeFalse();
    tenancy()->end();
    DB::purge('tenant');

    // 6. Verifier blocked with 403 when touching externalMember (weekly assign, upsert override, delete override)
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/member-schedule", [
            'member_id' => $externalMember->id,
            'work_schedule_id' => $tplB->id,
            'effective_from' => '2026-12-14',
        ])
        ->assertForbidden();

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/overrides", [
            'member_id' => $externalMember->id,
            'schedule_date' => '2026-12-10',
            'override_type' => ScheduleOverride::TYPE_OFF,
        ])
        ->assertForbidden();

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->delete("{$host}/schedules/roster/overrides/{$externalOverride->id}")
        ->assertForbidden();

    // 7. Cancel member weekly schedule: verifier blocked on externalMember, allowed on childMember (and restores prior schedule)
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->delete("{$host}/schedules/roster/member-schedule/{$externalMemberSchedule->id}")
        ->assertForbidden();

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->delete("{$host}/schedules/roster/member-schedule/{$newSchedule->id}?week_start=2026-12-07")
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-07");

    tenancy()->initialize($tenant);
    $initialSchedule->refresh();
    expect(MemberSchedule::query()->whereKey($newSchedule->id)->exists())->toBeFalse()
        ->and($initialSchedule->effective_to)->toBeNull();
    tenancy()->end();
    DB::purge('tenant');

    // Deleting the remaining initial schedule cleanly removes all individual assignments for childMember
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->delete("{$host}/schedules/roster/member-schedule/{$initialSchedule->id}?week_start=2026-12-07")
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-07");

    tenancy()->initialize($tenant);
    expect(MemberSchedule::query()->where('member_id', $childMember->id)->count())->toBe(0);
    tenancy()->end();
});

it('handles atomic bulk assign, copy previous week with overwrite toggle, and CSV export/import with strict rollback on errors', function () use (&$createdTenants): void {
    $tenant = createRosterTestTenant($createdTenants, 'rbulk');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $host = "http://{$tenant->slug}.{$baseDomain}";

    tenancy()->initialize($tenant);
    try {
        $unitOps = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);
        $unitExt = Unit::query()->create(['name' => 'Keuangan', 'code' => 'FIN', 'is_active' => true]);

        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'code' => 'BLK-DEF',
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

        $tpl = WorkSchedule::query()->create([
            'name' => 'Template Operasional',
            'code' => 'OPS-TPL',
            'policy_id' => $policy->id,
            'weekly_days_json' => rosterSampleDays('16:00'),
            'is_default' => true,
            'is_active' => true,
        ]);

        [$adminUser] = createRosterMember($tenant, 'Admin Bulk', $unitOps->id, 'admin_tenant', 'ADM-BLK');
        [$verifierUser, $verifierMember] = createRosterMember($tenant, 'Verif Ops', $unitOps->id, 'verifier', 'VRF-OPS');
        $unitOps->update(['leader_member_id' => $verifierMember->id]);

        [, $opsMember1] = createRosterMember($tenant, 'Budi Ops', $unitOps->id, 'member', 'NIP-OPS-1');
        [, $opsMember2] = createRosterMember($tenant, 'Sari Ops', $unitOps->id, 'member', 'NIP-OPS-2');
        [, $finMember] = createRosterMember($tenant, 'Dina Fin', $unitExt->id, 'member', 'NIP-FIN-1');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    // 1. Verifier bulk assign mixing in-scope + out-of-scope member -> 403 and 0 rows written
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/bulk-assign", [
            'mode' => 'weekly_template',
            'member_ids' => [$opsMember1->id, $finMember->id],
            'work_schedule_id' => $tpl->id,
            'effective_from' => '2026-12-07',
        ])
        ->assertForbidden();

    tenancy()->initialize($tenant);
    expect(MemberSchedule::query()->count())->toBe(0);
    tenancy()->end();
    DB::purge('tenant');

    // 2. Verifier bulk assign date_override for 2 in-scope members across 2 dates -> 4 overrides created
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/bulk-assign", [
            'mode' => 'date_override',
            'member_ids' => [$opsMember1->id, $opsMember2->id],
            'date_from' => '2026-12-07',
            'date_to' => '2026-12-08',
            'override_type' => ScheduleOverride::TYPE_SHIFT,
            'shift_code' => 'PAGI',
            'reason' => 'Roster shift pagi minggu 1',
            'week_start' => '2026-12-07',
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-07");

    tenancy()->initialize($tenant);
    expect(ScheduleOverride::query()->count())->toBe(4);

    // Pre-create 1 conflicting override on target week (2026-12-14) for opsMember1
    ScheduleOverride::query()->create([
        'member_id' => $opsMember1->id,
        'schedule_date' => '2026-12-14',
        'override_type' => ScheduleOverride::TYPE_OFF,
        'reason' => 'Libur khusus sudah ada',
    ]);
    tenancy()->end();
    DB::purge('tenant');

    // 3. Copy previous week (2026-12-07 -> 2026-12-14) with overwrite_existing = false -> 3 copied, 1 preserved
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/copy-previous-week", [
            'week_start' => '2026-12-14',
            'overwrite_existing' => false,
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-14");

    tenancy()->initialize($tenant);
    $preserved = ScheduleOverride::query()
        ->where('member_id', $opsMember1->id)
        ->whereDate('schedule_date', '2026-12-14')
        ->firstOrFail();
    $copiedTargetCount = ScheduleOverride::query()
        ->whereDate('schedule_date', '>=', '2026-12-14')
        ->whereDate('schedule_date', '<=', '2026-12-20')
        ->count();
    expect($preserved->override_type)->toBe(ScheduleOverride::TYPE_OFF)
        ->and($copiedTargetCount)->toBe(4);
    tenancy()->end();
    DB::purge('tenant');

    // Copy again with overwrite_existing = true -> existing OFF overwritten by PAGI shift
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/copy-previous-week", [
            'week_start' => '2026-12-14',
            'overwrite_existing' => true,
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-14");

    tenancy()->initialize($tenant);
    $preserved->refresh();
    expect($preserved->override_type)->toBe(ScheduleOverride::TYPE_SHIFT)
        ->and($preserved->shift_code)->toBe('PAGI');
    tenancy()->end();
    DB::purge('tenant');

    // Verifier copying external unit_id -> 403
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/copy-previous-week", [
            'week_start' => '2026-12-14',
            'unit_id' => $unitExt->id,
        ])
        ->assertForbidden();

    // 4. CSV export for verifier includes NIP-OPS-1 but NEVER leaks NIP-FIN-1
    $exportResponse = $this->withoutVite()
        ->actingAs($verifierUser)
        ->get("{$host}/schedules/roster/export?week_start=2026-12-14")
        ->assertOk();

    $csvOutput = $exportResponse->streamedContent();
    expect($csvOutput)->toContain('nip,member_name,unit_name,schedule_date,override_type')
        ->and($csvOutput)->toContain('NIP-OPS-1')
        ->and($csvOutput)->not->toContain('NIP-FIN-1')
        ->and($csvOutput)->toContain(ResolvedDaySchedule::SOURCE_OVERRIDE);

    // Sample template download works
    $templateResponse = $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$host}/schedules/roster/export?template=1")
        ->assertOk();
    expect($templateResponse->streamedContent())->toContain('nip,schedule_date,override_type');

    // 5. CSV import with 1 valid row + 1 out-of-scope row for verifier -> atomic abort (0 rows added)
    $badScopeCsv = implode("\n", [
        'nip,schedule_date,override_type,shift_code,start_time,end_time,break_minutes,crosses_midnight,reason',
        'NIP-OPS-1,2026-12-21,working,,09:00,17:00,60,0,Jadwal baru valid',
        'NIP-FIN-1,2026-12-21,off,,,,0,0,Di luar unit verifikator',
    ]);
    $badScopeFile = UploadedFile::fake()->createWithContent('bad-scope.csv', $badScopeCsv);

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/import", [
            'file' => $badScopeFile,
            'week_start' => '2026-12-21',
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-21");

    tenancy()->initialize($tenant);
    expect(ScheduleOverride::query()->whereDate('schedule_date', '2026-12-21')->count())->toBe(0);
    tenancy()->end();
    DB::purge('tenant');

    // 6. Valid CSV import for verifier -> writes both rows atomically
    $validCsv = implode("\n", [
        'nip,schedule_date,override_type,shift_code,start_time,end_time,break_minutes,crosses_midnight,reason',
        'NIP-OPS-1,2026-12-21,working,,09:00,17:00,60,0,Impor kerja',
        'NIP-OPS-2,2026-12-21,off,,,,0,0,Impor libur',
    ]);
    $validFile = UploadedFile::fake()->createWithContent('valid-roster.csv', $validCsv);

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/import", [
            'file' => $validFile,
            'week_start' => '2026-12-21',
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-21");

    tenancy()->initialize($tenant);
    $imported1 = ScheduleOverride::query()
        ->where('member_id', $opsMember1->id)
        ->whereDate('schedule_date', '2026-12-21')
        ->first();
    $imported2 = ScheduleOverride::query()
        ->where('member_id', $opsMember2->id)
        ->whereDate('schedule_date', '2026-12-21')
        ->first();

    expect($imported1)->not->toBeNull()
        ->and($imported1?->override_type)->toBe(ScheduleOverride::TYPE_WORKING)
        ->and($imported1?->start_time)->toBe('09:00')
        ->and($imported2)->not->toBeNull()
        ->and($imported2?->override_type)->toBe(ScheduleOverride::TYPE_OFF);
    tenancy()->end();
    DB::purge('tenant');

    // 7. Bulk clear_override: mixing out-of-scope member rejected 403 (0 deleted), in-scope range clears cleanly
    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/bulk-assign", [
            'mode' => 'clear_override',
            'member_ids' => [$opsMember1->id, $finMember->id],
            'date_from' => '2026-12-07',
            'date_to' => '2026-12-08',
        ])
        ->assertForbidden();

    tenancy()->initialize($tenant);
    expect(ScheduleOverride::query()->whereDate('schedule_date', '>=', '2026-12-07')->whereDate('schedule_date', '<=', '2026-12-08')->count())->toBe(4);
    tenancy()->end();
    DB::purge('tenant');

    $this->withoutVite()
        ->actingAs($verifierUser)
        ->post("{$host}/schedules/roster/bulk-assign", [
            'mode' => 'clear_override',
            'member_ids' => [$opsMember1->id, $opsMember2->id],
            'date_from' => '2026-12-07',
            'date_to' => '2026-12-08',
            'week_start' => '2026-12-07',
        ])
        ->assertRedirect("{$host}/schedules/roster?week_start=2026-12-07");

    tenancy()->initialize($tenant);
    expect(ScheduleOverride::query()->whereDate('schedule_date', '>=', '2026-12-07')->whereDate('schedule_date', '<=', '2026-12-08')->count())->toBe(0)
        ->and(ScheduleOverride::query()->whereDate('schedule_date', '>=', '2026-12-14')->whereDate('schedule_date', '<=', '2026-12-20')->count())->toBe(4);
    tenancy()->end();
});
