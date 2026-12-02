<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\AttendancePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $description = $this->input('description');
        $targetPosition = $this->input('target_position');
        $unitId = $this->input('unit_id');

        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'code' => is_string($code) && trim($code) !== '' ? strtoupper(trim($code)) : null,
            'description' => is_string($description) && trim($description) !== '' ? trim($description) : null,
            'target_position' => is_string($targetPosition) && trim($targetPosition) !== '' ? trim($targetPosition) : null,
            'unit_id' => $unitId === '' || $unitId === 'none' ? null : $unitId,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $policy = $this->route('policy');
        $policyId = $policy instanceof AttendancePolicy ? $policy->id : null;
        $pattern = (string) $this->input('work_pattern', AttendancePolicy::PATTERN_FIXED);

        $geofenceEnabled = filter_var($this->input('rules_json.geofence.enabled', false), FILTER_VALIDATE_BOOLEAN);

        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('att_policies', 'code')->ignore($policyId),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'unit_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
            'target_position' => ['nullable', 'string', 'max:150'],
            'work_pattern' => ['required', Rule::in(AttendancePolicy::PATTERNS)],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:9999'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'rules_json' => ['required', 'array'],
            'rules_json.timezone' => ['sometimes', 'nullable', 'string', 'timezone:all'],
            'rules_json.allowed_methods' => ['required', 'array', 'min:1'],
            'rules_json.allowed_methods.*' => ['string', Rule::in(AttendancePolicy::METHODS)],
            'rules_json.working_days' => ['required', 'array', 'min:1'],
            'rules_json.working_days.*' => ['integer', 'min:1', 'max:7'],
            'rules_json.late_tolerance_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'rules_json.monthly_late_tolerance_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'rules_json.geofence' => ['sometimes', 'array'],
            'rules_json.geofence.enabled' => ['sometimes', 'boolean'],
            'rules_json.geofence.latitude' => [Rule::requiredIf($geofenceEnabled), 'nullable', 'numeric', 'between:-90,90'],
            'rules_json.geofence.longitude' => [Rule::requiredIf($geofenceEnabled), 'nullable', 'numeric', 'between:-180,180'],
            'rules_json.geofence.radius_meters' => [Rule::requiredIf($geofenceEnabled), 'nullable', 'integer', 'min:10', 'max:50000'],
            'rules_json.allowed_ips' => ['nullable', 'array'],
            'rules_json.allowed_ips.*' => ['string', 'max:45'],
            'custom_fields_schema' => ['nullable', 'array'],
        ];

        if ($pattern === AttendancePolicy::PATTERN_FIXED) {
            $rules['rules_json.fixed'] = ['required', 'array'];
            $rules['rules_json.fixed.start_time'] = ['required', 'date_format:H:i'];
            $rules['rules_json.fixed.end_time'] = ['required', 'date_format:H:i'];
            $rules['rules_json.fixed.break_minutes'] = ['sometimes', 'integer', 'min:0', 'max:240'];
        } elseif ($pattern === AttendancePolicy::PATTERN_SHIFT) {
            $rules['rules_json.shifts'] = ['required', 'array', 'min:1'];
            $rules['rules_json.shifts.*.code'] = ['required', 'string', 'max:30'];
            $rules['rules_json.shifts.*.name'] = ['required', 'string', 'max:100'];
            $rules['rules_json.shifts.*.start_time'] = ['required', 'date_format:H:i'];
            $rules['rules_json.shifts.*.end_time'] = ['required', 'date_format:H:i'];
            $rules['rules_json.shifts.*.crosses_midnight'] = ['sometimes', 'boolean'];
        } elseif ($pattern === AttendancePolicy::PATTERN_FLEXI) {
            $rules['rules_json.flexi'] = ['required', 'array'];
            $rules['rules_json.flexi.required_daily_minutes'] = ['required', 'integer', 'min:60', 'max:960'];
            $rules['rules_json.flexi.earliest_check_in'] = ['required', 'date_format:H:i'];
            $rules['rules_json.flexi.latest_check_in'] = ['required', 'date_format:H:i'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama kebijakan presensi wajib diisi.',
            'code.unique' => 'Kode kebijakan sudah digunakan oleh kebijakan lain.',
            'unit_id.exists' => 'Unit kerja yang dipilih tidak ditemukan.',
            'work_pattern.in' => 'Pola kerja harus berupa Jam Tetap, Shift, atau Flexi-Time.',
            'rules_json.allowed_methods.required' => 'Pilih minimal satu metode presensi yang diizinkan.',
            'rules_json.allowed_methods.min' => 'Pilih minimal satu metode presensi yang diizinkan.',
            'rules_json.working_days.required' => 'Pilih minimal satu hari kerja aktif.',
            'rules_json.working_days.min' => 'Pilih minimal satu hari kerja aktif.',
            'rules_json.fixed.start_time.required' => 'Jam masuk wajib diisi untuk pola jam tetap.',
            'rules_json.fixed.start_time.date_format' => 'Format jam masuk harus HH:MM.',
            'rules_json.fixed.end_time.required' => 'Jam pulang wajib diisi untuk pola jam tetap.',
            'rules_json.fixed.end_time.date_format' => 'Format jam pulang harus HH:MM.',
            'rules_json.shifts.required' => 'Minimal satu jadwal shift wajib ditambahkan.',
            'rules_json.shifts.min' => 'Minimal satu jadwal shift wajib ditambahkan.',
            'rules_json.flexi.required_daily_minutes.required' => 'Durasi kerja harian wajib diisi untuk pola flexi-time.',
            'rules_json.geofence.latitude.required' => 'Latitude kantor wajib diisi saat geofence diaktifkan.',
            'rules_json.geofence.latitude.between' => 'Latitude kantor harus berada di antara -90 hingga 90.',
            'rules_json.geofence.longitude.required' => 'Longitude kantor wajib diisi saat geofence diaktifkan.',
            'rules_json.geofence.longitude.between' => 'Longitude kantor harus berada di antara -180 hingga 180.',
            'rules_json.geofence.radius_meters.required' => 'Radius geofence wajib diisi saat geofence diaktifkan.',
            'rules_json.geofence.radius_meters.min' => 'Radius geofence minimal 10 meter.',
            'rules_json.geofence.radius_meters.max' => 'Radius geofence maksimal 50.000 meter.',
            'rules_json.timezone.timezone' => 'Zona waktu kebijakan harus berupa zona waktu IANA yang valid.',
        ];
    }
}
