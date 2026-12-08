<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\Attendance;
use App\Models\AttendanceCorrectionRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCorrectionRequestRequest extends FormRequest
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
            'attendance_date' => ['required', 'date'],
            'correction_type' => ['required', 'string', Rule::in(AttendanceCorrectionRequest::TYPES)],
            'requested_check_in_time' => ['nullable', 'date_format:H:i'],
            'requested_check_out_time' => ['nullable', 'date_format:H:i'],
            'requested_status' => ['nullable', 'string', Rule::in([
                Attendance::STATUS_PRESENT,
                Attendance::STATUS_LATE,
                Attendance::STATUS_EARLY_LEAVE,
                Attendance::STATUS_LEAVE,
            ])],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'attendance_date.required' => 'Tanggal presensi yang dikoreksi wajib diisi.',
            'attendance_date.date' => 'Format tanggal presensi tidak valid.',
            'correction_type.required' => 'Jenis koreksi presensi wajib dipilih.',
            'correction_type.in' => 'Jenis koreksi presensi tidak valid.',
            'requested_check_in_time.date_format' => 'Format jam masuk harus HH:MM (contoh: 08:00).',
            'requested_check_out_time.date_format' => 'Format jam pulang harus HH:MM (contoh: 17:00).',
            'requested_status.in' => 'Status kehadiran usulan tidak valid.',
            'reason.required' => 'Alasan koreksi presensi wajib diisi.',
            'reason.min' => 'Alasan koreksi minimal 5 karakter.',
            'reason.max' => 'Alasan koreksi maksimal 1000 karakter.',
        ];
    }
}
