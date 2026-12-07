<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Kiosk;

use Illuminate\Foundation\Http\FormRequest;

class ClaimKioskPairingRequest extends FormRequest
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
            'code' => ['required', 'string', 'max:16'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'Kode pairing 6 digit wajib diisi.',
        ];
    }
}
