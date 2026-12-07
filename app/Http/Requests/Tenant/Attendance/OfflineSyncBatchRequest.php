<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\AttendancePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OfflineSyncBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.client_uuid' => ['required', 'uuid'],
            'items.*.action' => ['required', 'string', Rule::in(['check_in', 'check_out'])],
            'items.*.method' => ['required', 'string', Rule::in(AttendancePolicy::METHODS)],
            'items.*.shift_code' => ['nullable', 'string', 'max:40'],
            'items.*.client_recorded_at' => ['required', 'date'],
            'items.*.latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:items.*.longitude'],
            'items.*.longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:items.*.latitude'],
            'items.*.accuracy_meters' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'items.*.device_fingerprint' => ['nullable', 'string', 'max:128'],
            'items.*.device_label' => ['nullable', 'string', 'max:150'],
            'items.*.is_mock_location' => ['sometimes', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.liveness_meta' => ['nullable', 'array'],
            'items.*.liveness_meta.passed' => ['sometimes', 'boolean'],
            'items.*.liveness_meta.confidence' => ['sometimes', 'numeric', 'between:0,1'],
            'items.*.liveness_meta.challenges' => ['sometimes', 'array'],
            'items.*.liveness_meta.challenges.*' => ['string', 'max:40'],
            'items.*.liveness_meta.duration_ms' => ['sometimes', 'integer', 'min:0', 'max:600000'],
            'items.*.photo_base64' => ['nullable', 'string', 'max:3000000'],
            'items.*.signature' => ['required', 'string', 'size:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Daftar antrean presensi offline wajib disertakan.',
            'items.array' => 'Format batch presensi offline harus berupa array.',
            'items.min' => 'Minimal satu item presensi offline diperlukan.',
            'items.max' => 'Maksimal 50 item presensi offline per permintaan sinkronisasi.',
            'items.*.client_uuid.required' => 'Setiap item wajib memiliki client_uuid.',
            'items.*.client_uuid.uuid' => 'Format client_uuid tidak valid.',
            'items.*.action.required' => 'Jenis aksi (check_in/check_out) wajib diisi.',
            'items.*.action.in' => 'Jenis aksi harus berupa check_in atau check_out.',
            'items.*.method.required' => 'Metode presensi wajib diisi.',
            'items.*.method.in' => 'Metode presensi tidak valid.',
            'items.*.client_recorded_at.required' => 'Waktu pencatatan perangkat (client_recorded_at) wajib diisi.',
            'items.*.client_recorded_at.date' => 'Format client_recorded_at tidak valid.',
            'items.*.signature.required' => 'Tanda tangan HMAC payload wajib disertakan.',
            'items.*.signature.size' => 'Tanda tangan HMAC harus berupa 64 karakter heksadesimal SHA-256.',
        ];
    }
}
