<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Schedule;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Schedule\StoreWorkScheduleRequest;
use App\Http\Requests\Tenant\Schedule\UpdateWorkScheduleRequest;
use App\Models\WorkSchedule;
use App\Services\Schedule\WorkScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorkScheduleController extends Controller
{
    public function __construct(
        private readonly WorkScheduleService $workScheduleService,
    ) {}

    public function index(Request $request): Response
    {
        $search = $request->string('search')->toString();
        $status = $request->string('status')->toString();
        $normalizedStatus = in_array($status, ['active', 'inactive'], true) ? $status : 'all';
        $unitIdRaw = $request->input('unit_id');
        $unitId = is_numeric($unitIdRaw) ? (int) $unitIdRaw : null;

        $workspace = $this->workScheduleService->getWorkspaceData(
            search: $search !== '' ? $search : null,
            status: $normalizedStatus,
            unitId: $unitId,
        );

        return Inertia::render('tenant/schedules/templates/index', [
            'templates' => $workspace['templates'],
            'summary' => $workspace['summary'],
            'unitOptions' => $workspace['unit_options'],
            'policyOptions' => $workspace['policy_options'],
            'defaultWeeklyDays' => $workspace['default_weekly_days'],
            'filters' => [
                'search' => $search,
                'status' => $normalizedStatus,
                'unit_id' => $unitId !== null ? (string) $unitId : 'all',
            ],
        ]);
    }

    public function store(StoreWorkScheduleRequest $request): RedirectResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $schedule = $this->workScheduleService->create($payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Template jadwal \"{$schedule->name}\" berhasil ditambahkan.",
        ]);

        return to_route('tenant.schedules.templates.index');
    }

    public function update(UpdateWorkScheduleRequest $request, WorkSchedule $workSchedule): RedirectResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $updated = $this->workScheduleService->update($workSchedule, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Template jadwal \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.schedules.templates.index');
    }

    public function toggleStatus(WorkSchedule $workSchedule): RedirectResponse
    {
        $updated = $this->workScheduleService->toggleStatus($workSchedule);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $updated->is_active
                ? "Template jadwal \"{$updated->name}\" diaktifkan."
                : "Template jadwal \"{$updated->name}\" dinonaktifkan.",
        ]);

        return to_route('tenant.schedules.templates.index');
    }

    public function destroy(WorkSchedule $workSchedule): RedirectResponse
    {
        $name = $workSchedule->name;
        $this->workScheduleService->delete($workSchedule);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Template jadwal \"{$name}\" berhasil dihapus.",
        ]);

        return to_route('tenant.schedules.templates.index');
    }
}
