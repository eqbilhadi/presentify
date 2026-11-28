<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Unit;
use App\Services\Organization\UnitHierarchyService;

class UnitObserver
{
    public function __construct(
        private readonly UnitHierarchyService $hierarchyService,
    ) {}

    public function creating(Unit $unit): void
    {
        $this->hierarchyService->prepareCreation($unit);
    }

    public function created(Unit $unit): void
    {
        $this->hierarchyService->assignPathAfterCreation($unit);
    }

    public function updating(Unit $unit): void
    {
        if (! $unit->isDirty('parent_id')) {
            return;
        }

        $this->hierarchyService->prepareReparenting($unit);
    }

    public function updated(Unit $unit): void
    {
        if (! $unit->wasChanged('parent_id')) {
            return;
        }

        $oldPath = (string) $unit->getOriginal('path');
        $oldDepth = (int) $unit->getOriginal('depth');

        $this->hierarchyService->syncDescendantsAfterMove($unit, $oldPath, $oldDepth);
    }
}
