<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Organization;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDelegationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $notes = $this->input('notes');

        $this->merge([
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'from_member_id' => [
                'required',
                'integer',
                Rule::exists('org_members', 'id')->whereNull('deleted_at'),
            ],
            'to_member_id' => [
                'required',
                'integer',
                'different:from_member_id',
                Rule::exists('org_members', 'id')->whereNull('deleted_at'),
            ],
            'unit_id' => [
                'required',
                'integer',
                Rule::exists('org_units', 'id'),
            ],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from_member_id.required' => 'Pemberi wewenang wajib dipilih.',
            'from_member_id.exists' => 'Pemberi wewenang tidak ditemukan pada daftar pegawai.',
            'to_member_id.required' => 'Penerima delegasi wajib dipilih.',
            'to_member_id.different' => 'Penerima delegasi tidak boleh sama dengan pemberi wewenang.',
            'to_member_id.exists' => 'Penerima delegasi tidak ditemukan pada daftar pegawai.',
            'unit_id.required' => 'Unit kerja cakupan delegasi wajib dipilih.',
            'unit_id.exists' => 'Unit kerja yang dipilih tidak ditemukan.',
            'starts_at.required' => 'Tanggal dan waktu mulai delegasi wajib diisi.',
            'starts_at.date' => 'Format waktu mulai delegasi tidak valid.',
            'ends_at.required' => 'Tanggal dan waktu selesai delegasi wajib diisi.',
            'ends_at.date' => 'Format waktu selesai delegasi tidak valid.',
            'ends_at.after' => 'Waktu selesai delegasi harus lebih akhir daripada waktu mulai.',
            'notes.max' => 'Catatan delegasi maksimal 1000 karakter.',
        ];
    }
}
