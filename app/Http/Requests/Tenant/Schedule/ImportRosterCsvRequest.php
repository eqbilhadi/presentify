<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Schedule;

use Illuminate\Foundation\Http\FormRequest;

class ImportRosterCsvRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'week_start' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Pilih berkas CSV roster yang akan diimpor.',
            'file.mimes' => 'Berkas harus berformat CSV (.csv atau .txt).',
            'file.max' => 'Ukuran berkas CSV maksimal 2 MB.',
        ];
    }
}
