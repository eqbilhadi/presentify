<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\LeaveRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLeaveRequestRequest extends FormRequest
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
            'request_type' => [
                'required',
                'string',
                Rule::in([
                    LeaveRequest::TYPE_LEAVE,
                    LeaveRequest::TYPE_SICK,
                    LeaveRequest::TYPE_OFFICIAL_TRAVEL,
                    LeaveRequest::TYPE_PERMIT,
                ]),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'custom_data' => ['nullable', 'array'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'request_type.required' => 'Jenis pengajuan wajib dipilih.',
            'request_type.in' => 'Jenis pengajuan tidak valid.',
            'start_date.required' => 'Tanggal mulai wajib diisi.',
            'start_date.date' => 'Format tanggal mulai tidak valid.',
            'end_date.required' => 'Tanggal selesai wajib diisi.',
            'end_date.date' => 'Format tanggal selesai tidak valid.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh lebih awal daripada tanggal mulai.',
            'reason.required' => 'Alasan atau keperluan pengajuan wajib diisi.',
            'reason.min' => 'Alasan pengajuan minimal 5 karakter.',
            'reason.max' => 'Alasan pengajuan maksimal 2000 karakter.',
            'attachment.file' => 'Lampiran surat harus berupa berkas yang valid.',
            'attachment.mimes' => 'Format lampiran surat hanya mendukung JPG, JPEG, PNG, WEBP, atau PDF.',
            'attachment.max' => 'Ukuran berkas lampiran maksimal 5 MB.',
        ];
    }
}
