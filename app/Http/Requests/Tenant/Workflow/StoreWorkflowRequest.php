<?php

declare(strict_types=1);

namespace App\Http\Requests\Tenant\Workflow;

use App\Models\Workflow;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreWorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $description = $this->input('description');
        $unitId = $this->input('unit_id');
        $rawSteps = $this->input('steps');

        $normalizedSteps = [];
        if (is_array($rawSteps)) {
            foreach ($rawSteps as $index => $step) {
                if (! is_array($step)) {
                    continue;
                }

                $roleId = $step['approver_role_id'] ?? null;
                $memberId = $step['approver_member_id'] ?? null;

                $normalizedSteps[] = [
                    'step' => (int) $index + 1,
                    'name' => is_string($step['name'] ?? null) ? trim($step['name']) : '',
                    'approver_type' => is_string($step['approver_type'] ?? null)
                        ? $step['approver_type']
                        : Workflow::APPROVER_UNIT_LEADER,
                    'approver_role_id' => $roleId === '' || $roleId === 'none' ? null : $roleId,
                    'approver_member_id' => $memberId === '' || $memberId === 'none' ? null : $memberId,
                    'allow_delegation' => (bool) ($step['allow_delegation'] ?? true),
                    'auto_skip_if_requester_is_approver' => (bool) ($step['auto_skip_if_requester_is_approver'] ?? true),
                ];
            }
        }

        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'code' => is_string($code) && trim($code) !== '' ? strtoupper(trim($code)) : null,
            'description' => is_string($description) && trim($description) !== '' ? trim($description) : null,
            'unit_id' => $unitId === '' || $unitId === 'none' ? null : $unitId,
            'steps' => $normalizedSteps,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $workflow = $this->route('workflow');
        $workflowId = $workflow instanceof Workflow ? $workflow->id : null;

        return [
            'name' => ['required', 'string', 'max:150'],
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('wf_workflows', 'code')->ignore($workflowId),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'target_type' => ['required', 'string', Rule::in(Workflow::TARGET_TYPES)],
            'unit_id' => ['nullable', 'integer', Rule::exists('org_units', 'id')],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:9999'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.name' => ['required', 'string', 'max:120'],
            'steps.*.approver_type' => ['required', 'string', Rule::in(Workflow::APPROVER_TYPES)],
            'steps.*.approver_role_id' => [
                'nullable',
                'string',
                Rule::exists(config('permission.table_names.roles', 'rbac_roles'), 'id')
                    ->where('guard_name', 'web'),
            ],
            'steps.*.approver_member_id' => [
                'nullable',
                'integer',
                Rule::exists('org_members', 'id')->whereNull('deleted_at'),
            ],
            'steps.*.allow_delegation' => ['sometimes', 'boolean'],
            'steps.*.auto_skip_if_requester_is_approver' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var array<int, array<string, mixed>> $steps */
            $steps = is_array($this->input('steps')) ? $this->input('steps') : [];

            foreach ($steps as $index => $step) {
                $type = (string) ($step['approver_type'] ?? '');

                if ($type === Workflow::APPROVER_ROLE && empty($step['approver_role_id'])) {
                    $validator->errors()->add(
                        "steps.{$index}.approver_role_id",
                        'Peran penyetuju wajib dipilih untuk tipe persetujuan berbasis peran.',
                    );
                }

                if ($type === Workflow::APPROVER_SPECIFIC_MEMBER && empty($step['approver_member_id'])) {
                    $validator->errors()->add(
                        "steps.{$index}.approver_member_id",
                        'Pegawai penyetuju wajib dipilih untuk tipe penyetuju tertentu.',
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
            'name.required' => 'Nama alur persetujuan wajib diisi.',
            'code.unique' => 'Kode alur persetujuan sudah digunakan.',
            'target_type.in' => 'Jenis pengajuan tidak valid.',
            'unit_id.exists' => 'Unit kerja yang dipilih tidak ditemukan.',
            'steps.required' => 'Minimal satu tahapan persetujuan wajib didefinisikan.',
            'steps.min' => 'Minimal satu tahapan persetujuan wajib didefinisikan.',
            'steps.*.name.required' => 'Nama tahapan persetujuan wajib diisi.',
            'steps.*.approver_type.in' => 'Tipe penyetuju pada tahapan tidak valid.',
        ];
    }
}
