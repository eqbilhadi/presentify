<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Kiosk;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class KioskScanAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'identifier' => ['required', 'string', 'max:150'],
            'mode' => ['sometimes', 'string', Rule::in(['auto', 'check_in', 'check_out'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'identifier.required' => 'Masukkan NIP atau email pegawai untuk mencatat presensi.',
            'mode.in' => 'Mode pemindaian tidak valid.',
        ];
    }
}
