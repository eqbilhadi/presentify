<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CopyPreviousWeekRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $unitId = $this->input('unit_id');

        $this->merge([
            'unit_id' => $unitId === '' || $unitId === 'all' || $unitId === 'none' ? null : $unitId,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'week_start' => ['required', 'date_format:Y-m-d'],
            'unit_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
            'overwrite_existing' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'week_start.required' => 'Tanggal awal minggu target wajib diisi.',
            'week_start.date_format' => 'Format tanggal minggu target harus YYYY-MM-DD.',
        ];
    }
}
