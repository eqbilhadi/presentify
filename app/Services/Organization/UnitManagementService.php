<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Models\Member;
use App\Models\Unit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitManagementService
{
    public function __construct(
        private readonly UnitHierarchyService $hierarchyService,
    ) {}

    /**
     * @return array{
     *     tree: array<int, array<string, mixed>>,
     *     summary: array{
     *         total_units: int,
     *         active_units: int,
     *         root_units: int,
     *         max_depth: int,
     *     },
     *     parent_options: array<int, array{
     *         id: int,
     *         parent_id: int|null,
     *         path: string,
     *         depth: int,
     *         name: string,
     *         code: string|null,
     *         is_active: bool,
     *     }>,
     *     leader_options: array<int, array{
     *         id: int,
     *         name: string,
     *         nip: string|null,
     *         position: string|null,
     *     }>,
     * }
     */
    public function getTreeWorkspaceData(?string $search = null, ?string $status = null): array
    {
        /** @var Collection<int, Unit> $allUnits */
        $allUnits = Unit::query()
            ->with('leader:id,name,nip,position')
            ->withCount(['children', 'members'])
            ->orderBy('depth')
            ->orderBy('name')
            ->get();

        $totalUnits = $allUnits->count();
        $activeUnits = $allUnits->where('is_active', true)->count();
        $rootUnits = $allUnits->whereNull('parent_id')->count();
        $maxDepth = $totalUnits > 0 ? ((int) $allUnits->max('depth')) + 1 : 0;

        $normalizedSearch = $search !== null ? strtolower(trim($search)) : '';
        $normalizedStatus = in_array($status, ['active', 'inactive'], true) ? $status : 'all';

        $matchedIds = $this->resolveMatchedUnitIds($allUnits, $normalizedSearch, $normalizedStatus);
        $tree = $this->buildTree($allUnits, $matchedIds, $normalizedSearch !== '' || $normalizedStatus !== 'all');

        $parentOptions = $allUnits
            ->sortBy(static fn (Unit $unit): string => $unit->path.'_'.strtolower($unit->name))
            ->map(static fn (Unit $unit): array => [
                'id' => $unit->id,
                'parent_id' => $unit->parent_id,
                'path' => $unit->path,
                'depth' => $unit->depth,
                'name' => $unit->name,
                'code' => $unit->code,
                'is_active' => $unit->is_active,
            ])
            ->values()
            ->all();

        $leaderOptions = Member::query()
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
            'tree' => $tree,
            'summary' => [
                'total_units' => $totalUnits,
                'active_units' => $activeUnits,
                'root_units' => $rootUnits,
                'max_depth' => $maxDepth,
            ],
            'parent_options' => $parentOptions,
            'leader_options' => $leaderOptions,
        ];
    }

    /**
     * @param  array{
     *     parent_id?: int|null,
     *     name: string,
     *     code?: string|null,
     *     leader_member_id?: int|null,
     *     is_active?: bool,
     * }  $data
     */
    public function create(array $data): Unit
    {
        return DB::transaction(function () use ($data): Unit {
            $unit = Unit::query()->create([
                'parent_id' => $data['parent_id'] ?? null,
                'name' => trim($data['name']),
                'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? trim((string) $data['code']) : null,
                'leader_member_id' => $data['leader_member_id'] ?? null,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            ]);

            return $unit->refresh();
        });
    }

    /**
     * @param  array{
     *     parent_id?: int|null,
     *     name: string,
     *     code?: string|null,
     *     leader_member_id?: int|null,
     *     is_active?: bool,
     * }  $data
     */
    public function update(Unit $unit, array $data): Unit
    {
        return DB::transaction(function () use ($unit, $data): Unit {
            $unit->update([
                'parent_id' => $data['parent_id'] ?? null,
                'name' => trim($data['name']),
                'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? trim((string) $data['code']) : null,
                'leader_member_id' => $data['leader_member_id'] ?? null,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $unit->is_active,
            ]);

            return $unit->refresh();
        });
    }

    public function move(Unit $unit, ?int $newParentId): Unit
    {
        return $this->hierarchyService->moveUnit($unit, $newParentId);
    }

    public function delete(Unit $unit): void
    {
        DB::transaction(function () use ($unit): void {
            if ($unit->children()->exists()) {
                throw ValidationException::withMessages([
                    'unit' => 'Unit kerja tidak dapat dihapus karena masih memiliki sub-unit. Pindahkan atau hapus sub-unit terlebih dahulu.',
                ]);
            }

            if ($unit->members()->exists()) {
                throw ValidationException::withMessages([
                    'unit' => 'Unit kerja tidak dapat dihapus karena masih memiliki anggota terdaftar. Pindahkan anggota terlebih dahulu.',
                ]);
            }

            $unit->delete();
        });
    }

    /**
     * @param  Collection<int, Unit>  $units
     * @return array<int, bool>
     */
    private function resolveMatchedUnitIds(Collection $units, string $search, string $status): array
    {
        /** @var array<int, bool> $directMatches */
        $directMatches = [];

        foreach ($units as $unit) {
            $statusMatches = match ($status) {
                'active' => $unit->is_active,
                'inactive' => ! $unit->is_active,
                default => true,
            };

            if (! $statusMatches) {
                continue;
            }

            if ($search === '') {
                $directMatches[$unit->id] = true;

                continue;
            }

            $haystacks = [
                strtolower($unit->name),
                strtolower((string) ($unit->code ?? '')),
                strtolower($unit->leader instanceof Member ? $unit->leader->name : ''),
                strtolower($unit->leader instanceof Member ? (string) ($unit->leader->nip ?? '') : ''),
            ];

            foreach ($haystacks as $value) {
                if ($value !== '' && str_contains($value, $search)) {
                    $directMatches[$unit->id] = true;
                    break;
                }
            }
        }

        return $directMatches;
    }

    /**
     * @param  Collection<int, Unit>  $units
     * @param  array<int, bool>  $directMatches
     * @return array<int, array<string, mixed>>
     */
    private function buildTree(Collection $units, array $directMatches, bool $hasFilter): array
    {
        /** @var array<int, bool> $visibleIds */
        $visibleIds = [];

        if (! $hasFilter) {
            foreach ($units as $unit) {
                $visibleIds[$unit->id] = true;
            }
        } else {
            foreach ($units as $unit) {
                if (! isset($directMatches[$unit->id])) {
                    continue;
                }

                $visibleIds[$unit->id] = true;
                foreach ($this->hierarchyService->ancestorIds($unit) as $ancestorId) {
                    $visibleIds[$ancestorId] = true;
                }
            }
        }

        /** @var array<int|string, array<int, Unit>> $childrenByParent */
        $childrenByParent = [];

        foreach ($units as $unit) {
            if (! isset($visibleIds[$unit->id])) {
                continue;
            }

            $parentKey = $unit->parent_id ?? 'root';
            $childrenByParent[$parentKey][] = $unit;
        }

        $buildBranch = function (int|string $parentKey) use (&$buildBranch, &$childrenByParent, $directMatches, $hasFilter): array {
            $branch = [];

            foreach ($childrenByParent[$parentKey] ?? [] as $unit) {
                $branch[] = [
                    'id' => $unit->id,
                    'parent_id' => $unit->parent_id,
                    'path' => $unit->path,
                    'depth' => $unit->depth,
                    'name' => $unit->name,
                    'code' => $unit->code,
                    'leader_member_id' => $unit->leader_member_id,
                    'leader' => $unit->leader ? [
                        'id' => $unit->leader->id,
                        'name' => $unit->leader->name,
                        'nip' => $unit->leader->nip,
                        'position' => $unit->leader->position,
                    ] : null,
                    'is_active' => $unit->is_active,
                    'children_count' => (int) ($unit->children_count ?? 0),
                    'members_count' => (int) ($unit->members_count ?? 0),
                    'matches_filter' => ! $hasFilter || isset($directMatches[$unit->id]),
                    'children' => $buildBranch($unit->id),
                ];
            }

            return $branch;
        };

        return $buildBranch('root');
    }
}
