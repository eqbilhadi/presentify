<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantAiQuotaRequest extends FormRequest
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
            'period_month' => ['sometimes', 'nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'monthly_token_limit' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'is_enabled' => ['required', 'boolean'],
            'reset_usage' => ['sometimes', 'boolean'],
            'tokens_used' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'period_month.regex' => 'Format periode bulan harus YYYY-MM (contoh: 2026-12).',
            'monthly_token_limit.required' => 'Batas kuota token bulanan wajib diisi.',
            'monthly_token_limit.integer' => 'Batas kuota token bulanan harus berupa angka bulat.',
            'monthly_token_limit.min' => 'Batas kuota token bulanan minimal 0.',
            'monthly_token_limit.max' => 'Batas kuota token bulanan maksimal 1.000.000.000.',
            'is_enabled.required' => 'Status aktif layanan AI wajib dipilih.',
            'is_enabled.boolean' => 'Status aktif layanan AI tidak valid.',
            'reset_usage.boolean' => 'Opsi reset pemakaian token tidak valid.',
            'tokens_used.integer' => 'Jumlah token terpakai harus berupa angka bulat.',
            'tokens_used.min' => 'Jumlah token terpakai minimal 0.',
        ];
    }
}
