<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitHierarchyService
{
    public function prepareCreation(Unit $unit): void
    {
        $parent = $this->resolveParent($unit->parent_id);

        $unit->path = '';
        $unit->depth = $parent instanceof Unit ? $parent->depth + 1 : 0;
    }

    public function assignPathAfterCreation(Unit $unit): void
    {
        $parent = $this->resolveParent($unit->parent_id);

        $unit->path = $this->buildPath($parent, (int) $unit->id);
        $unit->depth = $parent instanceof Unit ? $parent->depth + 1 : 0;
        $unit->saveQuietly();
    }

    public function prepareReparenting(Unit $unit): void
    {
        $oldPath = (string) $unit->getOriginal('path');
        $newParentId = $unit->parent_id;

        if ($newParentId !== null && (int) $newParentId === (int) $unit->id) {
            throw ValidationException::withMessages([
                'parent_id' => 'Unit kerja tidak dapat dijadikan induk bagi dirinya sendiri.',
            ]);
        }

        $newParent = $this->resolveParent($newParentId);

        if ($newParent instanceof Unit && $oldPath !== '' && $this->pathMatchesOrDescendsFrom($newParent->path, $oldPath)) {
            throw ValidationException::withMessages([
                'parent_id' => 'Unit kerja tidak dapat dipindahkan ke bawah unit turunannya.',
            ]);
        }

        $unit->path = $this->buildPath($newParent, (int) $unit->id);
        $unit->depth = $newParent instanceof Unit ? $newParent->depth + 1 : 0;
    }

    public function syncDescendantsAfterMove(Unit $unit, string $oldPath, int $oldDepth): void
    {
        if ($oldPath === '' || $oldPath === $unit->path) {
            return;
        }

        $depthDelta = $unit->depth - $oldDepth;
        $newPath = $unit->path;

        DB::transaction(function () use ($oldPath, $newPath, $depthDelta): void {
            $descendants = Unit::query()
                ->where('path', 'like', $oldPath.'/%')
                ->orderBy('depth')
                ->get(['id', 'path', 'depth']);

            $prefixLength = strlen($oldPath);

            foreach ($descendants as $descendant) {
                $suffix = substr($descendant->path, $prefixLength);

                Unit::query()
                    ->whereKey($descendant->id)
                    ->update([
                        'path' => $newPath.$suffix,
                        'depth' => $descendant->depth + $depthDelta,
                    ]);
            }
        });
    }

    public function moveUnit(Unit $unit, ?int $newParentId): Unit
    {
        return DB::transaction(function () use ($unit, $newParentId): Unit {
            $unit->update(['parent_id' => $newParentId]);

            return $unit->refresh();
        });
    }

    /** @param Builder<Unit> $query */
    public function applyDescendantsScope(Builder $query, Unit $unit, bool $includeSelf = false): void
    {
        if ($unit->path === '') {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($includeSelf) {
            $query->where(function (Builder $subQuery) use ($unit): void {
                $subQuery->where('path', $unit->path)
                    ->orWhere('path', 'like', $unit->path.'/%');
            });
        } else {
            $query->where('path', 'like', $unit->path.'/%');
        }

        $query->orderBy('depth')->orderBy('name');
    }

    /** @param Builder<Unit> $query */
    public function applyAncestorsScope(Builder $query, Unit $unit, bool $includeSelf = false): void
    {
        $ids = $this->ancestorIds($unit, $includeSelf);

        if ($ids === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('id', $ids)->orderBy('depth');
    }

    /** @return Builder<Unit> */
    public function descendantsQuery(Unit $unit, bool $includeSelf = false): Builder
    {
        return Unit::query()->descendantsOf($unit, $includeSelf);
    }

    /** @return Collection<int, Unit> */
    public function descendantsOf(Unit $unit, bool $includeSelf = false): Collection
    {
        return $this->descendantsQuery($unit, $includeSelf)->get();
    }

    /** @return Builder<Unit> */
    public function ancestorsQuery(Unit $unit, bool $includeSelf = false): Builder
    {
        return Unit::query()->ancestorsOf($unit, $includeSelf);
    }

    /** @return Collection<int, Unit> */
    public function ancestorsOf(Unit $unit, bool $includeSelf = false): Collection
    {
        return $this->ancestorsQuery($unit, $includeSelf)->get();
    }

    /** @return array<int, int> */
    public function ancestorIds(Unit $unit, bool $includeSelf = false): array
    {
        if ($unit->path === '') {
            return [];
        }

        $ids = array_values(array_filter(
            array_map('intval', explode('/', $unit->path)),
            static fn (int $id): bool => $id > 0,
        ));

        if (! $includeSelf) {
            $ids = array_values(array_filter(
                $ids,
                static fn (int $id): bool => $id !== (int) $unit->id,
            ));
        }

        return $ids;
    }

    public function isDescendantOf(Unit $candidate, Unit $ancestor): bool
    {
        if ($ancestor->path === '' || $candidate->path === '') {
            return false;
        }

        return $candidate->path !== $ancestor->path
            && str_starts_with($candidate->path, $ancestor->path.'/');
    }

    private function resolveParent(?int $parentId): ?Unit
    {
        if ($parentId === null) {
            return null;
        }

        $parent = Unit::query()->find($parentId);

        if (! $parent instanceof Unit) {
            throw ValidationException::withMessages([
                'parent_id' => 'Unit kerja induk tidak ditemukan.',
            ]);
        }

        return $parent;
    }

    private function buildPath(?Unit $parent, int $unitId): string
    {
        if (! $parent instanceof Unit || $parent->path === '') {
            return (string) $unitId;
        }

        return $parent->path.'/'.$unitId;
    }

    private function pathMatchesOrDescendsFrom(string $candidatePath, string $ancestorPath): bool
    {
        return $candidatePath === $ancestorPath
            || str_starts_with($candidatePath, $ancestorPath.'/');
    }
}
