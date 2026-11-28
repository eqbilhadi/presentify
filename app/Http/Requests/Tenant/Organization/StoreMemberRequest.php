<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Organization;

use App\Models\Member;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');
        $nip = $this->input('nip');
        $position = $this->input('position');
        $unitId = $this->input('unit_id');
        $tenantUserId = $this->input('tenant_user_id');

        $this->merge([
            'tenant_user_id' => $tenantUserId === '' || $tenantUserId === 'none' ? null : $tenantUserId,
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'email' => is_string($email) ? strtolower(trim($email)) : $email,
            'nip' => is_string($nip) && trim($nip) !== '' ? trim($nip) : null,
            'position' => is_string($position) && trim($position) !== '' ? trim($position) : null,
            'unit_id' => $unitId === '' || $unitId === 'none' ? null : $unitId,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $member = $this->route('member');
        $memberId = $member instanceof Member ? $member->id : null;
        $isUpdate = $member instanceof Member;

        $tenant = tenancy()->tenant;
        $tenantKey = $tenant instanceof Tenant ? (string) $tenant->getTenantKey() : '';
        $hasTenantUserId = ! $isUpdate && $this->filled('tenant_user_id');

        $email = is_string($this->input('email')) ? $this->input('email') : '';
        $existingGlobalUser = ! $isUpdate && ! $hasTenantUserId && $email !== ''
            ? User::query()->where('email', $email)->exists()
            : false;

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'nip' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('org_members', 'nip')->ignore($memberId),
            ],
            'position' => ['nullable', 'string', 'max:150'],
            'unit_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
            'is_active' => ['sometimes', 'boolean'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => [
                'string',
                Rule::exists(config('permission.table_names.roles', 'rbac_roles'), 'id')
                    ->where('guard_name', 'web'),
            ],
        ];

        if (! $isUpdate) {
            $rules['tenant_user_id'] = [
                'nullable',
                'integer',
                Rule::exists(TenantUser::class, 'user_id')
                    ->where('tenant_id', $tenantKey)
                    ->where('is_active', true),
            ];
            $rules['email'] = $hasTenantUserId
                ? ['nullable', 'string', 'email', 'max:255']
                : ['required', 'string', 'email', 'max:255'];
            $rules['password'] = ($hasTenantUserId || $existingGlobalUser)
                ? ['nullable', 'string', 'confirmed', Password::defaults()]
                : ['required', 'string', 'confirmed', Password::defaults()];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tenant_user_id.exists' => 'Pengguna tenant tidak ditemukan atau tidak aktif pada instansi ini.',
            'name.required' => 'Nama pegawai wajib diisi.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'password.required' => 'Kata sandi wajib diisi untuk akun pengguna baru.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'nip.unique' => 'NIP sudah digunakan oleh pegawai lain di instansi ini.',
            'unit_id.exists' => 'Unit kerja yang dipilih tidak ditemukan.',
            'role_ids.required' => 'Minimal satu peran tenant wajib dipilih.',
            'role_ids.min' => 'Minimal satu peran tenant wajib dipilih.',
        ];
    }
}
