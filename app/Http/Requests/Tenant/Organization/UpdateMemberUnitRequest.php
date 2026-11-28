<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Organization;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMemberUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $unitId = $this->input('unit_id');

        $this->merge([
            'unit_id' => $unitId === '' || $unitId === 'none' ? null : $unitId,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'unit_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'unit_id.exists' => 'Unit kerja tujuan tidak ditemukan.',
        ];
    }
}
