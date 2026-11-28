<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AttendancePolicy;
use App\Models\Tenant;
use App\Models\Unit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TenantPolicySeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            $this->seedForCurrentTenant(tenancy()->tenant instanceof Tenant ? tenancy()->tenant : null);

            return;
        }

        // Fallback when invoked directly via `db:seed --class=TenantPolicySeeder`.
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
            ? $this->schoolPolicies()
            : $this->governmentPolicies();

        DB::transaction(function () use ($definitions): void {
            foreach ($definitions as $definition) {
                $unitCode = $definition['unit_code'] ?? null;
                $unitId = is_string($unitCode) && $unitCode !== ''
                    ? Unit::query()->where('code', $unitCode)->value('id')
                    : null;

                $isDefault = (bool) ($definition['is_default'] ?? false);

                if ($isDefault) {
                    AttendancePolicy::query()
                        ->where('code', '!=', $definition['code'])
                        ->where('is_default', true)
                        ->update(['is_default' => false]);
                }

                AttendancePolicy::query()->updateOrCreate(
                    ['code' => $definition['code']],
                    [
                        'name' => $definition['name'],
                        'description' => $definition['description'],
                        'unit_id' => is_numeric($unitId) ? (int) $unitId : null,
                        'target_position' => $definition['target_position'] ?? null,
                        'work_pattern' => $definition['work_pattern'],
                        'rules_json' => $definition['rules_json'],
                        'priority' => $definition['priority'],
                        'is_default' => $isDefault,
                        'is_active' => (bool) ($definition['is_active'] ?? true),
                    ],
                );
            }
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function governmentPolicies(): array
    {
        return [
            [
                'code' => 'REG-ASN',
                'name' => 'Jam Kerja Reguler ASN',
                'description' => 'Aturan jam masuk dan pulang standar bagi seluruh pegawai instansi.',
                'unit_code' => null,
                'target_position' => null,
                'work_pattern' => AttendancePolicy::PATTERN_FIXED,
                'priority' => 100,
                'is_default' => true,
                'is_active' => true,
                'rules_json' => [
                    'allowed_methods' => [
                        AttendancePolicy::METHOD_GPS_SELFIE,
                        AttendancePolicy::METHOD_QR_KIOSK,
                        AttendancePolicy::METHOD_WIFI_IP,
                    ],
                    'working_days' => [1, 2, 3, 4, 5],
                    'late_tolerance_minutes' => 15,
                    'monthly_late_tolerance_minutes' => 120,
                    'fixed' => [
                        'start_time' => '07:30',
                        'end_time' => '16:00',
                        'break_minutes' => 60,
                    ],
                    'geofence' => [
                        'enabled' => false,
                        'latitude' => null,
                        'longitude' => null,
                        'radius_meters' => 150,
                    ],
                    'allowed_ips' => ['192.168.1.0/24'],
                ],
            ],
            [
                'code' => 'SHIFT-PIAK',
                'name' => 'Shift Layanan Publik & Server',
                'description' => 'Jadwal shift bergilir untuk unit operasional layanan dan infrastruktur TI.',
                'unit_code' => 'PIAK',
                'target_position' => null,
                'work_pattern' => AttendancePolicy::PATTERN_SHIFT,
                'priority' => 40,
                'is_default' => false,
                'is_active' => true,
                'rules_json' => [
                    'allowed_methods' => [
                        AttendancePolicy::METHOD_QR_KIOSK,
                        AttendancePolicy::METHOD_WIFI_IP,
                    ],
                    'working_days' => [1, 2, 3, 4, 5, 6, 7],
                    'late_tolerance_minutes' => 10,
                    'monthly_late_tolerance_minutes' => 60,
                    'shifts' => [
                        [
                            'code' => 'PAGI',
                            'name' => 'Shift Pagi',
                            'start_time' => '07:00',
                            'end_time' => '15:00',
                            'crosses_midnight' => false,
                        ],
                        [
                            'code' => 'SIANG',
                            'name' => 'Shift Siang',
                            'start_time' => '14:00',
                            'end_time' => '22:00',
                            'crosses_midnight' => false,
                        ],
                        [
                            'code' => 'MALAM',
                            'name' => 'Shift Malam',
                            'start_time' => '21:00',
                            'end_time' => '07:00',
                            'crosses_midnight' => true,
                        ],
                    ],
                    'geofence' => [
                        'enabled' => false,
                        'latitude' => null,
                        'longitude' => null,
                        'radius_meters' => 150,
                    ],
                    'allowed_ips' => ['10.10.0.0/24'],
                ],
            ],
            [
                'code' => 'FLEXI-LAP',
                'name' => 'Flexi-Time Tim Pendataan Lapangan',
                'description' => 'Pemenuhan durasi kerja harian dengan jendela check-in fleksibel bagi petugas lapangan.',
                'unit_code' => 'DAFDUK',
                'target_position' => 'Petugas Lapangan',
                'work_pattern' => AttendancePolicy::PATTERN_FLEXI,
                'priority' => 30,
                'is_default' => false,
                'is_active' => true,
                'rules_json' => [
                    'allowed_methods' => [
                        AttendancePolicy::METHOD_GPS_SELFIE,
                        AttendancePolicy::METHOD_BROWSER_REMOTE,
                    ],
                    'working_days' => [1, 2, 3, 4, 5],
                    'late_tolerance_minutes' => 0,
                    'monthly_late_tolerance_minutes' => 0,
                    'flexi' => [
                        'required_daily_minutes' => 480,
                        'earliest_check_in' => '06:30',
                        'latest_check_in' => '10:30',
                    ],
                    'geofence' => [
                        'enabled' => false,
                        'latitude' => null,
                        'longitude' => null,
                        'radius_meters' => 500,
                    ],
                    'allowed_ips' => [],
                ],
            ],
            [
                'code' => 'WFH-ARCHIVE',
                'name' => 'Kebijakan Transisi WFH (Arsip)',
                'description' => 'Contoh kebijakan nonaktif untuk keperluan audit dan filter status.',
                'unit_code' => null,
                'target_position' => null,
                'work_pattern' => AttendancePolicy::PATTERN_FIXED,
                'priority' => 200,
                'is_default' => false,
                'is_active' => false,
                'rules_json' => [
                    'allowed_methods' => [
                        AttendancePolicy::METHOD_BROWSER_REMOTE,
                    ],
                    'working_days' => [1, 2, 3, 4, 5],
                    'late_tolerance_minutes' => 30,
                    'monthly_late_tolerance_minutes' => 180,
                    'fixed' => [
                        'start_time' => '08:00',
                        'end_time' => '16:00',
                        'break_minutes' => 60,
                    ],
                    'geofence' => [
                        'enabled' => false,
                        'latitude' => null,
                        'longitude' => null,
                        'radius_meters' => 150,
                    ],
                    'allowed_ips' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function schoolPolicies(): array
    {
        return [
            [
                'code' => 'GURU-REG',
                'name' => 'Jam Mengajar Guru & Tendik',
                'description' => 'Jadwal kehadiran reguler untuk pendidik dan tenaga kependidikan sekolah.',
                'unit_code' => null,
                'target_position' => null,
                'work_pattern' => AttendancePolicy::PATTERN_FIXED,
                'priority' => 100,
                'is_default' => true,
                'is_active' => true,
                'rules_json' => [
                    'allowed_methods' => [
                        AttendancePolicy::METHOD_QR_KIOSK,
                        AttendancePolicy::METHOD_GPS_SELFIE,
                    ],
                    'working_days' => [1, 2, 3, 4, 5, 6],
                    'late_tolerance_minutes' => 10,
                    'monthly_late_tolerance_minutes' => 90,
                    'fixed' => [
                        'start_time' => '06:45',
                        'end_time' => '14:30',
                        'break_minutes' => 45,
                    ],
                    'geofence' => [
                        'enabled' => false,
                        'latitude' => null,
                        'longitude' => null,
                        'radius_meters' => 150,
                    ],
                    'allowed_ips' => [],
                ],
            ],
            [
                'code' => 'SHIFT-PIKET',
                'name' => 'Shift Piket Keamanan & Kebersihan',
                'description' => 'Pola shift jaga lingkungan sekolah termasuk shift malam.',
                'unit_code' => 'TU',
                'target_position' => null,
                'work_pattern' => AttendancePolicy::PATTERN_SHIFT,
                'priority' => 50,
                'is_default' => false,
                'is_active' => true,
                'rules_json' => [
                    'allowed_methods' => [
                        AttendancePolicy::METHOD_QR_KIOSK,
                        AttendancePolicy::METHOD_WIFI_IP,
                    ],
                    'working_days' => [1, 2, 3, 4, 5, 6, 7],
                    'late_tolerance_minutes' => 15,
                    'monthly_late_tolerance_minutes' => 90,
                    'shifts' => [
                        [
                            'code' => 'PAGI',
                            'name' => 'Jaga Pagi',
                            'start_time' => '06:00',
                            'end_time' => '14:00',
                            'crosses_midnight' => false,
                        ],
                        [
                            'code' => 'MALAM',
                            'name' => 'Jaga Malam',
                            'start_time' => '20:00',
                            'end_time' => '06:00',
                            'crosses_midnight' => true,
                        ],
                    ],
                    'geofence' => [
                        'enabled' => false,
                        'latitude' => null,
                        'longitude' => null,
                        'radius_meters' => 150,
                    ],
                    'allowed_ips' => [],
                ],
            ],
            [
                'code' => 'FLEXI-EKSKUL',
                'name' => 'Flexi-Time Pembina Ekstrakurikuler',
                'description' => 'Aturan fleksibel bagi pembina kegiatan ekstrakurikuler sekolah.',
                'unit_code' => null,
                'target_position' => 'Pembina',
                'work_pattern' => AttendancePolicy::PATTERN_FLEXI,
                'priority' => 60,
                'is_default' => false,
                'is_active' => true,
                'rules_json' => [
                    'allowed_methods' => [
                        AttendancePolicy::METHOD_GPS_SELFIE,
                        AttendancePolicy::METHOD_BROWSER_REMOTE,
                    ],
                    'working_days' => [1, 2, 3, 4, 5, 6],
                    'late_tolerance_minutes' => 0,
                    'monthly_late_tolerance_minutes' => 0,
                    'flexi' => [
                        'required_daily_minutes' => 360,
                        'earliest_check_in' => '07:00',
                        'latest_check_in' => '13:00',
                    ],
                    'geofence' => [
                        'enabled' => false,
                        'latitude' => null,
                        'longitude' => null,
                        'radius_meters' => 250,
                    ],
                    'allowed_ips' => [],
                ],
            ],
        ];
    }
}
