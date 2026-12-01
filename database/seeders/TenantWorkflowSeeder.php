<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\Workflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TenantWorkflowSeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            $this->seedForCurrentTenant(tenancy()->tenant instanceof Tenant ? tenancy()->tenant : null);

            return;
        }

        // Fallback when invoked directly via `db:seed --class=TenantWorkflowSeeder`.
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

        /** @var array<string, string> $roleIds */
        $roleIds = Role::query()
            ->where('guard_name', 'web')
            ->pluck('id', 'name')
            ->all();

        $definitions = $slug === 'sman1contoh'
            ? $this->schoolWorkflows($roleIds)
            : $this->governmentWorkflows($roleIds);

        DB::transaction(function () use ($definitions): void {
            foreach ($definitions as $definition) {
                $unitCode = $definition['unit_code'] ?? null;
                $unitId = is_string($unitCode) && $unitCode !== ''
                    ? Unit::query()->where('code', $unitCode)->value('id')
                    : null;

                $isDefault = (bool) ($definition['is_default'] ?? false);
                $targetType = (string) $definition['target_type'];

                if ($isDefault) {
                    Workflow::query()
                        ->where('target_type', $targetType)
                        ->where('code', '!=', $definition['code'])
                        ->where('is_default', true)
                        ->update(['is_default' => false]);
                }

                Workflow::query()->updateOrCreate(
                    ['code' => $definition['code']],
                    [
                        'name' => $definition['name'],
                        'description' => $definition['description'],
                        'target_type' => $targetType,
                        'unit_id' => is_numeric($unitId) ? (int) $unitId : null,
                        'steps_json' => $definition['steps_json'],
                        'priority' => $definition['priority'],
                        'is_default' => $isDefault,
                        'is_active' => (bool) ($definition['is_active'] ?? true),
                    ],
                );
            }
        });
    }

    /**
     * @param  array<string, string>  $roleIds
     * @return array<int, array<string, mixed>>
     */
    private function governmentWorkflows(array $roleIds): array
    {
        $verifierRoleId = $roleIds['verifier'] ?? null;
        $adminRoleId = $roleIds['admin_tenant'] ?? null;

        return [
            [
                'code' => 'WF-CUTI-ASN',
                'name' => 'Alur Cuti & Izin Reguler ASN',
                'description' => 'Rantai persetujuan standar instansi: atasan langsung unit, pimpinan induk, dan verifikator kepegawaian.',
                'target_type' => Workflow::TARGET_LEAVE_REQUEST,
                'unit_code' => null,
                'priority' => 100,
                'is_default' => true,
                'is_active' => true,
                'steps_json' => [
                    $this->makeStep(1, 'Persetujuan Atasan Langsung', Workflow::APPROVER_UNIT_LEADER, allowDelegation: true),
                    $this->makeStep(2, 'Persetujuan Pimpinan Induk', Workflow::APPROVER_PARENT_UNIT_LEADER, allowDelegation: true),
                    $verifierRoleId !== null
                        ? $this->makeStep(3, 'Verifikasi Administrasi Kepegawaian', Workflow::APPROVER_ROLE, roleId: $verifierRoleId, allowDelegation: true)
                        : $this->makeStep(3, 'Pengesahan Kepala Unit', Workflow::APPROVER_PARENT_UNIT_LEADER, allowDelegation: true),
                ],
            ],
            [
                'code' => 'WF-CUTI-PIAK',
                'name' => 'Alur Khusus Tim TI & Layanan Server',
                'description' => 'Alur persetujuan cepat khusus unit PIAK dengan kontrol akhir admin instansi tanpa pelimpahan delegasi.',
                'target_type' => Workflow::TARGET_LEAVE_REQUEST,
                'unit_code' => 'PIAK',
                'priority' => 30,
                'is_default' => false,
                'is_active' => true,
                'steps_json' => [
                    $this->makeStep(1, 'Persetujuan Kepala Bidang PIAK', Workflow::APPROVER_UNIT_LEADER, allowDelegation: true),
                    $adminRoleId !== null
                        ? $this->makeStep(2, 'Otorisasi Admin Instansi', Workflow::APPROVER_ROLE, roleId: $adminRoleId, allowDelegation: false)
                        : $this->makeStep(2, 'Otorisasi Pimpinan Induk', Workflow::APPROVER_PARENT_UNIT_LEADER, allowDelegation: false),
                ],
            ],
            [
                'code' => 'WF-KOREKSI-PRESENSI',
                'name' => 'Alur Koreksi Presensi & Lupa Absen',
                'description' => 'Validasi berjenjang untuk pengajuan koreksi jam hadir atau kendala perangkat presensi.',
                'target_type' => Workflow::TARGET_ATTENDANCE_CORRECTION,
                'unit_code' => null,
                'priority' => 100,
                'is_default' => true,
                'is_active' => true,
                'steps_json' => [
                    $this->makeStep(1, 'Konfirmasi Atasan Unit', Workflow::APPROVER_UNIT_LEADER, allowDelegation: true),
                    $verifierRoleId !== null
                        ? $this->makeStep(2, 'Validasi Verifikator Presensi', Workflow::APPROVER_ROLE, roleId: $verifierRoleId, allowDelegation: true)
                        : $this->makeStep(2, 'Konfirmasi Pimpinan Induk', Workflow::APPROVER_PARENT_UNIT_LEADER, allowDelegation: true),
                ],
            ],
            [
                'code' => 'WF-CUTI-LAMA',
                'name' => 'Alur Pengajuan Manual Lama (Arsip)',
                'description' => 'Template historis satu langkah sebelum penerapan verifikasi berjenjang.',
                'target_type' => Workflow::TARGET_LEAVE_REQUEST,
                'unit_code' => 'DAFDUK',
                'priority' => 200,
                'is_default' => false,
                'is_active' => false,
                'steps_json' => [
                    $this->makeStep(1, 'Persetujuan Kepala Bidang', Workflow::APPROVER_UNIT_LEADER, allowDelegation: true),
                ],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $roleIds
     * @return array<int, array<string, mixed>>
     */
    private function schoolWorkflows(array $roleIds): array
    {
        $verifierRoleId = $roleIds['verifier'] ?? null;
        $adminRoleId = $roleIds['admin_tenant'] ?? null;

        return [
            [
                'code' => 'WF-GURU-IZIN',
                'name' => 'Alur Izin & Cuti Guru/Tendik',
                'description' => 'Alur standar persetujuan izin mengajar dan cuti pegawai sekolah.',
                'target_type' => Workflow::TARGET_LEAVE_REQUEST,
                'unit_code' => null,
                'priority' => 100,
                'is_default' => true,
                'is_active' => true,
                'steps_json' => [
                    $this->makeStep(1, 'Persetujuan Koordinator Unit', Workflow::APPROVER_UNIT_LEADER, allowDelegation: true),
                    $adminRoleId !== null
                        ? $this->makeStep(2, 'Pengesahan Kepala / Admin Sekolah', Workflow::APPROVER_ROLE, roleId: $adminRoleId, allowDelegation: true)
                        : $this->makeStep(2, 'Pengesahan Pimpinan Sekolah', Workflow::APPROVER_PARENT_UNIT_LEADER, allowDelegation: true),
                ],
            ],
            [
                'code' => 'WF-TU-DINAS',
                'name' => 'Alur Dinas Luar Tata Usaha',
                'description' => 'Persetujuan khusus perjalanan dinas dan koordinasi administrasi unit Tata Usaha.',
                'target_type' => Workflow::TARGET_LEAVE_REQUEST,
                'unit_code' => 'TU',
                'priority' => 40,
                'is_default' => false,
                'is_active' => true,
                'steps_json' => [
                    $this->makeStep(1, 'Persetujuan Kepala Tata Usaha', Workflow::APPROVER_UNIT_LEADER, allowDelegation: true),
                    $this->makeStep(2, 'Persetujuan Pimpinan Sekolah', Workflow::APPROVER_PARENT_UNIT_LEADER, allowDelegation: false),
                ],
            ],
            [
                'code' => 'WF-GURU-KOREKSI',
                'name' => 'Alur Koreksi Presensi Mengajar',
                'description' => 'Pemeriksaan koreksi kehadiran kelas dan piket guru oleh verifikator sekolah.',
                'target_type' => Workflow::TARGET_ATTENDANCE_CORRECTION,
                'unit_code' => null,
                'priority' => 100,
                'is_default' => true,
                'is_active' => true,
                'steps_json' => [
                    $this->makeStep(1, 'Konfirmasi Koordinator Unit', Workflow::APPROVER_UNIT_LEADER, allowDelegation: true),
                    $verifierRoleId !== null
                        ? $this->makeStep(2, 'Validasi Verifikator Sekolah', Workflow::APPROVER_ROLE, roleId: $verifierRoleId, allowDelegation: true)
                        : $this->makeStep(2, 'Konfirmasi Pimpinan Induk', Workflow::APPROVER_PARENT_UNIT_LEADER, allowDelegation: true),
                ],
            ],
        ];
    }

    /**
     * @return array{
     *     step: int,
     *     name: string,
     *     approver_type: string,
     *     approver_role_id: string|null,
     *     approver_member_id: int|null,
     *     allow_delegation: bool,
     *     auto_skip_if_requester_is_approver: bool,
     * }
     */
    private function makeStep(
        int $step,
        string $name,
        string $approverType,
        ?string $roleId = null,
        ?int $memberId = null,
        bool $allowDelegation = true,
        bool $autoSkip = true,
    ): array {
        return [
            'step' => $step,
            'name' => $name,
            'approver_type' => $approverType,
            'approver_role_id' => $roleId,
            'approver_member_id' => $memberId,
            'allow_delegation' => $allowDelegation,
            'auto_skip_if_requester_is_approver' => $autoSkip,
        ];
    }
}
