<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Member;
use App\Models\Tenant;
use App\Models\Unit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TenantUnitSeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            $this->seedForCurrentTenant(tenancy()->tenant instanceof Tenant ? tenancy()->tenant : null);

            return;
        }

        // Fallback when invoked directly via `db:seed --class=TenantUnitSeeder` outside `tenants:seed`.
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
            ? $this->schoolUnits()
            : $this->governmentUnits();

        $defaultLeaderId = Member::query()->active()->orderBy('id')->value('id');
        $leaderId = is_numeric($defaultLeaderId) ? (int) $defaultLeaderId : null;

        DB::transaction(function () use ($definitions, $leaderId): void {
            $this->seedBranch($definitions, null, $leaderId);
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     */
    private function seedBranch(array $nodes, ?int $parentId, ?int $defaultLeaderId): void
    {
        foreach ($nodes as $index => $node) {
            /** @var string $code */
            $code = $node['code'];
            /** @var string $name */
            $name = $node['name'];
            $isActive = (bool) ($node['is_active'] ?? true);
            $assignLeader = $parentId === null && $index === 0 && $defaultLeaderId !== null;

            $unit = Unit::query()->updateOrCreate(
                ['code' => $code],
                [
                    'parent_id' => $parentId,
                    'name' => $name,
                    'leader_member_id' => $assignLeader ? $defaultLeaderId : null,
                    'is_active' => $isActive,
                ],
            );

            /** @var array<int, array<string, mixed>> $children */
            $children = $node['children'] ?? [];
            if ($children !== []) {
                $this->seedBranch($children, $unit->id, $defaultLeaderId);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function governmentUnits(): array
    {
        return [
            [
                'code' => 'SEK',
                'name' => 'Sekretariat',
                'children' => [
                    [
                        'code' => 'SEK-UMM',
                        'name' => 'Subbagian Umum dan Kepegawaian',
                    ],
                    [
                        'code' => 'SEK-KEU',
                        'name' => 'Subbagian Perencanaan dan Keuangan',
                    ],
                ],
            ],
            [
                'code' => 'DAFDUK',
                'name' => 'Bidang Pelayanan Pendaftaran Penduduk',
                'children' => [
                    [
                        'code' => 'DAF-IDP',
                        'name' => 'Seksi Identitas Penduduk',
                    ],
                    [
                        'code' => 'DAF-PDP',
                        'name' => 'Seksi Pindah Datang dan Pendataan',
                    ],
                ],
            ],
            [
                'code' => 'CAPIL',
                'name' => 'Bidang Pelayanan Pencatatan Sipil',
                'children' => [
                    [
                        'code' => 'CAP-LHM',
                        'name' => 'Seksi Kelahiran dan Kematian',
                    ],
                    [
                        'code' => 'CAP-KWN',
                        'name' => 'Seksi Perkawinan dan Perceraian',
                    ],
                ],
            ],
            [
                'code' => 'PIAK',
                'name' => 'Bidang Pengelolaan Informasi Administrasi',
                'children' => [
                    [
                        'code' => 'PIAK-SIA',
                        'name' => 'Seksi Sistem Informasi Administrasi',
                        'children' => [
                            [
                                'code' => 'PIAK-OPS',
                                'name' => 'Tim Operasional Server dan Jaringan',
                            ],
                        ],
                    ],
                    [
                        'code' => 'PIAK-DAT',
                        'name' => 'Seksi Pengolahan dan Penyajian Data',
                    ],
                ],
            ],
            [
                'code' => 'ARS-OLD',
                'name' => 'Unit Arsip Transisi',
                'is_active' => false,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function schoolUnits(): array
    {
        return [
            [
                'code' => 'PIMPINAN',
                'name' => 'Pimpinan Sekolah',
                'children' => [
                    [
                        'code' => 'WAK-KUR',
                        'name' => 'Wakil Kepala Bidang Kurikulum',
                    ],
                    [
                        'code' => 'WAK-KES',
                        'name' => 'Wakil Kepala Bidang Kesiswaan',
                    ],
                    [
                        'code' => 'WAK-SAR',
                        'name' => 'Wakil Kepala Bidang Sarana Prasarana',
                    ],
                ],
            ],
            [
                'code' => 'AKD',
                'name' => 'Rombongan Belajar',
                'children' => [
                    [
                        'code' => 'KLS-10',
                        'name' => 'Tingkat X',
                        'children' => [
                            ['code' => 'X-IPA-1', 'name' => 'Kelas X IPA 1'],
                            ['code' => 'X-IPS-1', 'name' => 'Kelas X IPS 1'],
                        ],
                    ],
                    [
                        'code' => 'KLS-11',
                        'name' => 'Tingkat XI',
                    ],
                    [
                        'code' => 'KLS-12',
                        'name' => 'Tingkat XII',
                    ],
                ],
            ],
            [
                'code' => 'TU',
                'name' => 'Tata Usaha Sekolah',
            ],
        ];
    }
}
