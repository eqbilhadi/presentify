<?php

declare(strict_types=1);

namespace App\Services\Workflow;

use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\Role;
use App\Models\Unit;
use App\Models\Workflow;
use App\Services\Organization\UnitHierarchyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkflowDefinitionService
{
    public function __construct(
        private readonly UnitHierarchyService $unitHierarchyService,
    ) {}

    /**
     * @return array{
     *     workflows: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         active: int,
     *         default_count: int,
     *         unit_scoped: int,
     *     },
     *     unit_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         depth: int,
     *         path: string,
     *         is_active: bool,
     *     }>,
     *     role_options: array<int, array{id: string, name: string}>,
     *     member_options: array<int, array{id: int, name: string, nip: string|null, position: string|null}>,
     *     target_type_options: array<int, array{value: string, label: string}>,
     *     approver_type_options: array<int, array{value: string, label: string, description: string}>,
     * }
     */
    public function getWorkspaceData(
        ?string $search = null,
        ?string $targetType = null,
        ?string $status = null,
    ): array {
        $allWorkflows = Workflow::query()
            ->with('unit:id,name,code,depth,path')
            ->orderByDesc('is_default')
            ->orderBy('priority')
            ->orderBy('name')
            ->get();

        $total = $allWorkflows->count();
        $active = $allWorkflows->where('is_active', true)->count();
        $defaultCount = $allWorkflows->where('is_default', true)->count();
        $unitScoped = $allWorkflows->whereNotNull('unit_id')->count();

        $filtered = $allWorkflows;

        if ($targetType !== null && in_array($targetType, Workflow::TARGET_TYPES, true)) {
            $filtered = $filtered->where('target_type', $targetType);
        }

        if ($status === 'active') {
            $filtered = $filtered->where('is_active', true);
        } elseif ($status === 'inactive') {
            $filtered = $filtered->where('is_active', false);
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (Workflow $workflow) use ($term): bool {
                $haystacks = [
                    strtolower($workflow->name),
                    strtolower((string) ($workflow->code ?? '')),
                    strtolower((string) ($workflow->description ?? '')),
                    strtolower($workflow->unit instanceof Unit ? $workflow->unit->name : ''),
                ];

                foreach ($haystacks as $value) {
                    if ($value !== '' && str_contains($value, $term)) {
                        return true;
                    }
                }

                return false;
            });
        }

        $workflowsPayload = $filtered->values()->map(function (Workflow $workflow): array {
            return [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'code' => $workflow->code,
                'description' => $workflow->description,
                'target_type' => $workflow->target_type,
                'unit_id' => $workflow->unit_id,
                'unit' => $workflow->unit instanceof Unit ? [
                    'id' => $workflow->unit->id,
                    'name' => $workflow->unit->name,
                    'code' => $workflow->unit->code,
                    'depth' => $workflow->unit->depth,
                    'path' => $workflow->unit->path,
                ] : null,
                'steps' => $this->normalizeSteps($workflow->steps_json),
                'priority' => $workflow->priority,
                'is_default' => $workflow->is_default,
                'is_active' => $workflow->is_active,
            ];
        })->all();

        $unitOptions = Unit::query()
            ->orderBy('path')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'depth', 'path', 'is_active'])
            ->map(static fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => $unit->name,
                'code' => $unit->code,
                'depth' => $unit->depth,
                'path' => $unit->path,
                'is_active' => $unit->is_active,
            ])
            ->values()
            ->all();

        $roleOptions = Role::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
            ])
            ->values()
            ->all();

        $memberOptions = Member::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'nip', 'position'])
            ->map(static fn (Member $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'nip' => $member->nip,
                'position' => $member->position,
            ])
            ->values()
            ->all();

        return [
            'workflows' => $workflowsPayload,
            'summary' => [
                'total' => $total,
                'active' => $active,
                'default_count' => $defaultCount,
                'unit_scoped' => $unitScoped,
            ],
            'unit_options' => $unitOptions,
            'role_options' => $roleOptions,
            'member_options' => $memberOptions,
            'target_type_options' => [
                [
                    'value' => Workflow::TARGET_LEAVE_REQUEST,
                    'label' => 'Pengajuan Izin & Cuti',
                ],
                [
                    'value' => Workflow::TARGET_OVERTIME_REQUEST,
                    'label' => 'Pengajuan Lembur',
                ],
                [
                    'value' => Workflow::TARGET_ATTENDANCE_CORRECTION,
                    'label' => 'Koreksi Presensi',
                ],
            ],
            'approver_type_options' => [
                [
                    'value' => Workflow::APPROVER_UNIT_LEADER,
                    'label' => 'Atasan Unit Langsung',
                    'description' => 'Pimpinan unit kerja pengaju (atau Plt. delegasi aktif).',
                ],
                [
                    'value' => Workflow::APPROVER_PARENT_UNIT_LEADER,
                    'label' => 'Atasan Unit Induk',
                    'description' => 'Pimpinan satu tingkat di atas unit pengaju (persetujuan berjenjang).',
                ],
                [
                    'value' => Workflow::APPROVER_ROLE,
                    'label' => 'Berdasarkan Peran Tenant',
                    'description' => 'Semua pengguna aktif dengan peran tertentu (misal HRD / admin_tenant).',
                ],
                [
                    'value' => Workflow::APPROVER_SPECIFIC_MEMBER,
                    'label' => 'Pegawai Penyetuju Tertentu',
                    'description' => 'Pejabat atau verifikator spesifik yang ditunjuk.',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Workflow
    {
        $payload = $this->normalizePayload($data);

        return DB::transaction(function () use ($payload): Workflow {
            if ($payload['is_default']) {
                Workflow::query()
                    ->where('target_type', $payload['target_type'])
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $workflow = Workflow::query()->create($payload);

            return $workflow->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Workflow $workflow, array $data): Workflow
    {
        $payload = $this->normalizePayload($data, $workflow);

        if ($workflow->is_default && (! $payload['is_default'] || $payload['target_type'] !== $workflow->target_type)) {
            $hasAnotherDefault = Workflow::query()
                ->where('id', '!=', $workflow->id)
                ->where('target_type', $workflow->target_type)
                ->where('is_default', true)
                ->exists();

            if (! $hasAnotherDefault) {
                throw ValidationException::withMessages([
                    'is_default' => 'Harus terdapat minimal satu alur persetujuan default untuk jenis pengajuan ini.',
                ]);
            }
        }

        if ($payload['is_default'] && ! $payload['is_active']) {
            throw ValidationException::withMessages([
                'is_active' => 'Alur persetujuan default tidak dapat dinonaktifkan.',
            ]);
        }

        return DB::transaction(function () use ($workflow, $payload): Workflow {
            if ($payload['is_default']) {
                Workflow::query()
                    ->where('id', '!=', $workflow->id)
                    ->where('target_type', $payload['target_type'])
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $workflow->update($payload);

            return $workflow->refresh();
        });
    }

    public function toggleStatus(Workflow $workflow): Workflow
    {
        if ($workflow->is_default && $workflow->is_active) {
            throw ValidationException::withMessages([
                'workflow' => 'Alur persetujuan default tidak dapat dinonaktifkan sebelum menunjuk default lain.',
            ]);
        }

        $workflow->update(['is_active' => ! $workflow->is_active]);

        return $workflow->refresh();
    }

    public function delete(Workflow $workflow): void
    {
        if ($workflow->is_default) {
            throw ValidationException::withMessages([
                'workflow' => 'Alur persetujuan default tidak dapat dihapus.',
            ]);
        }

        $hasPendingLeaveRequests = LeaveRequest::query()
            ->where('workflow_id', $workflow->id)
            ->where('status', LeaveRequest::STATUS_PENDING)
            ->exists();

        if ($hasPendingLeaveRequests) {
            throw ValidationException::withMessages([
                'workflow' => 'Alur persetujuan tidak dapat dihapus karena masih digunakan oleh pengajuan yang menunggu persetujuan.',
            ]);
        }

        $workflow->delete();
    }

    public function resolveWorkflowForMember(
        Member $member,
        string $targetType = Workflow::TARGET_LEAVE_REQUEST,
    ): ?Workflow {
        $activeWorkflows = Workflow::query()
            ->active()
            ->where('target_type', $targetType)
            ->orderBy('priority')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        if ($activeWorkflows->isEmpty()) {
            return null;
        }

        $unitLineageIds = [];
        if ($member->unit_id !== null) {
            $unit = Unit::query()->find($member->unit_id);
            if ($unit instanceof Unit) {
                $unitLineageIds = array_reverse($this->unitHierarchyService->ancestorIds($unit, true));
            }
        }

        /** @var array<int, array{score: int, priority: int, workflow: Workflow}> $candidates */
        $candidates = [];

        foreach ($activeWorkflows as $workflow) {
            $unitMatchDepth = null;

            if ($workflow->unit_id !== null) {
                $idx = array_search($workflow->unit_id, $unitLineageIds, true);
                if ($idx === false) {
                    continue;
                }
                $unitMatchDepth = (int) $idx;
            }

            $score = $unitMatchDepth !== null ? 1000 - ($unitMatchDepth * 50) : 0;
            if ($workflow->is_default) {
                $score += 10;
            }

            $candidates[] = [
                'score' => $score,
                'priority' => $workflow->priority,
                'workflow' => $workflow,
            ];
        }

        if ($candidates === []) {
            return $activeWorkflows->firstWhere('is_default', true);
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $a['priority'] <=> $b['priority'];
        });

        return $candidates[0]['workflow'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *     name: string,
     *     code: string|null,
     *     description: string|null,
     *     target_type: string,
     *     unit_id: int|null,
     *     steps_json: array<int, array<string, mixed>>,
     *     priority: int,
     *     is_default: bool,
     *     is_active: bool,
     * }
     */
    private function normalizePayload(array $data, ?Workflow $existing = null): array
    {
        /** @var array<int, array<string, mixed>> $rawSteps */
        $rawSteps = is_array($data['steps'] ?? null) ? $data['steps'] : [];

        return [
            'name' => trim((string) $data['name']),
            'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? strtoupper(trim((string) $data['code'])) : null,
            'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
            'target_type' => (string) ($data['target_type'] ?? Workflow::TARGET_LEAVE_REQUEST),
            'unit_id' => isset($data['unit_id']) ? (int) $data['unit_id'] : null,
            'steps_json' => $this->normalizeSteps($rawSteps),
            'priority' => isset($data['priority']) ? (int) $data['priority'] : 100,
            'is_default' => array_key_exists('is_default', $data)
                ? (bool) $data['is_default']
                : ($existing instanceof Workflow ? $existing->is_default : false),
            'is_active' => array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : ($existing instanceof Workflow ? $existing->is_active : true),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     * @return array<int, array{
     *     step: int,
     *     name: string,
     *     approver_type: string,
     *     approver_role_id: string|null,
     *     approver_member_id: int|null,
     *     allow_delegation: bool,
     *     auto_skip_if_requester_is_approver: bool,
     * }>
     */
    private function normalizeSteps(array $steps): array
    {
        $normalized = [];

        foreach ($steps as $index => $step) {
            $type = (string) ($step['approver_type'] ?? Workflow::APPROVER_UNIT_LEADER);

            $normalized[] = [
                'step' => $index + 1,
                'name' => trim((string) ($step['name'] ?? '')),
                'approver_type' => $type,
                'approver_role_id' => $type === Workflow::APPROVER_ROLE && is_string($step['approver_role_id'] ?? null) && $step['approver_role_id'] !== ''
                    ? $step['approver_role_id']
                    : null,
                'approver_member_id' => $type === Workflow::APPROVER_SPECIFIC_MEMBER && is_numeric($step['approver_member_id'] ?? null)
                    ? (int) $step['approver_member_id']
                    : null,
                'allow_delegation' => (bool) ($step['allow_delegation'] ?? true),
                'auto_skip_if_requester_is_approver' => (bool) ($step['auto_skip_if_requester_is_approver'] ?? true),
            ];
        }

        return $normalized;
    }
}
