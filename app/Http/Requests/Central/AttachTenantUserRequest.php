<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Services\Central\CentralTenantManagementService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AttachTenantUserRequest extends FormRequest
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
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'role' => ['sometimes', 'string', Rule::in(CentralTenantManagementService::ASSIGNABLE_TENANT_ROLES)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_id.required' => 'Pilih pengguna global yang akan dihubungkan ke instansi.',
            'user_id.exists' => 'Pengguna global tidak ditemukan.',
            'role.in' => 'Peran tenant awal harus berupa admin_tenant, verifier, atau member.',
        ];
    }
}
