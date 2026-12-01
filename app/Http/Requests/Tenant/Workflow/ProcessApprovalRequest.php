<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Workflow;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProcessApprovalRequest extends FormRequest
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
            'action' => ['required', 'string', Rule::in(['approve', 'reject'])],
            'decision_notes' => [
                Rule::requiredIf(fn (): bool => $this->input('action') === 'reject'),
                'nullable',
                'string',
                'min:3',
                'max:1000',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'action.required' => 'Tindakan persetujuan wajib dipilih.',
            'action.in' => 'Tindakan persetujuan harus berupa approve atau reject.',
            'decision_notes.required' => 'Alasan penolakan wajib diisi minimal 3 karakter.',
            'decision_notes.min' => 'Catatan keputusan minimal 3 karakter.',
            'decision_notes.max' => 'Catatan keputusan maksimal 1000 karakter.',
        ];
    }
}
