<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Services\Central\CentralTenantManagementService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $slug = $this->input('slug');
        $adminEmail = $this->input('admin_email');
        $contactEmail = $this->input('contact_email');

        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'slug' => is_string($slug) ? strtolower(trim($slug)) : $slug,
            'contact_email' => is_string($contactEmail) && trim($contactEmail) !== '' ? strtolower(trim($contactEmail)) : null,
            'admin_mode' => is_string($this->input('admin_mode')) ? strtolower(trim($this->input('admin_mode'))) : 'none',
            'admin_email' => is_string($adminEmail) && trim($adminEmail) !== '' ? strtolower(trim($adminEmail)) : null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $adminMode = (string) $this->input('admin_mode', 'none');

        return [
            'name' => ['required', 'string', 'min:3', 'max:150'],
            'slug' => [
                'required',
                'string',
                'min:3',
                'max:50',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::notIn(CentralTenantManagementService::RESERVED_SLUGS),
                Rule::unique('sys_tenants', 'slug'),
                Rule::unique('sys_domains', 'domain'),
            ],
            'contact_email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'website' => ['nullable', 'url', 'max:255'],
            'tagline' => ['nullable', 'string', 'max:200'],
            'is_active' => ['sometimes', 'boolean'],
            'admin_mode' => ['required', Rule::in(['none', 'existing', 'create'])],
            'admin_user_id' => [
                Rule::requiredIf($adminMode === 'existing'),
                'nullable',
                'integer',
                Rule::exists('users', 'id'),
            ],
            'admin_name' => [
                Rule::requiredIf($adminMode === 'create'),
                'nullable',
                'string',
                'min:2',
                'max:120',
            ],
            'admin_email' => [
                Rule::requiredIf($adminMode === 'create'),
                'nullable',
                'email',
                'max:150',
                Rule::unique('users', 'email'),
            ],
            'admin_password' => [
                Rule::requiredIf($adminMode === 'create'),
                'nullable',
                'string',
                'min:8',
                'max:128',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama instansi wajib diisi.',
            'slug.required' => 'Slug subdomain instansi wajib diisi.',
            'slug.regex' => 'Slug hanya boleh berisi huruf kecil, angka, dan tanda hubung (-).',
            'slug.not_in' => 'Slug tersebut merupakan subdomain sistem yang dicadangkan.',
            'slug.unique' => 'Slug atau subdomain tersebut sudah digunakan oleh instansi lain.',
            'contact_email.email' => 'Format email kontak tidak valid.',
            'website.url' => 'URL situs web harus diawali http:// atau https://.',
            'admin_mode.in' => 'Mode penugasan Admin Tenant tidak valid.',
            'admin_user_id.required' => 'Pilih akun pengguna global untuk dijadikan Admin Tenant.',
            'admin_user_id.exists' => 'Akun pengguna yang dipilih tidak ditemukan.',
            'admin_name.required' => 'Nama Admin Tenant baru wajib diisi.',
            'admin_email.required' => 'Email Admin Tenant baru wajib diisi.',
            'admin_email.email' => 'Format email Admin Tenant baru tidak valid.',
            'admin_email.unique' => 'Email tersebut sudah terdaftar pada akun pengguna global.',
            'admin_password.required' => 'Kata sandi Admin Tenant baru wajib diisi.',
            'admin_password.min' => 'Kata sandi Admin Tenant minimal 8 karakter.',
        ];
    }
}
