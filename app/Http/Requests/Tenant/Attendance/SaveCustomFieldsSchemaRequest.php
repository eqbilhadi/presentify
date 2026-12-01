<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Attendance;

use App\Models\LeaveRequest;
use App\Services\Attendance\CustomFieldBuilderService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveCustomFieldsSchemaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $rawFields = $this->input('fields');

        if (! is_array($rawFields)) {
            $this->merge(['fields' => []]);

            return;
        }

        $normalized = [];

        foreach ($rawFields as $index => $field) {
            if (! is_array($field)) {
                continue;
            }

            $key = is_string($field['key'] ?? null) ? strtolower(trim($field['key'])) : '';
            $label = is_string($field['label'] ?? null) ? trim($field['label']) : '';
            $placeholder = is_string($field['placeholder'] ?? null) && trim($field['placeholder']) !== ''
                ? trim($field['placeholder'])
                : null;
            $helpText = is_string($field['help_text'] ?? null) && trim($field['help_text']) !== ''
                ? trim($field['help_text'])
                : null;

            $options = null;
            if (is_array($field['options'] ?? null)) {
                $options = array_values(array_map(static function (mixed $opt): array {
                    if (! is_array($opt)) {
                        return ['value' => '', 'label' => ''];
                    }

                    return [
                        'value' => is_string($opt['value'] ?? null) ? trim($opt['value']) : '',
                        'label' => is_string($opt['label'] ?? null) ? trim($opt['label']) : '',
                    ];
                }, $field['options']));
            }

            $requestTypes = [];
            if (is_array($field['request_types'] ?? null)) {
                $requestTypes = array_values(array_unique(array_filter(
                    array_map(static fn (mixed $item): string => is_string($item) ? trim($item) : '', $field['request_types']),
                    static fn (string $item): bool => $item !== '',
                )));
            }

            $normalized[] = [
                'key' => $key,
                'label' => $label,
                'type' => is_string($field['type'] ?? null) ? $field['type'] : CustomFieldBuilderService::TYPE_TEXT,
                'required' => (bool) ($field['required'] ?? false),
                'request_types' => $requestTypes,
                'placeholder' => $placeholder,
                'help_text' => $helpText,
                'options' => $options,
                'validation' => is_array($field['validation'] ?? null) ? $field['validation'] : [],
                'order' => is_numeric($field['order'] ?? null) ? (int) $field['order'] : (int) $index,
            ];
        }

        $this->merge(['fields' => $normalized]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'fields' => ['present', 'array', 'max:30'],
            'fields.*.key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'fields.*.label' => ['required', 'string', 'max:120'],
            'fields.*.type' => ['required', 'string', Rule::in(CustomFieldBuilderService::FIELD_TYPES)],
            'fields.*.required' => ['required', 'boolean'],
            'fields.*.request_types' => ['nullable', 'array', 'max:10'],
            'fields.*.request_types.*' => [
                'string',
                Rule::in([
                    LeaveRequest::TYPE_LEAVE,
                    LeaveRequest::TYPE_SICK,
                    LeaveRequest::TYPE_OFFICIAL_TRAVEL,
                    LeaveRequest::TYPE_PERMIT,
                ]),
            ],
            'fields.*.placeholder' => ['nullable', 'string', 'max:150'],
            'fields.*.help_text' => ['nullable', 'string', 'max:255'],
            'fields.*.options' => ['nullable', 'array', 'max:50'],
            'fields.*.options.*.value' => ['required', 'string', 'max:80'],
            'fields.*.options.*.label' => ['required', 'string', 'max:120'],
            'fields.*.validation' => ['nullable', 'array'],
            'fields.*.validation.min' => ['nullable', 'numeric'],
            'fields.*.validation.max' => ['nullable', 'numeric'],
            'fields.*.validation.max_length' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'fields.*.order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var array<int, array<string, mixed>> $fields */
            $fields = is_array($this->input('fields')) ? $this->input('fields') : [];

            foreach ($fields as $index => $field) {
                $type = (string) ($field['type'] ?? '');

                if ($type === CustomFieldBuilderService::TYPE_SELECT) {
                    $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                    if ($options === []) {
                        $validator->errors()->add(
                            "fields.{$index}.options",
                            'Field bertipe pilihan dropdown wajib memiliki minimal satu opsi.',
                        );
                    }
                }

                /** @var array<string, mixed> $validation */
                $validation = is_array($field['validation'] ?? null) ? $field['validation'] : [];
                $min = $validation['min'] ?? null;
                $max = $validation['max'] ?? null;

                if (is_numeric($min) && is_numeric($max) && (float) $max < (float) $min) {
                    $validator->errors()->add(
                        "fields.{$index}.validation.max",
                        'Nilai maksimum harus lebih besar atau sama dengan nilai minimum.',
                    );
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fields.max' => 'Maksimal 30 field kustom dalam satu kebijakan.',
            'fields.*.key.required' => 'Kunci field wajib diisi.',
            'fields.*.key.regex' => 'Kunci field harus diawali huruf kecil dan hanya berisi huruf kecil, angka, atau garis bawah (_).',
            'fields.*.key.distinct' => 'Setiap field dalam satu kebijakan harus memiliki kunci yang unik.',
            'fields.*.label.required' => 'Label field wajib diisi.',
            'fields.*.type.in' => 'Tipe field tidak didukung.',
            'fields.*.options.*.value.required' => 'Nilai opsi dropdown wajib diisi.',
            'fields.*.options.*.label.required' => 'Label opsi dropdown wajib diisi.',
        ];
    }
}
