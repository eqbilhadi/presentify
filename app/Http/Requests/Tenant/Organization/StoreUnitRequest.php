<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Organization;

use App\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $parentId = $this->input('parent_id');
        $leaderId = $this->input('leader_member_id');

        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'code' => is_string($code) && trim($code) !== '' ? trim($code) : null,
            'parent_id' => $parentId === '' || $parentId === 'none' ? null : $parentId,
            'leader_member_id' => $leaderId === '' || $leaderId === 'none' ? null : $leaderId,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $unit = $this->route('unit');
        $unitId = $unit instanceof Unit ? $unit->id : null;

        return [
            'parent_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
            'name' => ['required', 'string', 'max:150'],
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('org_units', 'code')->ignore($unitId),
            ],
            'leader_member_id' => ['nullable', 'integer', Rule::exists('org_members', 'id')],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama unit kerja wajib diisi.',
            'name.max' => 'Nama unit kerja maksimal 150 karakter.',
            'code.unique' => 'Kode unit kerja sudah digunakan oleh unit lain.',
            'code.max' => 'Kode unit kerja maksimal 50 karakter.',
            'parent_id.exists' => 'Unit kerja induk tidak ditemukan.',
            'leader_member_id.exists' => 'Pimpinan unit tidak ditemukan pada daftar pegawai.',
        ];
    }
}
