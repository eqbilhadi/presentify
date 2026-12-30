<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\AttendancePolicy;
use App\Models\Holiday;
use App\Models\Member;
use App\Models\Unit;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HolidayService
{
    public function __construct(
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * @return array{
     *     holidays: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         national_count: int,
     *         joint_leave_count: int,
     *         company_count: int,
     *         recurring_count: int,
     *     },
     *     year_options: array<int, int>,
     *     unit_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         depth: int,
     *         path: string,
     *         is_active: bool,
     *     }>,
     * }
     */
    public function getWorkspaceData(
        int $year,
        ?string $holidayType = null,
        ?string $unitScope = null,
        ?string $search = null,
    ): array {
        $yearStart = sprintf('%04d-01-01', $year);
        $yearEnd = sprintf('%04d-12-31', $year);

        $yearHolidays = Holiday::query()
            ->with(['unit:id,name,code,depth,path'])
            ->where(static function ($query) use ($yearStart, $yearEnd): void {
                $query->whereBetween('holiday_date', [$yearStart, $yearEnd])
                    ->orWhere('is_recurring', true);
            })
            ->get()
            ->filter(static function (Holiday $holiday) use ($year): bool {
                if (! $holiday->is_recurring) {
                    return $holiday->holiday_date->year === $year;
                }

                return checkdate($holiday->holiday_date->month, $holiday->holiday_date->day, $year);
            })
            ->sortBy(static function (Holiday $holiday) use ($year): string {
                $effectiveDate = $holiday->is_recurring
                    ? sprintf('%04d-%02d-%02d', $year, $holiday->holiday_date->month, $holiday->holiday_date->day)
                    : $holiday->holiday_date->toDateString();

                return $effectiveDate.'|'.($holiday->unit_id === null ? '0' : '1').'|'.strtolower($holiday->name);
            })
            ->values();

        $summary = [
            'total' => $yearHolidays->count(),
            'national_count' => $yearHolidays->where('holiday_type', Holiday::TYPE_NATIONAL)->count(),
            'joint_leave_count' => $yearHolidays->where('holiday_type', Holiday::TYPE_JOINT_LEAVE)->count(),
            'company_count' => $yearHolidays->where('holiday_type', Holiday::TYPE_COMPANY)->count(),
            'recurring_count' => $yearHolidays->where('is_recurring', true)->count(),
        ];

        $filtered = $yearHolidays;

        if ($holidayType !== null && in_array($holidayType, Holiday::TYPES, true)) {
            $filtered = $filtered->where('holiday_type', $holidayType);
        }

        if ($unitScope === 'global') {
            $filtered = $filtered->whereNull('unit_id');
        } elseif ($unitScope !== null && is_numeric($unitScope)) {
            $filtered = $filtered->where('unit_id', (int) $unitScope);
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (Holiday $holiday) use ($term): bool {
                $haystacks = [
                    strtolower($holiday->name),
                    strtolower((string) ($holiday->notes ?? '')),
                    strtolower($holiday->unit instanceof Unit ? $holiday->unit->name : ''),
                ];

                foreach ($haystacks as $value) {
                    if ($value !== '' && str_contains($value, $term)) {
                        return true;
                    }
                }

                return false;
            });
        }

        $holidaysPayload = $filtered->values()->map(static function (Holiday $holiday) use ($year): array {
            $effectiveDate = $holiday->is_recurring
                ? sprintf('%04d-%02d-%02d', $year, $holiday->holiday_date->month, $holiday->holiday_date->day)
                : $holiday->holiday_date->toDateString();

            return [
                'id' => $holiday->id,
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'effective_date' => $effectiveDate,
                'name' => $holiday->name,
                'holiday_type' => $holiday->holiday_type,
                'is_recurring' => $holiday->is_recurring,
                'unit_id' => $holiday->unit_id,
                'unit' => $holiday->unit instanceof Unit ? [
                    'id' => $holiday->unit->id,
                    'name' => $holiday->unit->name,
                    'code' => $holiday->unit->code,
                    'depth' => $holiday->unit->depth,
                    'path' => $holiday->unit->path,
                ] : null,
                'notes' => $holiday->notes,
            ];
        })->all();

        $currentYear = CarbonImmutable::now(AttendancePolicy::resolveTimezone())->year;
        $yearSet = [
            $currentYear - 1 => true,
            $currentYear => true,
            $currentYear + 1 => true,
            $year => true,
        ];

        $existingDates = Holiday::query()->pluck('holiday_date');
        foreach ($existingDates as $date) {
            if ($date !== null) {
                $parsedYear = CarbonImmutable::parse((string) $date)->year;
                $yearSet[$parsedYear] = true;
            }
        }

        $yearOptions = array_keys($yearSet);
        rsort($yearOptions);

        $unitOptions = Unit::query()
            ->orderBy('path')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'depth', 'path', 'is_active'])
            ->map(static fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => $unit->name,
                'code' => $unit->code,
                'depth' => $unit->depth,
                'path' => $unit->path,
                'is_active' => $unit->is_active,
            ])
            ->values()
            ->all();

        return [
            'holidays' => $holidaysPayload,
            'summary' => $summary,
            'year_options' => $yearOptions,
            'unit_options' => $unitOptions,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Holiday
    {
        return DB::transaction(function () use ($actor, $data): Holiday {
            $dateString = trim((string) $data['holiday_date']);
            $unitId = isset($data['unit_id']) && is_numeric($data['unit_id'])
                ? (int) $data['unit_id']
                : null;

            $this->assertNoDuplicate($dateString, $unitId);

            $actorMember = Member::findActiveForUser($actor);

            $holiday = Holiday::withoutAuditing(function () use ($data, $dateString, $unitId, $actorMember): Holiday {
                return Holiday::query()->create([
                    'holiday_date' => $dateString,
                    'name' => trim((string) $data['name']),
                    'holiday_type' => (string) $data['holiday_type'],
                    'is_recurring' => (bool) ($data['is_recurring'] ?? false),
                    'unit_id' => $unitId,
                    'notes' => is_string($data['notes'] ?? null) && trim($data['notes']) !== ''
                        ? trim($data['notes'])
                        : null,
                    'created_by_member_id' => $actorMember?->id,
                ]);
            });

            $this->auditTrailService->record(
                action: 'holiday_created',
                auditableType: Holiday::class,
                auditableId: $holiday->id,
                auditableLabel: $holiday->auditLabel(),
                summary: "Hari libur \"{$holiday->name}\" ({$dateString}) ditambahkan.",
                after: $holiday->only(['holiday_date', 'name', 'holiday_type', 'is_recurring', 'unit_id', 'notes']),
            );

            return $holiday;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Holiday $holiday, array $data): Holiday
    {
        return DB::transaction(function () use ($holiday, $data): Holiday {
            $dateString = trim((string) $data['holiday_date']);
            $unitId = isset($data['unit_id']) && is_numeric($data['unit_id'])
                ? (int) $data['unit_id']
                : null;

            $this->assertNoDuplicate($dateString, $unitId, $holiday->id);

            $before = [
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'name' => $holiday->name,
                'holiday_type' => $holiday->holiday_type,
                'is_recurring' => $holiday->is_recurring,
                'unit_id' => $holiday->unit_id,
                'notes' => $holiday->notes,
            ];

            Holiday::withoutAuditing(function () use ($holiday, $data, $dateString, $unitId): void {
                $holiday->update([
                    'holiday_date' => $dateString,
                    'name' => trim((string) $data['name']),
                    'holiday_type' => (string) $data['holiday_type'],
                    'is_recurring' => (bool) ($data['is_recurring'] ?? false),
                    'unit_id' => $unitId,
                    'notes' => is_string($data['notes'] ?? null) && trim($data['notes']) !== ''
                        ? trim($data['notes'])
                        : null,
                ]);
            });

            $holiday->refresh();

            $this->auditTrailService->record(
                action: 'holiday_updated',
                auditableType: Holiday::class,
                auditableId: $holiday->id,
                auditableLabel: $holiday->auditLabel(),
                summary: "Hari libur \"{$holiday->name}\" ({$holiday->holiday_date->toDateString()}) diperbarui.",
                before: $before,
                after: [
                    'holiday_date' => $holiday->holiday_date->toDateString(),
                    'name' => $holiday->name,
                    'holiday_type' => $holiday->holiday_type,
                    'is_recurring' => $holiday->is_recurring,
                    'unit_id' => $holiday->unit_id,
                    'notes' => $holiday->notes,
                ],
            );

            return $holiday;
        });
    }

    public function delete(Holiday $holiday): void
    {
        DB::transaction(function () use ($holiday): void {
            $snapshot = [
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'name' => $holiday->name,
                'holiday_type' => $holiday->holiday_type,
                'is_recurring' => $holiday->is_recurring,
                'unit_id' => $holiday->unit_id,
            ];
            $label = $holiday->auditLabel();
            $id = $holiday->id;

            Holiday::withoutAuditing(function () use ($holiday): void {
                $holiday->delete();
            });

            $this->auditTrailService->record(
                action: 'holiday_deleted',
                auditableType: Holiday::class,
                auditableId: $id,
                auditableLabel: $label,
                summary: "Hari libur \"{$snapshot['name']}\" ({$snapshot['holiday_date']}) dihapus.",
                before: $snapshot,
            );
        });
    }

    private function assertNoDuplicate(string $dateString, ?int $unitId, ?int $ignoreId = null): void
    {
        $query = Holiday::query()->whereDate('holiday_date', $dateString);

        if ($unitId === null) {
            $query->whereNull('unit_id');
        } else {
            $query->where('unit_id', $unitId);
        }

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            $scopeLabel = $unitId === null ? 'global instansi' : 'unit kerja tersebut';
            throw ValidationException::withMessages([
                'holiday_date' => "Hari libur pada tanggal {$dateString} untuk cakupan {$scopeLabel} sudah terdaftar.",
            ]);
        }
    }
}
