<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use App\Models\ScheduleOverride;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BulkAssignScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $workScheduleId = $this->input('work_schedule_id');
        $effectiveTo = $this->input('effective_to');
        $shiftCode = $this->input('shift_code');
        $startTime = $this->input('start_time');
        $endTime = $this->input('end_time');
        $policyId = $this->input('policy_id');
        $notes = $this->input('notes');
        $reason = $this->input('reason');

        $this->merge([
            'work_schedule_id' => $workScheduleId === '' || $workScheduleId === 'none' ? null : $workScheduleId,
            'effective_to' => is_string($effectiveTo) && trim($effectiveTo) !== '' ? trim($effectiveTo) : null,
            'shift_code' => is_string($shiftCode) && trim($shiftCode) !== '' ? strtoupper(trim($shiftCode)) : null,
            'start_time' => is_string($startTime) && trim($startTime) !== '' ? trim($startTime) : null,
            'end_time' => is_string($endTime) && trim($endTime) !== '' ? trim($endTime) : null,
            'policy_id' => $policyId === '' || $policyId === 'none' ? null : $policyId,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
            'reason' => is_string($reason) && trim($reason) !== '' ? trim($reason) : null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $mode = (string) $this->input('mode', 'weekly_template');

        $rules = [
            'mode' => ['required', 'string', Rule::in(['weekly_template', 'date_override', 'clear_override'])],
            'member_ids' => ['required', 'array', 'min:1'],
            'member_ids.*' => ['required', 'integer', Rule::exists('org_members', 'id')],
            'week_start' => ['nullable', 'date_format:Y-m-d'],
        ];

        if ($mode === 'clear_override') {
            $rules['dates'] = ['nullable', 'array', 'max:31'];
            $rules['dates.*'] = ['date_format:Y-m-d'];
            $rules['date_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['date_to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'];
        } elseif ($mode === 'date_override') {
            $rules['dates'] = ['nullable', 'array', 'max:31'];
            $rules['dates.*'] = ['date_format:Y-m-d'];
            $rules['date_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['date_to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'];
            $rules['override_type'] = ['required', 'string', Rule::in(ScheduleOverride::TYPES)];
            $rules['shift_code'] = ['nullable', 'string', 'max:30'];
            $rules['start_time'] = ['nullable', 'date_format:H:i'];
            $rules['end_time'] = ['nullable', 'date_format:H:i'];
            $rules['break_minutes'] = ['nullable', 'integer', 'min:0', 'max:360'];
            $rules['crosses_midnight'] = ['sometimes', 'boolean'];
            $rules['policy_id'] = ['nullable', 'integer', Rule::exists('att_policies', 'id')];
            $rules['reason'] = ['nullable', 'string', 'max:255'];
        } else {
            $rules['work_schedule_id'] = ['required', 'integer', Rule::exists('att_work_schedules', 'id')];
            $rules['effective_from'] = ['required', 'date_format:Y-m-d'];
            $rules['effective_to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'];
            $rules['notes'] = ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $mode = (string) $this->input('mode', 'weekly_template');
            if ($mode !== 'date_override' && $mode !== 'clear_override') {
                return;
            }

            $dates = $this->input('dates');
            $dateFrom = $this->input('date_from');
            $dateTo = $this->input('date_to') ?? $dateFrom;

            if ((! is_array($dates) || $dates === []) && (! is_string($dateFrom) || trim($dateFrom) === '')) {
                $validator->errors()->add('date_from', 'Pilih minimal satu tanggal atau rentang tanggal roster.');
            }

            if (is_string($dateFrom) && is_string($dateTo) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
                $spanDays = (int) CarbonImmutable::parse($dateFrom)->diffInDays(CarbonImmutable::parse($dateTo)) + 1;
                if ($spanDays > 31) {
                    $validator->errors()->add('date_to', 'Rentang aksi massal roster maksimal 31 hari dalam sekali operasi.');
                }
            }

            if ($mode === 'clear_override') {
                return;
            }

            $type = (string) $this->input('override_type', '');
            $shiftCode = is_string($this->input('shift_code')) ? trim($this->input('shift_code')) : '';
            $startTime = is_string($this->input('start_time')) ? trim($this->input('start_time')) : '';
            $endTime = is_string($this->input('end_time')) ? trim($this->input('end_time')) : '';
            $crossesMidnight = filter_var($this->input('crosses_midnight', false), FILTER_VALIDATE_BOOLEAN);

            if ($type === ScheduleOverride::TYPE_WORKING) {
                if ($startTime === '' || $endTime === '') {
                    $validator->errors()->add('start_time', 'Jam masuk dan jam pulang wajib diisi untuk roster kerja.');
                } elseif (! $crossesMidnight && $endTime <= $startTime) {
                    $validator->errors()->add('end_time', 'Jam pulang harus lebih akhir dari jam masuk, atau aktifkan lintas tengah malam.');
                }
            } elseif ($type === ScheduleOverride::TYPE_SHIFT) {
                if ($shiftCode === '' && ($startTime === '' || $endTime === '')) {
                    $validator->errors()->add('shift_code', 'Pilih kode shift atau isi jam masuk dan pulang.');
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'member_ids.required' => 'Pilih minimal satu pegawai untuk penetapan massal.',
            'member_ids.min' => 'Pilih minimal satu pegawai untuk penetapan massal.',
            'work_schedule_id.required' => 'Template jadwal wajib dipilih.',
            'effective_from.required' => 'Tanggal mulai berlaku wajib diisi.',
        ];
    }
}
