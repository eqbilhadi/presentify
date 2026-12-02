<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

class CheckOutRequest extends AttendanceCaptureRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return $this->captureRules();
    }
}
