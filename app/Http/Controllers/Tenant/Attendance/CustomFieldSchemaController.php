<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\SaveCustomFieldsSchemaRequest;
use App\Models\AttendancePolicy;
use App\Services\Attendance\CustomFieldBuilderService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class CustomFieldSchemaController extends Controller
{
    public function __construct(
        private readonly CustomFieldBuilderService $customFieldBuilderService,
    ) {}

    public function edit(AttendancePolicy $policy): Response
    {
        return Inertia::render('tenant/attendance/policies/custom-fields', [
            'editor' => $this->customFieldBuilderService->getEditorData($policy),
        ]);
    }

    public function update(SaveCustomFieldsSchemaRequest $request, AttendancePolicy $policy): RedirectResponse
    {
        /** @var array<int, array<string, mixed>> $fields */
        $fields = $request->validated('fields');
        $this->customFieldBuilderService->saveSchema($policy, $fields);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Skema field form izin untuk \"{$policy->name}\" berhasil disimpan.",
        ]);

        return to_route('tenant.policies.custom-fields.edit', $policy);
    }

    public function reset(AttendancePolicy $policy): RedirectResponse
    {
        $this->customFieldBuilderService->resetSchema($policy);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Skema field kustom untuk \"{$policy->name}\" telah dikosongkan.",
        ]);

        return to_route('tenant.policies.custom-fields.edit', $policy);
    }
}
