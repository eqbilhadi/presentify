<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use App\Models\WorkSchedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AssignMemberScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $workScheduleId = $this->input('work_schedule_id');
        $effectiveTo = $this->input('effective_to');
        $notes = $this->input('notes');

        $this->merge([
            'work_schedule_id' => $workScheduleId === '' || $workScheduleId === 'none' ? null : $workScheduleId,
            'effective_to' => is_string($effectiveTo) && trim($effectiveTo) !== '' ? trim($effectiveTo) : null,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'member_id' => ['required', 'integer', Rule::exists('org_members', 'id')],
            'work_schedule_id' => ['nullable', 'integer', Rule::exists('att_work_schedules', 'id')],
            'custom_weekly_days_json' => ['nullable', 'array'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:255'],
            'week_start' => ['nullable', 'date_format:Y-m-d'],
        ];

        if (is_array($this->input('custom_weekly_days_json'))) {
            for ($day = 1; $day <= 7; $day++) {
                $prefix = "custom_weekly_days_json.{$day}";
                $rules[$prefix] = ['required', 'array'];
                $rules["{$prefix}.mode"] = ['required', 'string', Rule::in(WorkSchedule::MODES)];
                $rules["{$prefix}.start_time"] = ['nullable', 'date_format:H:i'];
                $rules["{$prefix}.end_time"] = ['nullable', 'date_format:H:i'];
                $rules["{$prefix}.break_minutes"] = ['nullable', 'integer', 'min:0', 'max:360'];
                $rules["{$prefix}.crosses_midnight"] = ['sometimes', 'boolean'];
                $rules["{$prefix}.shift_code"] = ['nullable', 'string', 'max:30'];
                $rules["{$prefix}.earliest_check_in"] = ['nullable', 'date_format:H:i'];
                $rules["{$prefix}.latest_check_in"] = ['nullable', 'date_format:H:i'];
                $rules["{$prefix}.required_daily_minutes"] = ['nullable', 'integer', 'min:0', 'max:960'];
                $rules["{$prefix}.late_tolerance_minutes"] = ['nullable', 'integer', 'min:0', 'max:240'];
            }
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $workScheduleId = $this->input('work_schedule_id');
            $customDays = $this->input('custom_weekly_days_json');

            if ($workScheduleId === null && ! is_array($customDays)) {
                $validator->errors()->add(
                    'work_schedule_id',
                    'Pilih template jadwal mingguan atau isi konfigurasi jadwal kustom 7 hari.',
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
            'member_id.required' => 'Pegawai wajib dipilih.',
            'member_id.exists' => 'Pegawai tidak ditemukan.',
            'work_schedule_id.exists' => 'Template jadwal yang dipilih tidak ditemukan.',
            'effective_from.required' => 'Tanggal mulai berlaku wajib diisi.',
            'effective_from.date_format' => 'Format tanggal mulai berlaku harus YYYY-MM-DD.',
            'effective_to.after_or_equal' => 'Tanggal berakhir harus sama atau setelah tanggal mulai berlaku.',
        ];
    }
}
