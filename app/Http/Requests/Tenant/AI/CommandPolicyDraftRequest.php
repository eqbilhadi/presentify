<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\AI;

use Illuminate\Foundation\Http\FormRequest;

class CommandPolicyDraftRequest extends FormRequest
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
            'instruction' => ['required', 'string', 'min:10', 'max:1500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'instruction.required' => 'Instruksi kebijakan presensi wajib diisi.',
            'instruction.min' => 'Instruksi kebijakan minimal 10 karakter agar aturan dapat disusun dengan akurat.',
            'instruction.max' => 'Instruksi kebijakan maksimal 1.500 karakter.',
        ];
    }
}
