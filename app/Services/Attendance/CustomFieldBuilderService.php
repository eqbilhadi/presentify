<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\AttendancePolicy;
use App\Models\LeaveRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CustomFieldBuilderService
{
    public const TYPE_TEXT = 'text';

    public const TYPE_TEXTAREA = 'textarea';

    public const TYPE_NUMBER = 'number';

    public const TYPE_DATE = 'date';

    public const TYPE_SELECT = 'select';

    public const TYPE_CHECKBOX = 'checkbox';

    public const TYPE_FILE = 'file';

    /** @var array<int, string> */
    public const FIELD_TYPES = [
        self::TYPE_TEXT,
        self::TYPE_TEXTAREA,
        self::TYPE_NUMBER,
        self::TYPE_DATE,
        self::TYPE_SELECT,
        self::TYPE_CHECKBOX,
        self::TYPE_FILE,
    ];

    /** @var array<int, string> */
    public const REQUEST_TYPES = [
        LeaveRequest::TYPE_LEAVE,
        LeaveRequest::TYPE_SICK,
        LeaveRequest::TYPE_OFFICIAL_TRAVEL,
        LeaveRequest::TYPE_PERMIT,
    ];

    /**
     * @return array{
     *     policy: array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         work_pattern: string,
     *         is_default: bool,
     *         is_active: bool,
     *     },
     *     fields: array<int, array<string, mixed>>,
     *     json_schema: array<string, mixed>,
     *     field_type_options: array<int, array{value: string, label: string, description: string}>,
     *     request_type_options: array<int, array{value: string, label: string}>,
     *     presets: array<int, array{key: string, label: string, description: string, fields: array<int, array<string, mixed>>}>,
     * }
     */
    public function getEditorData(AttendancePolicy $policy): array
    {
        $fields = $this->normalizeFields(
            is_array($policy->custom_fields_schema) ? $policy->custom_fields_schema : [],
        );

        return [
            'policy' => [
                'id' => $policy->id,
                'name' => $policy->name,
                'code' => $policy->code,
                'work_pattern' => $policy->work_pattern,
                'is_default' => $policy->is_default,
                'is_active' => $policy->is_active,
            ],
            'fields' => $fields,
            'json_schema' => $this->toJsonSchema($fields),
            'field_type_options' => [
                [
                    'value' => self::TYPE_TEXT,
                    'label' => 'Teks Singkat',
                    'description' => 'Input satu baris untuk nomor surat, tujuan, atau keterangan singkat.',
                ],
                [
                    'value' => self::TYPE_TEXTAREA,
                    'label' => 'Teks Panjang',
                    'description' => 'Paragraf uraian atau kronologi keperluan izin.',
                ],
                [
                    'value' => self::TYPE_NUMBER,
                    'label' => 'Angka',
                    'description' => 'Nilai numerik seperti estimasi biaya atau jarak kilometer.',
                ],
                [
                    'value' => self::TYPE_DATE,
                    'label' => 'Tanggal',
                    'description' => 'Pemilih tanggal spesifik misalnya tanggal surat dokter.',
                ],
                [
                    'value' => self::TYPE_SELECT,
                    'label' => 'Pilihan Dropdown',
                    'description' => 'Daftar pilihan tetap yang ditentukan admin.',
                ],
                [
                    'value' => self::TYPE_CHECKBOX,
                    'label' => 'Centang Ya/Tidak',
                    'description' => 'Pernyataan atau konfirmasi biner.',
                ],
                [
                    'value' => self::TYPE_FILE,
                    'label' => 'Lampiran Dokumen',
                    'description' => 'Unggah berkas pendukung seperti surat dokter atau SPT.',
                ],
            ],
            'request_type_options' => [
                ['value' => LeaveRequest::TYPE_LEAVE, 'label' => 'Cuti'],
                ['value' => LeaveRequest::TYPE_SICK, 'label' => 'Izin Sakit'],
                ['value' => LeaveRequest::TYPE_OFFICIAL_TRAVEL, 'label' => 'Dinas Luar / SPT'],
                ['value' => LeaveRequest::TYPE_PERMIT, 'label' => 'Izin Penting'],
            ],
            'presets' => $this->getPresets(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     */
    public function saveSchema(AttendancePolicy $policy, array $fields): AttendancePolicy
    {
        $normalized = $this->normalizeFields($fields);

        return DB::transaction(function () use ($policy, $normalized): AttendancePolicy {
            $policy->update([
                'custom_fields_schema' => $normalized === [] ? null : $normalized,
            ]);

            return $policy->refresh();
        });
    }

    public function resetSchema(AttendancePolicy $policy): AttendancePolicy
    {
        $policy->update(['custom_fields_schema' => null]);

        return $policy->refresh();
    }

    /**
     * Generates a JSON Schema (Draft 2020-12) representation for interoperability and documentation.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public function toJsonSchema(array $fields): array
    {
        $properties = [];
        $required = [];

        foreach ($fields as $field) {
            $key = (string) ($field['key'] ?? '');
            $type = (string) ($field['type'] ?? self::TYPE_TEXT);

            if ($key === '') {
                continue;
            }

            /** @var array<string, mixed> $validation */
            $validation = is_array($field['validation'] ?? null) ? $field['validation'] : [];

            $property = [
                'title' => (string) ($field['label'] ?? $key),
            ];

            if (is_string($field['help_text'] ?? null) && $field['help_text'] !== '') {
                $property['description'] = $field['help_text'];
            }

            if ($type === self::TYPE_NUMBER) {
                $property['type'] = 'number';
                if (is_numeric($validation['min'] ?? null)) {
                    $property['minimum'] = 0 + $validation['min'];
                }
                if (is_numeric($validation['max'] ?? null)) {
                    $property['maximum'] = 0 + $validation['max'];
                }
            } elseif ($type === self::TYPE_CHECKBOX) {
                $property['type'] = 'boolean';
            } elseif ($type === self::TYPE_DATE) {
                $property['type'] = 'string';
                $property['format'] = 'date';
            } elseif ($type === self::TYPE_SELECT) {
                $property['type'] = 'string';
                /** @var array<int, array{value: string, label: string}> $options */
                $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                $property['enum'] = array_values(array_map(
                    static fn (array $option): string => (string) $option['value'],
                    $options,
                ));
            } elseif ($type === self::TYPE_FILE) {
                $property['type'] = 'string';
                $property['contentMediaType'] = 'application/octet-stream';
            } else {
                $property['type'] = 'string';
                if (is_numeric($validation['max_length'] ?? null)) {
                    $property['maxLength'] = (int) $validation['max_length'];
                }
            }

            $properties[$key] = $property;

            if ((bool) ($field['required'] ?? false)) {
                $required[] = $key;
            }
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties === [] ? new \stdClass : $properties,
            'required' => $required,
        ];
    }

    /**
     * Builds Laravel validation rules for `custom_data.*` submissions based on a policy's schema,
     * optionally scoped to a specific leave request type.
     *
     * @return array<string, array<int, mixed>>
     */
    public function buildValidationRules(
        AttendancePolicy $policy,
        string $prefix = 'custom_data',
        ?string $requestType = null,
    ): array {
        $allFields = $this->normalizeFields(
            is_array($policy->custom_fields_schema) ? $policy->custom_fields_schema : [],
        );
        $fields = $this->filterFieldsForRequestType($allFields, $requestType);

        /** @var array<string, array<int, mixed>> $rules */
        $rules = [
            $prefix => [$fields === [] ? 'nullable' : 'sometimes', 'array'],
        ];

        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $type = (string) $field['type'];
            $isRequired = (bool) $field['required'];
            /** @var array<string, mixed> $validation */
            $validation = is_array($field['validation'] ?? null) ? $field['validation'] : [];

            $fieldRules = [$isRequired ? 'required' : 'nullable'];

            if ($type === self::TYPE_NUMBER) {
                $fieldRules[] = 'numeric';
                if (is_numeric($validation['min'] ?? null)) {
                    $fieldRules[] = 'min:'.$validation['min'];
                }
                if (is_numeric($validation['max'] ?? null)) {
                    $fieldRules[] = 'max:'.$validation['max'];
                }
            } elseif ($type === self::TYPE_DATE) {
                $fieldRules[] = 'date';
            } elseif ($type === self::TYPE_CHECKBOX) {
                $fieldRules = [$isRequired ? 'accepted' : 'sometimes', 'boolean'];
            } elseif ($type === self::TYPE_SELECT) {
                /** @var array<int, array{value: string, label: string}> $options */
                $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                $allowedValues = array_map(static fn (array $option): string => (string) $option['value'], $options);
                $fieldRules[] = 'string';
                if ($allowedValues !== []) {
                    $fieldRules[] = Rule::in($allowedValues);
                }
            } else {
                $fieldRules[] = 'string';
                $maxLen = is_numeric($validation['max_length'] ?? null)
                    ? (int) $validation['max_length']
                    : ($type === self::TYPE_TEXTAREA ? 2000 : 255);
                $fieldRules[] = 'max:'.$maxLen;
            }

            $rules["{$prefix}.{$key}"] = $fieldRules;
        }

        return $rules;
    }

    /**
     * Filters normalized custom fields by leave request type. Fields with empty `request_types`
     * apply to every request type.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<int, array<string, mixed>>
     */
    public function filterFieldsForRequestType(array $fields, ?string $requestType): array
    {
        if ($requestType === null || $requestType === '') {
            return $fields;
        }

        return array_values(array_filter(
            $fields,
            static function (array $field) use ($requestType): bool {
                /** @var array<int, string> $allowed */
                $allowed = is_array($field['request_types'] ?? null) ? $field['request_types'] : [];

                return $allowed === [] || in_array($requestType, $allowed, true);
            },
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<int, array<string, mixed>>
     */
    public function normalizeFields(array $fields): array
    {
        $normalized = [];

        foreach ($fields as $index => $field) {
            $label = trim((string) ($field['label'] ?? ''));
            $rawKey = trim((string) ($field['key'] ?? ''));
            $key = $rawKey !== ''
                ? Str::snake(preg_replace('/[^a-zA-Z0-9_]+/', '_', $rawKey) ?? '')
                : Str::snake($label);

            if ($key === '' || $label === '') {
                continue;
            }

            $type = (string) ($field['type'] ?? self::TYPE_TEXT);
            if (! in_array($type, self::FIELD_TYPES, true)) {
                $type = self::TYPE_TEXT;
            }

            $options = [];
            if ($type === self::TYPE_SELECT && is_array($field['options'] ?? null)) {
                foreach ($field['options'] as $option) {
                    if (! is_array($option)) {
                        continue;
                    }
                    $optValue = trim((string) ($option['value'] ?? ''));
                    $optLabel = trim((string) ($option['label'] ?? ''));
                    if ($optValue !== '' && $optLabel !== '') {
                        $options[] = [
                            'value' => $optValue,
                            'label' => $optLabel,
                        ];
                    }
                }
            }

            /** @var array<string, mixed> $rawValidation */
            $rawValidation = is_array($field['validation'] ?? null) ? $field['validation'] : [];

            $requestTypes = [];
            if (is_array($field['request_types'] ?? null)) {
                foreach ($field['request_types'] as $reqType) {
                    if (is_string($reqType) && in_array($reqType, self::REQUEST_TYPES, true) && ! in_array($reqType, $requestTypes, true)) {
                        $requestTypes[] = $reqType;
                    }
                }
            }

            $normalized[] = [
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'request_types' => $requestTypes,
                'placeholder' => isset($field['placeholder']) && trim((string) $field['placeholder']) !== ''
                    ? trim((string) $field['placeholder'])
                    : null,
                'help_text' => isset($field['help_text']) && trim((string) $field['help_text']) !== ''
                    ? trim((string) $field['help_text'])
                    : null,
                'options' => $options,
                'validation' => [
                    'min' => is_numeric($rawValidation['min'] ?? null) ? 0 + $rawValidation['min'] : null,
                    'max' => is_numeric($rawValidation['max'] ?? null) ? 0 + $rawValidation['max'] : null,
                    'max_length' => is_numeric($rawValidation['max_length'] ?? null) ? (int) $rawValidation['max_length'] : null,
                ],
                'order' => is_numeric($field['order'] ?? null) ? (int) $field['order'] : $index,
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(
            static function (array $field, int $idx): array {
                $field['order'] = $idx;

                return $field;
            },
            $normalized,
            array_keys($normalized),
        );
    }

    /**
     * @return array<int, array{key: string, label: string, description: string, fields: array<int, array<string, mixed>>}>
     */
    private function getPresets(): array
    {
        return [
            [
                'key' => 'medical_leave',
                'label' => 'Izin Sakit & Surat Dokter',
                'description' => 'Field diagnosa singkat, tanggal surat, fasilitas kesehatan, dan lampiran surat dokter.',
                'fields' => $this->normalizeFields([
                    [
                        'key' => 'nama_faskes',
                        'label' => 'Nama Fasilitas Kesehatan / Dokter',
                        'type' => self::TYPE_TEXT,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_SICK],
                        'placeholder' => 'Contoh: RSUD Kota / Klinik Pratama',
                        'order' => 0,
                    ],
                    [
                        'key' => 'tanggal_surat_dokter',
                        'label' => 'Tanggal Terbit Surat Dokter',
                        'type' => self::TYPE_DATE,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_SICK],
                        'order' => 1,
                    ],
                    [
                        'key' => 'surat_dokter',
                        'label' => 'Lampiran Surat Keterangan Dokter',
                        'type' => self::TYPE_FILE,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_SICK],
                        'help_text' => 'Unggah foto atau scan PDF surat keterangan dokter.',
                        'order' => 2,
                    ],
                ]),
            ],
            [
                'key' => 'official_travel',
                'label' => 'Dinas Luar / SPT',
                'description' => 'Nomor SPT, lokasi tujuan, jenis penugasan, dan dokumen surat tugas.',
                'fields' => $this->normalizeFields([
                    [
                        'key' => 'nomor_spt',
                        'label' => 'Nomor Surat Perintah Tugas (SPT)',
                        'type' => self::TYPE_TEXT,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_OFFICIAL_TRAVEL],
                        'placeholder' => 'Contoh: 094/128/SPT/2026',
                        'order' => 0,
                    ],
                    [
                        'key' => 'jenis_penugasan',
                        'label' => 'Jenis Penugasan',
                        'type' => self::TYPE_SELECT,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_OFFICIAL_TRAVEL],
                        'options' => [
                            ['value' => 'dalam_kota', 'label' => 'Dinas Dalam Kota'],
                            ['value' => 'luar_kota', 'label' => 'Dinas Luar Kota'],
                            ['value' => 'diklat', 'label' => 'Bimtek / Diklat'],
                        ],
                        'order' => 1,
                    ],
                    [
                        'key' => 'lokasi_tujuan',
                        'label' => 'Lokasi Tujuan',
                        'type' => self::TYPE_TEXT,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_OFFICIAL_TRAVEL],
                        'placeholder' => 'Nama instansi atau kota tujuan',
                        'order' => 2,
                    ],
                    [
                        'key' => 'dokumen_spt',
                        'label' => 'Dokumen SPT',
                        'type' => self::TYPE_FILE,
                        'required' => false,
                        'request_types' => [LeaveRequest::TYPE_OFFICIAL_TRAVEL],
                        'order' => 3,
                    ],
                ]),
            ],
            [
                'key' => 'special_leave',
                'label' => 'Izin Keperluan Penting',
                'description' => 'Kategori alasan penting, uraian singkat, dan kontak darurat yang dapat dihubungi.',
                'fields' => $this->normalizeFields([
                    [
                        'key' => 'kategori_keperluan',
                        'label' => 'Kategori Keperluan',
                        'type' => self::TYPE_SELECT,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_PERMIT],
                        'options' => [
                            ['value' => 'keluarga', 'label' => 'Urusan Keluarga Inti'],
                            ['value' => 'kedukaan', 'label' => 'Berita Duka / Takziah'],
                            ['value' => 'lainnya', 'label' => 'Keperluan Mendesak Lainnya'],
                        ],
                        'order' => 0,
                    ],
                    [
                        'key' => 'kontak_darurat',
                        'label' => 'Nomor Telepon yang Dapat Dihubungi',
                        'type' => self::TYPE_TEXT,
                        'required' => true,
                        'request_types' => [LeaveRequest::TYPE_PERMIT, LeaveRequest::TYPE_LEAVE],
                        'placeholder' => '08xxxxxxxxxx',
                        'order' => 1,
                    ],
                    [
                        'key' => 'uraian_keperluan',
                        'label' => 'Uraian Tambahan',
                        'type' => self::TYPE_TEXTAREA,
                        'required' => false,
                        'request_types' => [LeaveRequest::TYPE_PERMIT],
                        'placeholder' => 'Jelaskan secara ringkas keperluan Anda',
                        'order' => 2,
                    ],
                ]),
            ],
        ];
    }
}
