<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AttendancePolicy;
use App\Models\Holiday;
use App\Models\Tenant;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TenantHolidaySeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            $this->seedForCurrentTenant(tenancy()->tenant instanceof Tenant ? tenancy()->tenant : null);

            return;
        }

        // Fallback when invoked directly via `php artisan db:seed --class=TenantHolidaySeeder`.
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
        $year = CarbonImmutable::now(AttendancePolicy::resolveTimezone())->year;

        $definitions = array_merge(
            $this->nationalAndJointLeaveHolidays($year),
            $slug === 'sman1contoh'
                ? $this->schoolCompanyHolidays($year)
                : $this->governmentCompanyHolidays($year),
        );

        DB::transaction(function () use ($definitions): void {
            foreach ($definitions as $definition) {
                $unitCode = $definition['unit_code'] ?? null;
                $unitId = null;

                if (is_string($unitCode) && $unitCode !== '') {
                    $resolvedUnitId = Unit::query()->where('code', $unitCode)->value('id');
                    if (! is_numeric($resolvedUnitId)) {
                        continue;
                    }
                    $unitId = (int) $resolvedUnitId;
                }

                $dateString = (string) $definition['holiday_date'];

                $existingQuery = Holiday::query()->whereDate('holiday_date', $dateString);
                if ($unitId === null) {
                    $existingQuery->whereNull('unit_id');
                } else {
                    $existingQuery->where('unit_id', $unitId);
                }

                $existing = $existingQuery->first();

                $attributes = [
                    'name' => (string) $definition['name'],
                    'holiday_type' => (string) $definition['holiday_type'],
                    'is_recurring' => (bool) ($definition['is_recurring'] ?? false),
                    'notes' => $definition['notes'] ?? null,
                ];

                Holiday::withoutAuditing(function () use ($existing, $dateString, $unitId, $attributes): void {
                    if ($existing instanceof Holiday) {
                        $existing->update($attributes);
                    } else {
                        Holiday::query()->create([
                            'holiday_date' => $dateString,
                            'unit_id' => $unitId,
                            ...$attributes,
                        ]);
                    }
                });
            }
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function nationalAndJointLeaveHolidays(int $year): array
    {
        return [
            [
                'holiday_date' => sprintf('%04d-01-01', $year),
                'name' => 'Tahun Baru Masehi',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => true,
                'notes' => 'Libur nasional tahunan.',
            ],
            [
                'holiday_date' => sprintf('%04d-01-16', $year),
                'name' => 'Isra Mikraj Nabi Muhammad SAW',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-02-17', $year),
                'name' => 'Tahun Baru Imlek',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional.',
            ],
            [
                'holiday_date' => sprintf('%04d-03-19', $year),
                'name' => 'Hari Suci Nyepi',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-03-20', $year),
                'name' => 'Cuti Bersama Idul Fitri',
                'holiday_type' => Holiday::TYPE_JOINT_LEAVE,
                'is_recurring' => false,
                'notes' => 'Sesuai SKB cuti bersama nasional.',
            ],
            [
                'holiday_date' => sprintf('%04d-03-21', $year),
                'name' => 'Hari Raya Idul Fitri (Hari 1)',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-03-22', $year),
                'name' => 'Hari Raya Idul Fitri (Hari 2)',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-03-23', $year),
                'name' => 'Cuti Bersama Idul Fitri',
                'holiday_type' => Holiday::TYPE_JOINT_LEAVE,
                'is_recurring' => false,
                'notes' => 'Sesuai SKB cuti bersama nasional.',
            ],
            [
                'holiday_date' => sprintf('%04d-04-03', $year),
                'name' => 'Wafat Yesus Kristus',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-05-01', $year),
                'name' => 'Hari Buruh Internasional',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => true,
                'notes' => 'Libur nasional tahunan.',
            ],
            [
                'holiday_date' => sprintf('%04d-05-14', $year),
                'name' => 'Kenaikan Yesus Kristus',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-05-27', $year),
                'name' => 'Hari Raya Idul Adha',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-05-31', $year),
                'name' => 'Hari Raya Waisak',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-06-01', $year),
                'name' => 'Hari Lahir Pancasila',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => true,
                'notes' => 'Libur nasional tahunan.',
            ],
            [
                'holiday_date' => sprintf('%04d-06-16', $year),
                'name' => 'Tahun Baru Islam',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-08-17', $year),
                'name' => 'Hari Kemerdekaan Republik Indonesia',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => true,
                'notes' => 'Libur nasional tahunan.',
            ],
            [
                'holiday_date' => sprintf('%04d-08-25', $year),
                'name' => 'Maulid Nabi Muhammad SAW',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => false,
                'notes' => 'Hari libur nasional keagamaan.',
            ],
            [
                'holiday_date' => sprintf('%04d-12-24', $year),
                'name' => 'Cuti Bersama Hari Raya Natal',
                'holiday_type' => Holiday::TYPE_JOINT_LEAVE,
                'is_recurring' => false,
                'notes' => 'Sesuai SKB cuti bersama nasional.',
            ],
            [
                'holiday_date' => sprintf('%04d-12-25', $year),
                'name' => 'Hari Raya Natal',
                'holiday_type' => Holiday::TYPE_NATIONAL,
                'is_recurring' => true,
                'notes' => 'Libur nasional tahunan.',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function governmentCompanyHolidays(int $year): array
    {
        return [
            [
                'holiday_date' => sprintf('%04d-09-10', $year),
                'name' => 'Hari Jadi Instansi',
                'holiday_type' => Holiday::TYPE_COMPANY,
                'is_recurring' => true,
                'unit_code' => null,
                'notes' => 'Libur khusus instansi tahunan.',
            ],
            [
                'holiday_date' => sprintf('%04d-11-20', $year),
                'name' => 'Pemeliharaan Infrastruktur Tahunan PIAK',
                'holiday_type' => Holiday::TYPE_COMPANY,
                'is_recurring' => false,
                'unit_code' => 'PIAK',
                'notes' => 'Contoh libur khusus unit kerja PIAK.',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function schoolCompanyHolidays(int $year): array
    {
        return [
            [
                'holiday_date' => sprintf('%04d-07-15', $year),
                'name' => 'Hari Jadi SMA Negeri 1 Contoh',
                'holiday_type' => Holiday::TYPE_COMPANY,
                'is_recurring' => true,
                'unit_code' => null,
                'notes' => 'Peringatan hari jadi sekolah tahunan.',
            ],
            [
                'holiday_date' => sprintf('%04d-12-29', $year),
                'name' => 'Libur Akhir Semester Ganjil',
                'holiday_type' => Holiday::TYPE_COMPANY,
                'is_recurring' => false,
                'unit_code' => null,
                'notes' => 'Kalender akademik sekolah.',
            ],
        ];
    }
}
