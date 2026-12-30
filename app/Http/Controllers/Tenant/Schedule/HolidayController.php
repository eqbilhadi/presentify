<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Schedule;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Schedule\StoreHolidayRequest;
use App\Http\Requests\Tenant\Schedule\UpdateHolidayRequest;
use App\Models\AttendancePolicy;
use App\Models\Holiday;
use App\Models\User;
use App\Services\Schedule\HolidayService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HolidayController extends Controller
{
    public function __construct(
        private readonly HolidayService $holidayService,
    ) {}

    public function index(Request $request): Response
    {
        $defaultYear = CarbonImmutable::now(AttendancePolicy::resolveTimezone())->year;
        $yearRaw = $request->input('year');
        $year = is_numeric($yearRaw) && (int) $yearRaw >= 2000 && (int) $yearRaw <= 2100
            ? (int) $yearRaw
            : $defaultYear;

        $type = $request->string('type')->toString();
        $normalizedType = in_array($type, Holiday::TYPES, true) ? $type : 'all';

        $unitScope = $request->string('unit_id')->toString();
        $normalizedUnitScope = $unitScope === 'global' || is_numeric($unitScope) ? $unitScope : 'all';

        $search = $request->string('search')->toString();

        $workspace = $this->holidayService->getWorkspaceData(
            year: $year,
            holidayType: $normalizedType === 'all' ? null : $normalizedType,
            unitScope: $normalizedUnitScope === 'all' ? null : $normalizedUnitScope,
            search: $search !== '' ? $search : null,
        );

        return Inertia::render('tenant/schedules/holidays/index', [
            'holidays' => $workspace['holidays'],
            'summary' => $workspace['summary'],
            'yearOptions' => $workspace['year_options'],
            'unitOptions' => $workspace['unit_options'],
            'filters' => [
                'year' => $year,
                'type' => $normalizedType,
                'unit_id' => $normalizedUnitScope,
                'search' => $search,
            ],
        ]);
    }

    public function store(StoreHolidayRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $holiday = $this->holidayService->create($actor, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Hari libur \"{$holiday->name}\" berhasil ditambahkan.",
        ]);

        return to_route('tenant.holidays.index', ['year' => $holiday->holiday_date->year]);
    }

    public function update(UpdateHolidayRequest $request, Holiday $holiday): RedirectResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $updated = $this->holidayService->update($holiday, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Hari libur \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.holidays.index', ['year' => $updated->holiday_date->year]);
    }

    public function destroy(Holiday $holiday): RedirectResponse
    {
        $name = $holiday->name;
        $year = $holiday->holiday_date->year;
        $this->holidayService->delete($holiday);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Hari libur \"{$name}\" berhasil dihapus.",
        ]);

        return to_route('tenant.holidays.index', ['year' => $year]);
    }
}
