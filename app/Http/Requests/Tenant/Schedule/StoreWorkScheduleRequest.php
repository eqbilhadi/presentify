<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use App\Models\AttendancePolicy;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreWorkScheduleRequest extends FormRequest
{
    /** @var array<int, string> */
    protected const DAY_LABELS = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $description = $this->input('description');
        $unitId = $this->input('unit_id');
        $policyId = $this->input('policy_id');

        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'code' => is_string($code) ? strtoupper(trim($code)) : $code,
            'description' => is_string($description) && trim($description) !== '' ? trim($description) : null,
            'unit_id' => $unitId === '' || $unitId === 'none' ? null : $unitId,
            'policy_id' => $policyId === '' || $policyId === 'none' ? null : $policyId,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $ignoreId = $this->ignoredWorkScheduleId();

        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'code' => [
                'required',
                'string',
                'max:50',
                'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('att_work_schedules', 'code')->ignore($ignoreId),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'unit_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
            'policy_id' => ['nullable', 'integer', Rule::exists('att_policies', 'id')],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'weekly_days_json' => ['required', 'array'],
        ];

        for ($day = 1; $day <= 7; $day++) {
            $prefix = "weekly_days_json.{$day}";
            $rules[$prefix] = ['required', 'array'];
            $rules["{$prefix}.mode"] = ['required', 'string', Rule::in(WorkSchedule::MODES)];
            $rules["{$prefix}.is_working_day"] = ['sometimes', 'boolean'];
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

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $isDefault = filter_var($this->input('is_default', false), FILTER_VALIDATE_BOOLEAN);
            $unitId = $this->input('unit_id');

            if ($isDefault && $unitId !== null && $unitId !== '') {
                $validator->errors()->add(
                    'is_default',
                    'Template jadwal default global tidak boleh dibatasi pada unit kerja tertentu.',
                );
            }

            $weeklyDays = $this->input('weekly_days_json');
            if (! is_array($weeklyDays)) {
                return;
            }

            $policyShifts = $this->loadPolicyShiftCodes();
            $workingDaysCount = 0;

            for ($day = 1; $day <= 7; $day++) {
                $dayConfig = $weeklyDays[$day] ?? $weeklyDays[(string) $day] ?? null;
                if (! is_array($dayConfig)) {
                    continue;
                }

                $dayLabel = self::DAY_LABELS[$day];
                $mode = is_string($dayConfig['mode'] ?? null) ? $dayConfig['mode'] : WorkSchedule::MODE_OFF;
                $prefix = "weekly_days_json.{$day}";

                if ($mode === WorkSchedule::MODE_OFF) {
                    if (array_key_exists('is_working_day', $dayConfig) && filter_var($dayConfig['is_working_day'], FILTER_VALIDATE_BOOLEAN)) {
                        $validator->errors()->add(
                            "{$prefix}.is_working_day",
                            "Hari {$dayLabel} bermode Libur tidak boleh ditandai sebagai hari kerja.",
                        );
                    }

                    continue;
                }

                $workingDaysCount++;

                if ($mode === WorkSchedule::MODE_FIXED) {
                    $start = $dayConfig['start_time'] ?? null;
                    $end = $dayConfig['end_time'] ?? null;
                    $crossesMidnight = filter_var($dayConfig['crosses_midnight'] ?? false, FILTER_VALIDATE_BOOLEAN);

                    if (! is_string($start) || $start === '') {
                        $validator->errors()->add("{$prefix}.start_time", "Jam masuk hari {$dayLabel} wajib diisi.");
                    }
                    if (! is_string($end) || $end === '') {
                        $validator->errors()->add("{$prefix}.end_time", "Jam pulang hari {$dayLabel} wajib diisi.");
                    }
                    if (is_string($start) && is_string($end) && $start !== '' && $end !== '' && ! $crossesMidnight && $end <= $start) {
                        $validator->errors()->add(
                            "{$prefix}.end_time",
                            "Jam pulang hari {$dayLabel} harus lebih akhir dari jam masuk, atau aktifkan lintas tengah malam.",
                        );
                    }
                } elseif ($mode === WorkSchedule::MODE_SHIFT) {
                    $shiftCode = is_string($dayConfig['shift_code'] ?? null) ? strtoupper(trim($dayConfig['shift_code'])) : '';
                    $start = is_string($dayConfig['start_time'] ?? null) ? trim($dayConfig['start_time']) : '';
                    $end = is_string($dayConfig['end_time'] ?? null) ? trim($dayConfig['end_time']) : '';

                    $hasValidPolicyShift = $shiftCode !== '' && in_array($shiftCode, $policyShifts, true);
                    $hasExplicitTimes = $start !== '' && $end !== '';

                    if ($shiftCode === '' && ! $hasExplicitTimes) {
                        $validator->errors()->add(
                            "{$prefix}.shift_code",
                            "Hari {$dayLabel} bermode Shift wajib memilih kode shift atau mengisi jam masuk dan pulang.",
                        );
                    } elseif ($shiftCode !== '' && $policyShifts !== [] && ! $hasValidPolicyShift && ! $hasExplicitTimes) {
                        $validator->errors()->add(
                            "{$prefix}.shift_code",
                            "Kode shift \"{$shiftCode}\" pada hari {$dayLabel} tidak ditemukan pada kebijakan pendamping; isi jam masuk dan pulang secara eksplisit atau pilih shift valid.",
                        );
                    } elseif (($start !== '' && $end === '') || ($start === '' && $end !== '')) {
                        $validator->errors()->add(
                            "{$prefix}.end_time",
                            "Jam masuk dan jam pulang hari {$dayLabel} harus diisi berpasangan.",
                        );
                    }
                } elseif ($mode === WorkSchedule::MODE_FLEXI) {
                    $earliest = is_string($dayConfig['earliest_check_in'] ?? null) ? trim($dayConfig['earliest_check_in']) : '';
                    $latest = is_string($dayConfig['latest_check_in'] ?? null) ? trim($dayConfig['latest_check_in']) : '';
                    $required = $dayConfig['required_daily_minutes'] ?? null;

                    if ($earliest === '') {
                        $validator->errors()->add("{$prefix}.earliest_check_in", "Batas awal check-in hari {$dayLabel} wajib diisi.");
                    }
                    if ($latest === '') {
                        $validator->errors()->add("{$prefix}.latest_check_in", "Batas akhir check-in hari {$dayLabel} wajib diisi.");
                    }
                    if ($earliest !== '' && $latest !== '' && $latest <= $earliest) {
                        $validator->errors()->add(
                            "{$prefix}.latest_check_in",
                            "Batas akhir check-in hari {$dayLabel} harus lebih akhir dari batas awal check-in.",
                        );
                    }
                    if (! is_numeric($required) || (int) $required < 60) {
                        $validator->errors()->add("{$prefix}.required_daily_minutes", "Durasi wajib harian hari {$dayLabel} minimal 60 menit.");
                    }
                }
            }

            if ($workingDaysCount === 0) {
                $validator->errors()->add(
                    'weekly_days_json',
                    'Minimal satu hari dalam seminggu harus ditetapkan sebagai hari kerja.',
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
            'name.required' => 'Nama template jadwal wajib diisi.',
            'code.required' => 'Kode template jadwal wajib diisi.',
            'code.regex' => 'Kode template hanya boleh berisi huruf kapital, angka, tanda hubung (-), dan garis bawah (_).',
            'code.unique' => 'Kode template jadwal sudah digunakan.',
            'unit_id.exists' => 'Unit kerja yang dipilih tidak ditemukan.',
            'policy_id.exists' => 'Kebijakan presensi pendamping tidak ditemukan.',
            'weekly_days_json.required' => 'Konfigurasi jadwal 7 hari wajib diisi.',
        ];
    }

    protected function ignoredWorkScheduleId(): ?int
    {
        return null;
    }

    /**
     * @return array<int, string>
     */
    private function loadPolicyShiftCodes(): array
    {
        $policyId = $this->input('policy_id');
        if (! is_numeric($policyId)) {
            return [];
        }

        $policy = AttendancePolicy::query()->find((int) $policyId);
        if (! $policy instanceof AttendancePolicy) {
            return [];
        }

        $shifts = is_array($policy->rules_json['shifts'] ?? null) ? $policy->rules_json['shifts'] : [];
        $codes = [];

        foreach ($shifts as $shift) {
            if (! is_array($shift) || ! is_string($shift['code'] ?? null)) {
                continue;
            }

            $normalized = strtoupper(trim($shift['code']));
            if ($normalized !== '') {
                $codes[] = $normalized;
            }
        }

        return $codes;
    }
}
