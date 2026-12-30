<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use App\Models\Holiday;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $notes = $this->input('notes');
        $unitId = $this->input('unit_id');

        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
            'unit_id' => $unitId === '' || $unitId === 'none' || $unitId === 'global' ? null : $unitId,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'holiday_type' => ['required', 'string', Rule::in(Holiday::TYPES)],
            'is_recurring' => ['sometimes', 'boolean'],
            'unit_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('holiday_date') || $validator->errors()->has('unit_id')) {
                return;
            }

            $date = $this->input('holiday_date');
            if (! is_string($date) || $date === '') {
                return;
            }

            $unitIdRaw = $this->input('unit_id');
            $unitId = is_numeric($unitIdRaw) ? (int) $unitIdRaw : null;

            $query = Holiday::query()->whereDate('holiday_date', $date);
            if ($unitId === null) {
                $query->whereNull('unit_id');
            } else {
                $query->where('unit_id', $unitId);
            }

            $ignoreId = $this->ignoredHolidayId();
            if ($ignoreId !== null) {
                $query->where('id', '!=', $ignoreId);
            }

            if ($query->exists()) {
                $scopeLabel = $unitId === null ? 'global instansi' : 'unit kerja tersebut';
                $validator->errors()->add(
                    'holiday_date',
                    "Hari libur pada tanggal {$date} untuk cakupan {$scopeLabel} sudah terdaftar.",
                );
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama hari libur wajib diisi.',
            'holiday_date.required' => 'Tanggal hari libur wajib diisi.',
            'holiday_date.date_format' => 'Format tanggal hari libur harus YYYY-MM-DD.',
            'holiday_type.required' => 'Jenis hari libur wajib dipilih.',
            'holiday_type.in' => 'Jenis hari libur tidak valid.',
            'unit_id.exists' => 'Unit kerja yang dipilih tidak ditemukan.',
        ];
    }

    protected function ignoredHolidayId(): ?int
    {
        return null;
    }
}
