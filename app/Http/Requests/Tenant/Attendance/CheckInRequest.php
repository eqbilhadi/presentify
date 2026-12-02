<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

class CheckInRequest extends AttendanceCaptureRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->captureRules(),
            'shift_code' => ['nullable', 'string', 'max:40'],
            'client_uuid' => ['nullable', 'uuid'],
        ];
    }
}
