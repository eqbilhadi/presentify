<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use App\Models\ScheduleOverride;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpsertScheduleOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $shiftCode = $this->input('shift_code');
        $startTime = $this->input('start_time');
        $endTime = $this->input('end_time');
        $policyId = $this->input('policy_id');
        $reason = $this->input('reason');

        $this->merge([
            'shift_code' => is_string($shiftCode) && trim($shiftCode) !== '' ? strtoupper(trim($shiftCode)) : null,
            'start_time' => is_string($startTime) && trim($startTime) !== '' ? trim($startTime) : null,
            'end_time' => is_string($endTime) && trim($endTime) !== '' ? trim($endTime) : null,
            'policy_id' => $policyId === '' || $policyId === 'none' ? null : $policyId,
            'reason' => is_string($reason) && trim($reason) !== '' ? trim($reason) : null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'member_id' => ['required', 'integer', Rule::exists('org_members', 'id')],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'override_type' => ['required', 'string', Rule::in(ScheduleOverride::TYPES)],
            'shift_code' => ['nullable', 'string', 'max:30'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:360'],
            'crosses_midnight' => ['sometimes', 'boolean'],
            'policy_id' => ['nullable', 'integer', Rule::exists('att_policies', 'id')],
            'reason' => ['nullable', 'string', 'max:255'],
            'week_start' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $type = (string) $this->input('override_type', '');
            $shiftCode = is_string($this->input('shift_code')) ? trim($this->input('shift_code')) : '';
            $startTime = is_string($this->input('start_time')) ? trim($this->input('start_time')) : '';
            $endTime = is_string($this->input('end_time')) ? trim($this->input('end_time')) : '';
            $crossesMidnight = filter_var($this->input('crosses_midnight', false), FILTER_VALIDATE_BOOLEAN);

            if ($type === ScheduleOverride::TYPE_WORKING) {
                if ($startTime === '') {
                    $validator->errors()->add('start_time', 'Jam masuk wajib diisi untuk roster kerja.');
                }
                if ($endTime === '') {
                    $validator->errors()->add('end_time', 'Jam pulang wajib diisi untuk roster kerja.');
                }
                if ($startTime !== '' && $endTime !== '' && ! $crossesMidnight && $endTime <= $startTime) {
                    $validator->errors()->add('end_time', 'Jam pulang harus lebih akhir dari jam masuk, atau aktifkan lintas tengah malam.');
                }
            } elseif ($type === ScheduleOverride::TYPE_SHIFT) {
                if ($shiftCode === '' && ($startTime === '' || $endTime === '')) {
                    $validator->errors()->add('shift_code', 'Pilih kode shift atau isi jam masuk dan pulang untuk roster shift.');
                }
                if (($startTime !== '' && $endTime === '') || ($startTime === '' && $endTime !== '')) {
                    $validator->errors()->add('end_time', 'Jam masuk dan jam pulang harus diisi berpasangan.');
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
            'member_id.required' => 'Pegawai wajib dipilih.',
            'schedule_date.required' => 'Tanggal roster wajib diisi.',
            'schedule_date.date_format' => 'Format tanggal roster harus YYYY-MM-DD.',
            'override_type.in' => 'Tipe roster harus berupa working, shift, atau off.',
        ];
    }
}
