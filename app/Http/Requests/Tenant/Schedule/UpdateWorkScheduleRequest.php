<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use App\Models\WorkSchedule;

class UpdateWorkScheduleRequest extends StoreWorkScheduleRequest
{
    protected function ignoredWorkScheduleId(): ?int
    {
        $schedule = $this->route('workSchedule');

        return $schedule instanceof WorkSchedule ? $schedule->id : null;
    }
}
