<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\LeaveRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OcrPreviewRequest extends FormRequest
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
            'attachment' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'request_type' => [
                'nullable',
                'string',
                Rule::in([
                    LeaveRequest::TYPE_LEAVE,
                    LeaveRequest::TYPE_SICK,
                    LeaveRequest::TYPE_OFFICIAL_TRAVEL,
                    LeaveRequest::TYPE_PERMIT,
                ]),
            ],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'attachment.required' => 'Berkas lampiran surat wajib diunggah untuk pemindaian OCR.',
            'attachment.file' => 'Lampiran surat harus berupa berkas yang valid.',
            'attachment.mimes' => 'Format lampiran surat hanya mendukung JPG, JPEG, PNG, WEBP, atau PDF.',
            'attachment.max' => 'Ukuran berkas lampiran maksimal 5 MB.',
            'request_type.in' => 'Jenis pengajuan tidak valid.',
            'start_date.date' => 'Format tanggal mulai tidak valid.',
            'end_date.date' => 'Format tanggal selesai tidak valid.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh lebih awal daripada tanggal mulai.',
        ];
    }
}
