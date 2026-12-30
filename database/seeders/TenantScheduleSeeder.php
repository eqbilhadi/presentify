<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\ScheduleOverride;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TenantScheduleSeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            $this->seedForCurrentTenant(tenancy()->tenant instanceof Tenant ? tenancy()->tenant : null);

            return;
        }

        // Fallback when invoked directly via `php artisan db:seed --class=TenantScheduleSeeder`.
        Tenant::query()->each(function (Tenant $tenant): void {
            tenancy()->initialize($tenant);

            try {
                $this->seedForCurrentTenant($tenant);
            } finally {
                tenancy()->end();
                DB::purge('tenant');
            }
        });
    }

    private function seedForCurrentTenant(?Tenant $tenant): void
    {
        $slug = strtolower($tenant instanceof Tenant ? $tenant->slug : '');
        $definitions = $slug === 'sman1contoh'
            ? $this->schoolTemplates()
            : $this->governmentTemplates();

        DB::transaction(function () use ($definitions): void {
            $defaultSchedule = null;

            foreach ($definitions as $definition) {
                $unitCode = $definition['unit_code'] ?? null;
                $unitId = is_string($unitCode) && $unitCode !== ''
                    ? Unit::query()->where('code', $unitCode)->value('id')
                    : null;

                $policyCode = $definition['policy_code'] ?? null;
                $policyId = is_string($policyCode) && $policyCode !== ''
                    ? AttendancePolicy::query()->where('code', $policyCode)->value('id')
                    : null;

                $isDefault = (bool) ($definition['is_default'] ?? false) && ! is_numeric($unitId);

                if ($isDefault) {
                    WorkSchedule::withoutAuditing(function () use ($definition): void {
                        WorkSchedule::query()
                            ->where('code', '!=', $definition['code'])
                            ->where('is_default', true)
                            ->update(['is_default' => false]);
                    });
                }

                $schedule = WorkSchedule::withoutAuditing(function () use (
                    $definition,
                    $unitId,
                    $policyId,
                    $isDefault,
                ): WorkSchedule {
                    return WorkSchedule::query()->updateOrCreate(
                        ['code' => $definition['code']],
                        [
                            'name' => $definition['name'],
                            'description' => $definition['description'],
                            'unit_id' => is_numeric($unitId) ? (int) $unitId : null,
                            'policy_id' => is_numeric($policyId) ? (int) $policyId : null,
                            'weekly_days_json' => $definition['weekly_days_json'],
                            'is_default' => $isDefault,
                            'is_active' => (bool) ($definition['is_active'] ?? true),
                        ],
                    );
                });

                if ($isDefault) {
                    $defaultSchedule = $schedule;
                }
            }

            if ($defaultSchedule instanceof WorkSchedule) {
                $this->seedSampleMemberAssignmentsAndOverrides($defaultSchedule);
            }
        });
    }

    private function seedSampleMemberAssignmentsAndOverrides(WorkSchedule $defaultSchedule): void
    {
        $activeMembers = Member::query()
            ->active()
            ->orderBy('id')
            ->limit(3)
            ->get();

        if ($activeMembers->isEmpty()) {
            return;
        }

        $timezone = AttendancePolicy::resolveTimezone();
        $now = CarbonImmutable::now($timezone);
        $monthStart = $now->startOfMonth()->toDateString();
        $weekStart = $now->startOfWeek(CarbonInterface::MONDAY)->startOfDay();

        foreach ($activeMembers as $member) {
            $hasExisting = MemberSchedule::query()
                ->where('member_id', $member->id)
                ->exists();

            if (! $hasExisting) {
                MemberSchedule::withoutAuditing(function () use ($member, $defaultSchedule, $monthStart): void {
                    MemberSchedule::query()->create([
                        'member_id' => $member->id,
                        'work_schedule_id' => $defaultSchedule->id,
                        'effective_from' => $monthStart,
                        'effective_to' => null,
                        'notes' => 'Penugasan jadwal mingguan awal (seeder).',
                    ]);
                });
            }
        }

        // Seed 1 sample Saturday working override for the first member so /schedules/roster has live data.
        $firstMember = $activeMembers->first();
        $saturdayDate = $weekStart->addDays(5)->toDateString();
        $exists = ScheduleOverride::query()
            ->where('member_id', $firstMember->id)
            ->whereDate('schedule_date', $saturdayDate)
            ->exists();

        if (! $exists) {
            ScheduleOverride::withoutAuditing(function () use ($firstMember, $saturdayDate): void {
                ScheduleOverride::query()->create([
                    'member_id' => $firstMember->id,
                    'schedule_date' => $saturdayDate,
                    'override_type' => ScheduleOverride::TYPE_WORKING,
                    'start_time' => '08:00',
                    'end_time' => '13:00',
                    'break_minutes' => 0,
                    'crosses_midnight' => false,
                    'reason' => 'Piket layanan akhir pekan (contoh seeder).',
                ]);
            });
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function governmentTemplates(): array
    {
        $asnRegular = $this->fixedDay('07:30', '16:00', 60, 450);
        $asnShortFriday = $this->fixedDay('07:30', '15:00', 90, 360);
        $off = $this->offDay();

        $shiftMorning = $this->shiftDay('PAGI', '07:00', '15:00', 60, false, 420);
        $shiftMorningFri = $this->shiftDay('PAGI', '07:00', '15:00', 90, false, 390);
        $shiftSaturday = $this->shiftDay('PAGI', '07:00', '13:00', 0, false, 360);

        $flexiRegular = $this->flexiDay('06:30', '10:30', 480);
        $flexiFriday = $this->flexiDay('06:30', '10:00', 390);

        return [
            [
                'code' => 'WS-ASN-5D',
                'name' => 'Reguler ASN 5 Hari (Jumat Pendek)',
                'description' => 'Jadwal standar instansi Senin-Kamis 07:30-16:00 dan Jumat pulang lebih awal 15:00.',
                'unit_code' => null,
                'policy_code' => 'REG-ASN',
                'is_default' => true,
                'is_active' => true,
                'weekly_days_json' => [
                    '1' => $asnRegular,
                    '2' => $asnRegular,
                    '3' => $asnRegular,
                    '4' => $asnRegular,
                    '5' => $asnShortFriday,
                    '6' => $off,
                    '7' => $off,
                ],
            ],
            [
                'code' => 'WS-PIAK-SHIFT',
                'name' => 'Operasional Shift Layanan & Server (6 Hari)',
                'description' => 'Template jadwal shift unit PIAK termasuk piket hari Sabtu.',
                'unit_code' => 'PIAK',
                'policy_code' => 'SHIFT-PIAK',
                'is_default' => false,
                'is_active' => true,
                'weekly_days_json' => [
                    '1' => $shiftMorning,
                    '2' => $shiftMorning,
                    '3' => $shiftMorning,
                    '4' => $shiftMorning,
                    '5' => $shiftMorningFri,
                    '6' => $shiftSaturday,
                    '7' => $off,
                ],
            ],
            [
                'code' => 'WS-DAFDUK-FLEXI',
                'name' => 'Flexi-Time Tim Pendataan Lapangan',
                'description' => 'Jadwal fleksibel pemenuhan durasi harian untuk unit pendataan lapangan.',
                'unit_code' => 'DAFDUK',
                'policy_code' => 'FLEXI-LAP',
                'is_default' => false,
                'is_active' => true,
                'weekly_days_json' => [
                    '1' => $flexiRegular,
                    '2' => $flexiRegular,
                    '3' => $flexiRegular,
                    '4' => $flexiRegular,
                    '5' => $flexiFriday,
                    '6' => $off,
                    '7' => $off,
                ],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function schoolTemplates(): array
    {
        $schoolRegular = $this->fixedDay('06:45', '14:30', 45, 420);
        $schoolFriday = $this->fixedDay('06:45', '11:30', 0, 285);
        $schoolSaturday = $this->fixedDay('06:45', '12:30', 0, 345);
        $off = $this->offDay();

        $shiftPiket = $this->shiftDay('PAGI', '06:00', '14:00', 60, false, 420);

        return [
            [
                'code' => 'WS-GURU-6D',
                'name' => 'Jadwal Guru & Tendik 6 Hari (Jumat & Sabtu Pendek)',
                'description' => 'Jadwal KBM Senin-Kamis reguler, Jumat hingga 11:30, dan Sabtu hingga 12:30.',
                'unit_code' => null,
                'policy_code' => 'GURU-REG',
                'is_default' => true,
                'is_active' => true,
                'weekly_days_json' => [
                    '1' => $schoolRegular,
                    '2' => $schoolRegular,
                    '3' => $schoolRegular,
                    '4' => $schoolRegular,
                    '5' => $schoolFriday,
                    '6' => $schoolSaturday,
                    '7' => $off,
                ],
            ],
            [
                'code' => 'WS-TU-SHIFT',
                'name' => 'Shift Piket Keamanan & Kebersihan Sekolah',
                'description' => 'Template shift 6 hari untuk unit tata usaha dan keamanan sekolah.',
                'unit_code' => 'TU',
                'policy_code' => 'SHIFT-PIKET',
                'is_default' => false,
                'is_active' => true,
                'weekly_days_json' => [
                    '1' => $shiftPiket,
                    '2' => $shiftPiket,
                    '3' => $shiftPiket,
                    '4' => $shiftPiket,
                    '5' => $shiftPiket,
                    '6' => $shiftPiket,
                    '7' => $off,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fixedDay(string $start, string $end, int $breakMinutes, int $requiredMinutes): array
    {
        return [
            'is_working_day' => true,
            'mode' => WorkSchedule::MODE_FIXED,
            'start_time' => $start,
            'end_time' => $end,
            'break_minutes' => $breakMinutes,
            'crosses_midnight' => false,
            'shift_code' => null,
            'earliest_check_in' => null,
            'latest_check_in' => null,
            'required_daily_minutes' => $requiredMinutes,
            'late_tolerance_minutes' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shiftDay(
        string $shiftCode,
        string $start,
        string $end,
        int $breakMinutes,
        bool $crossesMidnight,
        int $requiredMinutes,
    ): array {
        return [
            'is_working_day' => true,
            'mode' => WorkSchedule::MODE_SHIFT,
            'start_time' => $start,
            'end_time' => $end,
            'break_minutes' => $breakMinutes,
            'crosses_midnight' => $crossesMidnight,
            'shift_code' => $shiftCode,
            'earliest_check_in' => null,
            'latest_check_in' => null,
            'required_daily_minutes' => $requiredMinutes,
            'late_tolerance_minutes' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function flexiDay(string $earliest, string $latest, int $requiredMinutes): array
    {
        return [
            'is_working_day' => true,
            'mode' => WorkSchedule::MODE_FLEXI,
            'start_time' => null,
            'end_time' => null,
            'break_minutes' => 0,
            'crosses_midnight' => false,
            'shift_code' => null,
            'earliest_check_in' => $earliest,
            'latest_check_in' => $latest,
            'required_daily_minutes' => $requiredMinutes,
            'late_tolerance_minutes' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function offDay(): array
    {
        return [
            'is_working_day' => false,
            'mode' => WorkSchedule::MODE_OFF,
            'start_time' => null,
            'end_time' => null,
            'break_minutes' => 0,
            'crosses_midnight' => false,
            'shift_code' => null,
            'earliest_check_in' => null,
            'latest_check_in' => null,
            'required_daily_minutes' => 0,
            'late_tolerance_minutes' => null,
        ];
    }
}
