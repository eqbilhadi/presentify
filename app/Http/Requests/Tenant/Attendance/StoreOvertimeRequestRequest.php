<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\OvertimeRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOvertimeRequestRequest extends FormRequest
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
            'overtime_date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'overtime_type' => ['required', 'string', Rule::in(OvertimeRequest::TYPES)],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'overtime_date.required' => 'Tanggal lembur wajib diisi.',
            'overtime_date.date' => 'Format tanggal lembur tidak valid.',
            'start_time.required' => 'Jam mulai lembur wajib diisi.',
            'start_time.date_format' => 'Format jam mulai harus HH:MM (contoh: 17:00).',
            'end_time.required' => 'Jam selesai lembur wajib diisi.',
            'end_time.date_format' => 'Format jam selesai harus HH:MM (contoh: 20:00).',
            'overtime_type.required' => 'Jenis hari lembur wajib dipilih.',
            'overtime_type.in' => 'Jenis hari lembur tidak valid.',
            'reason.required' => 'Alasan dan rincian pekerjaan lembur wajib diisi.',
            'reason.min' => 'Alasan lembur minimal 5 karakter.',
            'reason.max' => 'Alasan lembur maksimal 1000 karakter.',
        ];
    }
}
