<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\Attendance;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OverrideAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');
        $notes = $this->input('notes');
        $checkInTime = $this->input('check_in_time');
        $checkOutTime = $this->input('check_out_time');

        $this->merge([
            'reason' => is_string($reason) ? trim($reason) : $reason,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
            'check_in_time' => is_string($checkInTime) && trim($checkInTime) !== '' ? trim($checkInTime) : null,
            'check_out_time' => is_string($checkOutTime) && trim($checkOutTime) !== '' ? trim($checkOutTime) : null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'attendance_id' => ['nullable', 'integer', Rule::exists('att_attendances', 'id')],
            'member_id' => ['required_without:attendance_id', 'nullable', 'integer', Rule::exists('org_members', 'id')],
            'attendance_date' => ['required_without:attendance_id', 'nullable', 'date'],
            'status' => ['required', 'string', Rule::in(Attendance::STATUSES)],
            'check_in_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'check_out_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'clear_check_in' => ['sometimes', 'boolean'],
            'clear_check_out' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'attendance_id.exists' => 'Catatan presensi yang akan dikoreksi tidak ditemukan.',
            'member_id.required_without' => 'Pegawai wajib dipilih saat membuat koreksi presensi baru.',
            'member_id.exists' => 'Data pegawai tidak ditemukan.',
            'attendance_date.required_without' => 'Tanggal presensi wajib diisi.',
            'attendance_date.date' => 'Format tanggal presensi tidak valid.',
            'status.required' => 'Status kehadiran wajib dipilih.',
            'status.in' => 'Status kehadiran tidak valid.',
            'check_in_time.regex' => 'Format jam masuk harus HH:MM atau HH:MM:SS.',
            'check_out_time.regex' => 'Format jam pulang harus HH:MM atau HH:MM:SS.',
            'reason.required' => 'Alasan koreksi presensi wajib diisi.',
            'reason.min' => 'Alasan koreksi presensi minimal 5 karakter.',
            'reason.max' => 'Alasan koreksi presensi maksimal 500 karakter.',
            'notes.max' => 'Catatan maksimal 500 karakter.',
        ];
    }
}
