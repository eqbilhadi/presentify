<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use App\Models\Holiday;

class UpdateHolidayRequest extends StoreHolidayRequest
{
    protected function ignoredHolidayId(): ?int
    {
        $holiday = $this->route('holiday');

        return $holiday instanceof Holiday ? $holiday->id : null;
    }
}
