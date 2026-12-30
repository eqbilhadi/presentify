<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\AttendancePolicy;
use App\Models\Unit;
use App\Models\WorkSchedule;
use App\Services\Audit\AuditTrailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkScheduleService
{
    public function __construct(
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * @return array{
     *     templates: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         active: int,
     *         default_count: int,
     *         unit_scoped: int,
     *     },
     *     unit_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         depth: int,
     *         path: string,
     *         is_active: bool,
     *     }>,
     *     policy_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         work_pattern: string,
     *         is_default: bool,
     *         shifts: array<int, array{
     *             code: string,
     *             name: string,
     *             start_time: string,
     *             end_time: string,
     *             crosses_midnight: bool,
     *         }>,
     *     }>,
     *     default_weekly_days: array<int|string, array<string, mixed>>,
     * }
     */
    public function getWorkspaceData(
        ?string $search = null,
        string $status = 'all',
        ?int $unitId = null,
    ): array {
        $allTemplates = WorkSchedule::query()
            ->with([
                'unit:id,name,code,depth,path',
                'policy:id,name,code,work_pattern',
            ])
            ->withCount('memberSchedules')
            ->orderByDesc('is_default')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $total = $allTemplates->count();
        $active = $allTemplates->where('is_active', true)->count();
        $defaultCount = $allTemplates->where('is_default', true)->count();
        $unitScoped = $allTemplates->whereNotNull('unit_id')->count();

        $filtered = $allTemplates;

        if ($status === 'active') {
            $filtered = $filtered->where('is_active', true);
        } elseif ($status === 'inactive') {
            $filtered = $filtered->where('is_active', false);
        }

        if ($unitId !== null) {
            $filtered = $filtered->where('unit_id', $unitId);
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (WorkSchedule $schedule) use ($term): bool {
                $haystacks = [
                    strtolower($schedule->name),
                    strtolower($schedule->code),
                    strtolower((string) ($schedule->description ?? '')),
                    strtolower($schedule->unit instanceof Unit ? $schedule->unit->name : ''),
                    strtolower($schedule->policy instanceof AttendancePolicy ? $schedule->policy->name : ''),
                ];

                foreach ($haystacks as $value) {
                    if ($value !== '' && str_contains($value, $term)) {
                        return true;
                    }
                }

                return false;
            });
        }

        $templatesPayload = $filtered->values()->map(function (WorkSchedule $schedule): array {
            $memberSchedulesCount = is_numeric($schedule->getAttribute('member_schedules_count'))
                ? (int) $schedule->getAttribute('member_schedules_count')
                : 0;

            return [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'code' => $schedule->code,
                'description' => $schedule->description,
                'unit_id' => $schedule->unit_id,
                'unit' => $schedule->unit instanceof Unit ? [
                    'id' => $schedule->unit->id,
                    'name' => $schedule->unit->name,
                    'code' => $schedule->unit->code,
                    'depth' => $schedule->unit->depth,
                    'path' => $schedule->unit->path,
                ] : null,
                'policy_id' => $schedule->policy_id,
                'policy' => $schedule->policy instanceof AttendancePolicy ? [
                    'id' => $schedule->policy->id,
                    'name' => $schedule->policy->name,
                    'code' => $schedule->policy->code,
                    'work_pattern' => $schedule->policy->work_pattern,
                ] : null,
                'weekly_days_json' => $this->normalizeWeeklyDays($schedule->weekly_days_json),
                'is_default' => $schedule->is_default,
                'is_active' => $schedule->is_active,
                'assigned_members_count' => $memberSchedulesCount,
            ];
        })->all();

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

        $policyOptions = AttendancePolicy::query()
            ->active()
            ->orderByDesc('is_default')
            ->orderBy('priority')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'work_pattern', 'is_default', 'rules_json'])
            ->map(function (AttendancePolicy $policy): array {
                return [
                    'id' => $policy->id,
                    'name' => $policy->name,
                    'code' => $policy->code,
                    'work_pattern' => $policy->work_pattern,
                    'is_default' => $policy->is_default,
                    'shifts' => $this->extractPolicyShifts($policy),
                ];
            })
            ->values()
            ->all();

        return [
            'templates' => $templatesPayload,
            'summary' => [
                'total' => $total,
                'active' => $active,
                'default_count' => $defaultCount,
                'unit_scoped' => $unitScoped,
            ],
            'unit_options' => $unitOptions,
            'policy_options' => $policyOptions,
            'default_weekly_days' => $this->defaultWeeklyDaysTemplate(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): WorkSchedule
    {
        return DB::transaction(function () use ($data): WorkSchedule {
            $unitId = isset($data['unit_id']) && is_numeric($data['unit_id'])
                ? (int) $data['unit_id']
                : null;
            $policyId = isset($data['policy_id']) && is_numeric($data['policy_id'])
                ? (int) $data['policy_id']
                : null;
            $isDefault = $unitId === null && (bool) ($data['is_default'] ?? false);
            $isActive = $isDefault ? true : (bool) ($data['is_active'] ?? true);

            if ($isDefault) {
                WorkSchedule::query()
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            /** @var array<int|string, array<string, mixed>> $rawDays */
            $rawDays = is_array($data['weekly_days_json'] ?? null) ? $data['weekly_days_json'] : [];

            $schedule = WorkSchedule::withoutAuditing(function () use (
                $data,
                $unitId,
                $policyId,
                $rawDays,
                $isDefault,
                $isActive,
            ): WorkSchedule {
                return WorkSchedule::query()->create([
                    'name' => trim((string) $data['name']),
                    'code' => strtoupper(trim((string) $data['code'])),
                    'description' => is_string($data['description'] ?? null) && trim($data['description']) !== ''
                        ? trim($data['description'])
                        : null,
                    'unit_id' => $unitId,
                    'policy_id' => $policyId,
                    'weekly_days_json' => $this->normalizeWeeklyDays($rawDays),
                    'is_default' => $isDefault,
                    'is_active' => $isActive,
                ]);
            });

            $this->auditTrailService->record(
                action: 'work_schedule_created',
                auditableType: WorkSchedule::class,
                auditableId: $schedule->id,
                auditableLabel: $schedule->auditLabel(),
                summary: "Template jadwal mingguan \"{$schedule->name}\" ({$schedule->code}) dibuat.",
                after: $schedule->only(['name', 'code', 'unit_id', 'policy_id', 'is_default', 'is_active']),
            );

            return $schedule;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(WorkSchedule $workSchedule, array $data): WorkSchedule
    {
        return DB::transaction(function () use ($workSchedule, $data): WorkSchedule {
            $unitId = isset($data['unit_id']) && is_numeric($data['unit_id'])
                ? (int) $data['unit_id']
                : null;
            $policyId = isset($data['policy_id']) && is_numeric($data['policy_id'])
                ? (int) $data['policy_id']
                : null;
            $isDefault = $unitId === null && (bool) ($data['is_default'] ?? false);
            $isActive = (bool) ($data['is_active'] ?? true);

            if ($isDefault && ! $isActive) {
                throw ValidationException::withMessages([
                    'is_active' => 'Template jadwal default global harus tetap berstatus aktif.',
                ]);
            }

            $before = $workSchedule->only(['name', 'code', 'unit_id', 'policy_id', 'is_default', 'is_active']);

            if ($isDefault) {
                WorkSchedule::query()
                    ->where('id', '!=', $workSchedule->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            /** @var array<int|string, array<string, mixed>> $rawDays */
            $rawDays = is_array($data['weekly_days_json'] ?? null) ? $data['weekly_days_json'] : [];

            WorkSchedule::withoutAuditing(function () use (
                $workSchedule,
                $data,
                $unitId,
                $policyId,
                $rawDays,
                $isDefault,
                $isActive,
            ): void {
                $workSchedule->update([
                    'name' => trim((string) $data['name']),
                    'code' => strtoupper(trim((string) $data['code'])),
                    'description' => is_string($data['description'] ?? null) && trim($data['description']) !== ''
                        ? trim($data['description'])
                        : null,
                    'unit_id' => $unitId,
                    'policy_id' => $policyId,
                    'weekly_days_json' => $this->normalizeWeeklyDays($rawDays),
                    'is_default' => $isDefault,
                    'is_active' => $isActive,
                ]);
            });

            $workSchedule->refresh();

            $this->auditTrailService->record(
                action: 'work_schedule_updated',
                auditableType: WorkSchedule::class,
                auditableId: $workSchedule->id,
                auditableLabel: $workSchedule->auditLabel(),
                summary: "Template jadwal mingguan \"{$workSchedule->name}\" ({$workSchedule->code}) diperbarui.",
                before: $before,
                after: $workSchedule->only(['name', 'code', 'unit_id', 'policy_id', 'is_default', 'is_active']),
            );

            return $workSchedule;
        });
    }

    public function toggleStatus(WorkSchedule $workSchedule): WorkSchedule
    {
        if ($workSchedule->is_default && $workSchedule->is_active) {
            throw ValidationException::withMessages([
                'is_active' => 'Template jadwal default global tidak dapat dinonaktifkan. Tetapkan template default lain terlebih dahulu.',
            ]);
        }

        return DB::transaction(function () use ($workSchedule): WorkSchedule {
            $before = ['is_active' => $workSchedule->is_active];
            $nextState = ! $workSchedule->is_active;

            WorkSchedule::withoutAuditing(function () use ($workSchedule, $nextState): void {
                $workSchedule->update(['is_active' => $nextState]);
            });

            $workSchedule->refresh();

            $this->auditTrailService->record(
                action: 'work_schedule_status_toggled',
                auditableType: WorkSchedule::class,
                auditableId: $workSchedule->id,
                auditableLabel: $workSchedule->auditLabel(),
                summary: $nextState
                    ? "Template jadwal \"{$workSchedule->name}\" diaktifkan."
                    : "Template jadwal \"{$workSchedule->name}\" dinonaktifkan.",
                before: $before,
                after: ['is_active' => $workSchedule->is_active],
            );

            return $workSchedule;
        });
    }

    public function delete(WorkSchedule $workSchedule): void
    {
        if ($workSchedule->is_default) {
            throw ValidationException::withMessages([
                'template' => 'Template jadwal default global tidak dapat dihapus. Pindahkan status default ke template lain terlebih dahulu.',
            ]);
        }

        $assignedCount = $workSchedule->memberSchedules()->count();
        if ($assignedCount > 0) {
            throw ValidationException::withMessages([
                'template' => "Template jadwal tidak dapat dihapus karena masih digunakan oleh {$assignedCount} penugasan jadwal pegawai.",
            ]);
        }

        DB::transaction(function () use ($workSchedule): void {
            $snapshot = $workSchedule->only(['name', 'code', 'unit_id', 'policy_id', 'is_default', 'is_active']);
            $label = $workSchedule->auditLabel();
            $id = $workSchedule->id;

            WorkSchedule::withoutAuditing(function () use ($workSchedule): void {
                $workSchedule->delete();
            });

            $this->auditTrailService->record(
                action: 'work_schedule_deleted',
                auditableType: WorkSchedule::class,
                auditableId: $id,
                auditableLabel: $label,
                summary: "Template jadwal mingguan \"{$snapshot['name']}\" ({$snapshot['code']}) dihapus.",
                before: $snapshot,
            );
        });
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function defaultWeeklyDaysTemplate(): array
    {
        $regularDay = [
            'is_working_day' => true,
            'mode' => WorkSchedule::MODE_FIXED,
            'start_time' => '08:00',
            'end_time' => '16:30',
            'break_minutes' => 60,
            'crosses_midnight' => false,
            'shift_code' => null,
            'earliest_check_in' => null,
            'latest_check_in' => null,
            'required_daily_minutes' => 450,
            'late_tolerance_minutes' => null,
        ];

        $shortFriday = [
            'is_working_day' => true,
            'mode' => WorkSchedule::MODE_FIXED,
            'start_time' => '08:00',
            'end_time' => '15:00',
            'break_minutes' => 90,
            'crosses_midnight' => false,
            'shift_code' => null,
            'earliest_check_in' => null,
            'latest_check_in' => null,
            'required_daily_minutes' => 330,
            'late_tolerance_minutes' => null,
        ];

        $offDay = [
            'is_working_day' => false,
            'mode' => WorkSchedule::MODE_OFF,
            'start_time' => null,
            'end_time' => null,
            'break_minutes' => 0,
            'crosses_midnight' => false,
            'shift_code' => null,
            'earliest_check_in' => null,
            'latest_check_in' => null,
            'required_daily_minutes' => 0,
            'late_tolerance_minutes' => null,
        ];

        return [
            '1' => $regularDay,
            '2' => $regularDay,
            '3' => $regularDay,
            '4' => $regularDay,
            '5' => $shortFriday,
            '6' => $offDay,
            '7' => $offDay,
        ];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rawDays
     * @return array<int|string, array<string, mixed>>
     */
    public function normalizeWeeklyDays(array $rawDays): array
    {
        $normalized = [];

        for ($day = 1; $day <= 7; $day++) {
            $key = (string) $day;
            $config = $rawDays[$day] ?? $rawDays[$key] ?? [];
            $mode = is_string($config['mode'] ?? null) && in_array($config['mode'], WorkSchedule::MODES, true)
                ? $config['mode']
                : WorkSchedule::MODE_OFF;

            if ($mode === WorkSchedule::MODE_OFF) {
                $normalized[$key] = [
                    'is_working_day' => false,
                    'mode' => WorkSchedule::MODE_OFF,
                    'start_time' => null,
                    'end_time' => null,
                    'break_minutes' => 0,
                    'crosses_midnight' => false,
                    'shift_code' => null,
                    'earliest_check_in' => null,
                    'latest_check_in' => null,
                    'required_daily_minutes' => 0,
                    'late_tolerance_minutes' => null,
                ];

                continue;
            }

            $lateTolerance = is_numeric($config['late_tolerance_minutes'] ?? null)
                ? max(0, (int) $config['late_tolerance_minutes'])
                : null;

            if ($mode === WorkSchedule::MODE_FLEXI) {
                $earliest = $this->normalizeTime($config['earliest_check_in'] ?? null) ?? '07:00';
                $latest = $this->normalizeTime($config['latest_check_in'] ?? null) ?? '10:00';
                $required = is_numeric($config['required_daily_minutes'] ?? null)
                    ? max(60, (int) $config['required_daily_minutes'])
                    : 480;

                $normalized[$key] = [
                    'is_working_day' => true,
                    'mode' => WorkSchedule::MODE_FLEXI,
                    'start_time' => null,
                    'end_time' => null,
                    'break_minutes' => 0,
                    'crosses_midnight' => false,
                    'shift_code' => null,
                    'earliest_check_in' => $earliest,
                    'latest_check_in' => $latest,
                    'required_daily_minutes' => $required,
                    'late_tolerance_minutes' => $lateTolerance,
                ];

                continue;
            }

            $startTime = $this->normalizeTime($config['start_time'] ?? null);
            $endTime = $this->normalizeTime($config['end_time'] ?? null);
            $breakMinutes = is_numeric($config['break_minutes'] ?? null)
                ? max(0, (int) $config['break_minutes'])
                : 0;
            $crossesMidnight = (bool) ($config['crosses_midnight'] ?? false);
            $shiftCode = $mode === WorkSchedule::MODE_SHIFT && is_string($config['shift_code'] ?? null) && trim($config['shift_code']) !== ''
                ? strtoupper(trim($config['shift_code']))
                : null;

            $requiredMinutes = null;
            if ($startTime !== null && $endTime !== null) {
                $requiredMinutes = $this->computeDurationMinutes($startTime, $endTime, $crossesMidnight, $breakMinutes);
            }

            $normalized[$key] = [
                'is_working_day' => true,
                'mode' => $mode,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'break_minutes' => $breakMinutes,
                'crosses_midnight' => $crossesMidnight,
                'shift_code' => $shiftCode,
                'earliest_check_in' => null,
                'latest_check_in' => null,
                'required_daily_minutes' => $requiredMinutes,
                'late_tolerance_minutes' => $lateTolerance,
            ];
        }

        return $normalized;
    }

    /**
     * @return array<int, array{code: string, name: string, start_time: string, end_time: string, crosses_midnight: bool}>
     */
    private function extractPolicyShifts(AttendancePolicy $policy): array
    {
        $rawShifts = is_array($policy->rules_json['shifts'] ?? null) ? $policy->rules_json['shifts'] : [];
        $shifts = [];

        foreach ($rawShifts as $shift) {
            if (! is_array($shift)) {
                continue;
            }

            $code = is_string($shift['code'] ?? null) ? strtoupper(trim($shift['code'])) : '';
            if ($code === '') {
                continue;
            }

            $shifts[] = [
                'code' => $code,
                'name' => is_string($shift['name'] ?? null) && trim($shift['name']) !== ''
                    ? trim($shift['name'])
                    : $code,
                'start_time' => $this->normalizeTime($shift['start_time'] ?? null) ?? '08:00',
                'end_time' => $this->normalizeTime($shift['end_time'] ?? null) ?? '16:00',
                'crosses_midnight' => (bool) ($shift['crosses_midnight'] ?? false),
            ];
        }

        return $shifts;
    }

    private function normalizeTime(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if (preg_match('/^(\d{2}:\d{2})(?::\d{2})?$/', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function computeDurationMinutes(
        string $startTime,
        string $endTime,
        bool $crossesMidnight,
        int $breakMinutes,
    ): int {
        [$startHour, $startMinute] = array_map('intval', explode(':', $startTime));
        [$endHour, $endMinute] = array_map('intval', explode(':', $endTime));

        $startTotal = ($startHour * 60) + $startMinute;
        $endTotal = ($endHour * 60) + $endMinute;

        if ($crossesMidnight || $endTotal <= $startTotal) {
            $endTotal += 1440;
        }

        return max(0, ($endTotal - $startTotal) - $breakMinutes);
    }
}
