<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AttendanceReportFilterRequest extends FormRequest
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
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'unit_id' => ['nullable', 'integer', 'exists:org_units,id'],
            'member_id' => ['nullable', 'integer', 'exists:org_members,id'],
            'status' => ['nullable', 'string', Rule::in(['all', ...Attendance::STATUSES])],
            'method' => [
                'nullable',
                'string',
                Rule::in([
                    'all',
                    AttendancePolicy::METHOD_GPS_SELFIE,
                    AttendancePolicy::METHOD_WIFI_IP,
                    AttendancePolicy::METHOD_QR_KIOSK,
                    AttendancePolicy::METHOD_BROWSER_REMOTE,
                ]),
            ],
            'search' => ['nullable', 'string', 'max:120'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string', 'max:50'],
            'format' => ['nullable', 'string', Rule::in(['csv', 'pdf'])],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date_to.after_or_equal' => 'Tanggal selesai tidak boleh lebih awal daripada tanggal mulai.',
            'unit_id.exists' => 'Unit kerja tidak ditemukan.',
            'member_id.exists' => 'Pegawai tidak ditemukan.',
            'format.in' => 'Format ekspor harus berupa csv atau pdf.',
        ];
    }
}
