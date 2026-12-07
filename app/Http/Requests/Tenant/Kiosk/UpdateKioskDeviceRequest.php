<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Kiosk;

use App\Models\KioskDevice;
use Illuminate\Foundation\Http\FormRequest;

class UpdateKioskDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'unit_id' => ['nullable', 'integer', 'exists:org_units,id'],
            'rotation_seconds' => [
                'required',
                'integer',
                'min:'.KioskDevice::MIN_ROTATION_SECONDS,
                'max:'.KioskDevice::MAX_ROTATION_SECONDS,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama perangkat kiosk wajib diisi.',
            'name.max' => 'Nama perangkat kiosk maksimal 150 karakter.',
            'unit_id.exists' => 'Unit kerja yang dipilih tidak ditemukan.',
            'rotation_seconds.required' => 'Interval rotasi QR wajib diisi.',
            'rotation_seconds.min' => 'Interval rotasi QR minimal '.KioskDevice::MIN_ROTATION_SECONDS.' detik.',
            'rotation_seconds.max' => 'Interval rotasi QR maksimal '.KioskDevice::MAX_ROTATION_SECONDS.' detik.',
        ];
    }
}
