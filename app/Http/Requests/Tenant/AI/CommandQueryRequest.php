<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\AI;

use Illuminate\Foundation\Http\FormRequest;

class CommandQueryRequest extends FormRequest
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
            'question' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question.required' => 'Pertanyaan analisis data wajib diisi.',
            'question.min' => 'Pertanyaan minimal 3 karakter.',
            'question.max' => 'Pertanyaan maksimal 500 karakter.',
        ];
    }
}
