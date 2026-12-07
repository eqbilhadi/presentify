<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Organization;

use Illuminate\Foundation\Http\FormRequest;

class ResetMemberDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');

        if (is_string($reason)) {
            $this->merge(['reason' => trim($reason)]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan reset perangkat wajib diisi.',
            'reason.min' => 'Alasan reset perangkat minimal 3 karakter.',
            'reason.max' => 'Alasan reset perangkat maksimal 255 karakter.',
        ];
    }
}
