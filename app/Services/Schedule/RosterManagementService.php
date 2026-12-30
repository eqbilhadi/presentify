<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Data\Schedule\ResolvedDaySchedule;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\ScheduleOverride;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RosterManagementService
{
    /** @var array<int, array{short: string, label: string}> */
    private const DAY_META = [
        1 => ['short' => 'Sen', 'label' => 'Senin'],
        2 => ['short' => 'Sel', 'label' => 'Selasa'],
        3 => ['short' => 'Rab', 'label' => 'Rabu'],
        4 => ['short' => 'Kam', 'label' => 'Kamis'],
        5 => ['short' => 'Jum', 'label' => 'Jumat'],
        6 => ['short' => 'Sab', 'label' => 'Sabtu'],
        7 => ['short' => 'Min', 'label' => 'Minggu'],
    ];

    public function __construct(
        private readonly ScheduleScopeService $scheduleScopeService,
        private readonly ScheduleResolverService $scheduleResolverService,
        private readonly WorkScheduleService $workScheduleService,
        private readonly AuditTrailService $auditTrailService,
    ) {}

    public function normalizeWeekStart(?string $rawDate = null): CarbonImmutable
    {
        $timezone = AttendancePolicy::resolveTimezone();

        if ($rawDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($rawDate)) === 1) {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d', trim($rawDate), $timezone);
            if ($parsed instanceof CarbonImmutable && $parsed->toDateString() === trim($rawDate)) {
                return $parsed->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
            }
        }

        return CarbonImmutable::now($timezone)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
    }

    /**
     * Build weekly roster matrix payload (scoped active members x 7 days Mon-Sun).
     *
     * @return array<string, mixed>
     */
    public function getWeeklyMatrixData(
        User $actor,
        ?string $rawWeekStart = null,
        ?int $unitId = null,
        ?string $search = null,
    ): array {
        $timezone = AttendancePolicy::resolveTimezone();
        $todayString = CarbonImmutable::now($timezone)->toDateString();
        $weekStart = $this->normalizeWeekStart($rawWeekStart);
        $weekEnd = $weekStart->addDays(6);

        $scopeContext = $this->scheduleScopeService->resolveManagementScope($actor);

        $days = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $date = $weekStart->addDays($offset);
            $dayIso = $date->dayOfWeekIso;
            $meta = self::DAY_META[$dayIso];
            $dateString = $date->toDateString();

            $days[] = [
                'date' => $dateString,
                'day_of_week_iso' => $dayIso,
                'short_label' => $meta['short'],
                'label' => $meta['label'],
                'is_weekend' => $dayIso >= 6,
                'is_today' => $dateString === $todayString,
            ];
        }

        $unitOptionsQuery = Unit::query()
            ->where('is_active', true)
            ->orderBy('path')
            ->orderBy('name');

        if ($scopeContext['scope'] === ScheduleScopeService::SCOPE_UNIT) {
            $unitOptionsQuery->whereIn('id', $scopeContext['unit_ids']);
        } elseif ($scopeContext['scope'] === ScheduleScopeService::SCOPE_NONE) {
            $unitOptionsQuery->whereRaw('1 = 0');
        }

        $unitOptions = $unitOptionsQuery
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

        $membersQuery = Member::query()
            ->active()
            ->with(['unit:id,name,code']);

        $this->scheduleScopeService->scopeManageableMembers($membersQuery, $actor);

        if ($unitId !== null) {
            $membersQuery->where('unit_id', $unitId);
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%'.strtolower(trim($search)).'%';
            $membersQuery->where(static function ($query) use ($term): void {
                $query->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(nip, \'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(position, \'\')) LIKE ?', [$term]);
            });
        }

        $members = $membersQuery
            ->orderBy('name')
            ->get(['id', 'name', 'nip', 'position', 'unit_id', 'status', 'is_active']);

        $resolvedMatrix = $members->isEmpty()
            ? []
            : $this->scheduleResolverService->resolveForMembersInRange($members, $weekStart, $weekEnd);

        /** @var array<int, MemberSchedule> $activeMemberScheduleByMember */
        $activeMemberScheduleByMember = [];
        if ($members->isNotEmpty()) {
            $memberIds = $members->pluck('id')->all();
            $effectiveSchedules = MemberSchedule::query()
                ->with('workSchedule:id,name,code')
                ->whereIn('member_id', $memberIds)
                ->whereDate('effective_from', '<=', $weekEnd->toDateString())
                ->where(static function ($query) use ($weekStart): void {
                    $query->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $weekStart->toDateString());
                })
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->get();

            foreach ($effectiveSchedules as $schedule) {
                if (! isset($activeMemberScheduleByMember[$schedule->member_id])) {
                    $activeMemberScheduleByMember[$schedule->member_id] = $schedule;
                }
            }
        }

        $overrideCellsCount = 0;
        $holidayCellsCount = 0;
        $workingCellsCount = 0;
        $offCellsCount = 0;

        $rows = [];
        foreach ($members as $member) {
            $memberDays = [];
            $resolvedForMember = $resolvedMatrix[$member->id] ?? [];

            foreach ($days as $dayInfo) {
                $dateKey = $dayInfo['date'];
                $resolved = $resolvedForMember[$dateKey] ?? null;

                if ($resolved instanceof ResolvedDaySchedule) {
                    if ($resolved->source === ResolvedDaySchedule::SOURCE_OVERRIDE) {
                        $overrideCellsCount++;
                    }
                    if ($resolved->isHoliday) {
                        $holidayCellsCount++;
                    } elseif ($resolved->isWorkingDay) {
                        $workingCellsCount++;
                    } else {
                        $offCellsCount++;
                    }

                    $memberDays[$dateKey] = $resolved->toArray();
                }
            }

            $currentSchedule = $activeMemberScheduleByMember[$member->id] ?? null;

            $rows[] = [
                'member' => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'nip' => $member->nip,
                    'position' => $member->position,
                    'unit_id' => $member->unit_id,
                    'unit_name' => $member->unit instanceof Unit ? $member->unit->name : null,
                ],
                'current_member_schedule' => $currentSchedule instanceof MemberSchedule ? [
                    'id' => $currentSchedule->id,
                    'work_schedule_id' => $currentSchedule->work_schedule_id,
                    'work_schedule_name' => $currentSchedule->workSchedule instanceof WorkSchedule
                        ? $currentSchedule->workSchedule->name
                        : null,
                    'work_schedule_code' => $currentSchedule->workSchedule instanceof WorkSchedule
                        ? $currentSchedule->workSchedule->code
                        : null,
                    'has_custom_days' => $currentSchedule->custom_weekly_days_json !== null,
                    'custom_weekly_days_json' => $currentSchedule->custom_weekly_days_json !== null
                        ? $this->workScheduleService->normalizeWeeklyDays($currentSchedule->custom_weekly_days_json)
                        : null,
                    'effective_from' => $currentSchedule->effective_from->toDateString(),
                    'effective_to' => $currentSchedule->effective_to?->toDateString(),
                    'notes' => $currentSchedule->notes,
                ] : null,
                'days' => $memberDays,
            ];
        }

        $templateOptions = WorkSchedule::query()
            ->active()
            ->with('unit:id,name')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'unit_id', 'is_default', 'weekly_days_json'])
            ->map(function (WorkSchedule $template): array {
                return [
                    'id' => $template->id,
                    'name' => $template->name,
                    'code' => $template->code,
                    'unit_id' => $template->unit_id,
                    'unit_name' => $template->unit instanceof Unit ? $template->unit->name : null,
                    'is_default' => $template->is_default,
                    'weekly_days_json' => $this->workScheduleService->normalizeWeeklyDays($template->weekly_days_json),
                ];
            })
            ->values()
            ->all();

        $activePolicies = AttendancePolicy::query()
            ->active()
            ->orderByDesc('is_default')
            ->orderBy('priority')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'work_pattern', 'is_default', 'rules_json']);

        $policyOptions = [];
        /** @var array<string, array{code: string, name: string, start_time: string, end_time: string, crosses_midnight: bool, policy_id: int, policy_name: string}> $shiftMap */
        $shiftMap = [];

        foreach ($activePolicies as $policy) {
            $policyShifts = [];
            $rawShifts = is_array($policy->rules_json['shifts'] ?? null) ? $policy->rules_json['shifts'] : [];

            foreach ($rawShifts as $shift) {
                if (! is_array($shift) || ! is_string($shift['code'] ?? null)) {
                    continue;
                }

                $code = strtoupper(trim($shift['code']));
                if ($code === '') {
                    continue;
                }

                $shiftEntry = [
                    'code' => $code,
                    'name' => is_string($shift['name'] ?? null) && trim($shift['name']) !== ''
                        ? trim($shift['name'])
                        : $code,
                    'start_time' => $this->normalizeTime($shift['start_time'] ?? null) ?? '08:00',
                    'end_time' => $this->normalizeTime($shift['end_time'] ?? null) ?? '16:00',
                    'crosses_midnight' => (bool) ($shift['crosses_midnight'] ?? false),
                ];

                $policyShifts[] = $shiftEntry;

                if (! isset($shiftMap[$code])) {
                    $shiftMap[$code] = [
                        ...$shiftEntry,
                        'policy_id' => $policy->id,
                        'policy_name' => $policy->name,
                    ];
                }
            }

            $policyOptions[] = [
                'id' => $policy->id,
                'name' => $policy->name,
                'code' => $policy->code,
                'work_pattern' => $policy->work_pattern,
                'is_default' => $policy->is_default,
                'shifts' => $policyShifts,
            ];
        }

        return [
            'scope' => $scopeContext['scope'],
            'scope_label' => $scopeContext['scope_label'],
            'can_assign' => $actor->can('schedules.assign')
                && $scopeContext['scope'] !== ScheduleScopeService::SCOPE_NONE,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'previous_week_start' => $weekStart->subDays(7)->toDateString(),
            'next_week_start' => $weekStart->addDays(7)->toDateString(),
            'days' => $days,
            'rows' => $rows,
            'summary' => [
                'total_members' => $members->count(),
                'override_cells_count' => $overrideCellsCount,
                'holiday_cells_count' => $holidayCellsCount,
                'working_cells_count' => $workingCellsCount,
                'off_cells_count' => $offCellsCount,
            ],
            'unit_options' => $unitOptions,
            'template_options' => $templateOptions,
            'shift_options' => array_values($shiftMap),
            'policy_options' => $policyOptions,
            'default_weekly_days' => $this->workScheduleService->defaultWeeklyDaysTemplate(),
        ];
    }

    /**
     * Build read-only personal weekly schedule payload for the authenticated member.
     *
     * @return array<string, mixed>
     */
    public function getPersonalWeeklySchedule(
        User $actor,
        ?string $rawWeekStart = null,
    ): array {
        $timezone = AttendancePolicy::resolveTimezone();
        $todayString = CarbonImmutable::now($timezone)->toDateString();
        $weekStart = $this->normalizeWeekStart($rawWeekStart);
        $weekEnd = $weekStart->addDays(6);

        $member = Member::findActiveForUser($actor);

        if (! $member instanceof Member) {
            return [
                'member' => null,
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekEnd->toDateString(),
                'previous_week_start' => $weekStart->subDays(7)->toDateString(),
                'next_week_start' => $weekStart->addDays(7)->toDateString(),
                'timezone' => $timezone,
                'current_member_schedule' => null,
                'days' => [],
                'summary' => null,
            ];
        }

        $member->loadMissing(['unit:id,name,code']);

        $resolvedMatrix = $this->scheduleResolverService->resolveForMembersInRange(
            collect([$member]),
            $weekStart,
            $weekEnd,
        );
        $memberResolved = $resolvedMatrix[$member->id] ?? [];

        $currentSchedule = MemberSchedule::query()
            ->with('workSchedule:id,name,code')
            ->where('member_id', $member->id)
            ->whereDate('effective_from', '<=', $weekEnd->toDateString())
            ->where(static function ($query) use ($weekStart): void {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $weekStart->toDateString());
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        $days = [];
        $workingDaysCount = 0;
        $offDaysCount = 0;
        $holidayDaysCount = 0;
        $overrideDaysCount = 0;
        $totalRequiredMinutes = 0;

        for ($offset = 0; $offset < 7; $offset++) {
            $date = $weekStart->addDays($offset);
            $dayIso = $date->dayOfWeekIso;
            $meta = self::DAY_META[$dayIso];
            $dateString = $date->toDateString();
            $resolved = $memberResolved[$dateString] ?? null;

            if (! $resolved instanceof ResolvedDaySchedule) {
                continue;
            }

            if ($resolved->source === ResolvedDaySchedule::SOURCE_OVERRIDE) {
                $overrideDaysCount++;
            }
            if ($resolved->isHoliday) {
                $holidayDaysCount++;
            } elseif ($resolved->isWorkingDay) {
                $workingDaysCount++;
                $totalRequiredMinutes += max(0, $resolved->requiredDailyMinutes ?? 0);
            } else {
                $offDaysCount++;
            }

            $days[] = [
                ...$resolved->toArray(),
                'short_label' => $meta['short'],
                'label' => $meta['label'],
                'is_weekend' => $dayIso >= 6,
                'is_today' => $dateString === $todayString,
            ];
        }

        return [
            'member' => [
                'id' => $member->id,
                'name' => $member->name,
                'nip' => $member->nip,
                'position' => $member->position,
                'unit_name' => $member->unit instanceof Unit ? $member->unit->name : null,
            ],
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'previous_week_start' => $weekStart->subDays(7)->toDateString(),
            'next_week_start' => $weekStart->addDays(7)->toDateString(),
            'timezone' => $timezone,
            'current_member_schedule' => $currentSchedule instanceof MemberSchedule ? [
                'work_schedule_name' => $currentSchedule->workSchedule instanceof WorkSchedule
                    ? $currentSchedule->workSchedule->name
                    : null,
                'work_schedule_code' => $currentSchedule->workSchedule instanceof WorkSchedule
                    ? $currentSchedule->workSchedule->code
                    : null,
                'has_custom_days' => $currentSchedule->custom_weekly_days_json !== null,
                'effective_from' => $currentSchedule->effective_from->toDateString(),
                'effective_to' => $currentSchedule->effective_to?->toDateString(),
            ] : null,
            'days' => $days,
            'summary' => [
                'working_days_count' => $workingDaysCount,
                'off_days_count' => $offDaysCount,
                'holiday_days_count' => $holidayDaysCount,
                'override_days_count' => $overrideDaysCount,
                'total_required_minutes' => $totalRequiredMinutes,
            ],
        ];
    }

    /**
     * Assign a weekly schedule (template or custom 7-day map) to a member,
     * auto-closing any prior open-ended schedule inside a transaction.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     */
    public function assignMemberWeeklySchedule(User $actor, Member $member, array $data): MemberSchedule
    {
        $this->scheduleScopeService->assertCanManageMember($actor, $member);

        $actorMember = Member::findActiveForUser($actor);

        return DB::transaction(function () use ($member, $data, $actorMember): MemberSchedule {
            $schedule = $this->persistMemberWeeklySchedule($member, $data, $actorMember?->id);

            $this->auditTrailService->record(
                action: 'member_schedule_assigned',
                auditableType: MemberSchedule::class,
                auditableId: $schedule->id,
                auditableLabel: $schedule->auditLabel(),
                summary: "Jadwal mingguan pegawai \"{$member->name}\" mulai {$schedule->effective_from->toDateString()} ditetapkan.",
                after: [
                    'member_id' => $member->id,
                    'work_schedule_id' => $schedule->work_schedule_id,
                    'has_custom_days' => $schedule->custom_weekly_days_json !== null,
                    'effective_from' => $schedule->effective_from->toDateString(),
                    'effective_to' => $schedule->effective_to?->toDateString(),
                ],
            );

            return $schedule;
        });
    }

    /**
     * Cancel/delete a member's individual weekly schedule assignment.
     * If it was open-ended and immediately followed a prior schedule closed on effective_from - 1 day,
     * re-opens the prior schedule so no unintended gap is left behind.
     *
     * @throws AuthorizationException
     */
    public function deleteMemberWeeklySchedule(User $actor, MemberSchedule $memberSchedule): void
    {
        $member = Member::query()->find($memberSchedule->member_id);
        if (! $member instanceof Member) {
            throw new AuthorizationException('Pegawai pemilik jadwal mingguan tidak ditemukan.');
        }

        $this->scheduleScopeService->assertCanManageMember($actor, $member);

        DB::transaction(function () use ($memberSchedule, $member): void {
            $snapshot = [
                'member_id' => $memberSchedule->member_id,
                'work_schedule_id' => $memberSchedule->work_schedule_id,
                'effective_from' => $memberSchedule->effective_from->toDateString(),
                'effective_to' => $memberSchedule->effective_to?->toDateString(),
            ];
            $id = $memberSchedule->id;
            $label = $memberSchedule->auditLabel();
            $wasOpenEnded = $memberSchedule->effective_to === null;
            $previousDayString = CarbonImmutable::instance($memberSchedule->effective_from)->subDay()->toDateString();

            MemberSchedule::withoutAuditing(function () use ($memberSchedule): void {
                $memberSchedule->delete();
            });

            $restoredPreviousId = null;
            if ($wasOpenEnded) {
                $previousClosed = MemberSchedule::query()
                    ->where('member_id', $member->id)
                    ->whereDate('effective_to', $previousDayString)
                    ->orderByDesc('effective_from')
                    ->first();

                if ($previousClosed instanceof MemberSchedule) {
                    MemberSchedule::withoutAuditing(function () use ($previousClosed): void {
                        $previousClosed->update(['effective_to' => null]);
                    });
                    $restoredPreviousId = $previousClosed->id;
                }
            }

            $this->auditTrailService->record(
                action: 'member_schedule_deleted',
                auditableType: MemberSchedule::class,
                auditableId: $id,
                auditableLabel: $label,
                summary: "Penetapan jadwal mingguan untuk \"{$member->name}\" (mulai {$snapshot['effective_from']}) dibatalkan.",
                before: $snapshot,
                metadata: [
                    'restored_previous_schedule_id' => $restoredPreviousId,
                ],
            );
        });
    }

    /**
     * Upsert a date-specific roster override for a single member.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     */
    public function upsertDateOverride(User $actor, Member $member, array $data): ScheduleOverride
    {
        $this->scheduleScopeService->assertCanManageMember($actor, $member);

        $actorMember = Member::findActiveForUser($actor);

        return DB::transaction(function () use ($member, $data, $actorMember): ScheduleOverride {
            $override = $this->persistDateOverride($member, $data, $actorMember?->id);

            $this->auditTrailService->record(
                action: 'schedule_override_upserted',
                auditableType: ScheduleOverride::class,
                auditableId: $override->id,
                auditableLabel: $override->auditLabel(),
                summary: "Roster tanggal {$override->schedule_date->toDateString()} untuk \"{$member->name}\" diatur ({$override->override_type}).",
                after: [
                    'member_id' => $override->member_id,
                    'schedule_date' => $override->schedule_date->toDateString(),
                    'override_type' => $override->override_type,
                    'shift_code' => $override->shift_code,
                    'start_time' => $override->start_time,
                    'end_time' => $override->end_time,
                    'crosses_midnight' => $override->crosses_midnight,
                    'reason' => $override->reason,
                ],
            );

            return $override;
        });
    }

    /**
     * Delete a date-specific roster override (reset cell back to inherited schedule).
     *
     * @throws AuthorizationException
     */
    public function deleteDateOverride(User $actor, ScheduleOverride $override): void
    {
        $member = Member::query()->find($override->member_id);
        if (! $member instanceof Member) {
            throw new AuthorizationException('Pegawai pemilik roster tidak ditemukan.');
        }

        $this->scheduleScopeService->assertCanManageMember($actor, $member);

        DB::transaction(function () use ($override, $member): void {
            $snapshot = [
                'member_id' => $override->member_id,
                'schedule_date' => $override->schedule_date->toDateString(),
                'override_type' => $override->override_type,
                'shift_code' => $override->shift_code,
            ];
            $id = $override->id;
            $label = $override->auditLabel();

            ScheduleOverride::withoutAuditing(function () use ($override): void {
                $override->delete();
            });

            $this->auditTrailService->record(
                action: 'schedule_override_deleted',
                auditableType: ScheduleOverride::class,
                auditableId: $id,
                auditableLabel: $label,
                summary: "Roster tanggal {$snapshot['schedule_date']} untuk \"{$member->name}\" dihapus (kembali ke jadwal bawaan).",
                before: $snapshot,
            );
        });
    }

    /**
     * Bulk assign either a weekly template or date overrides to multiple members in a single atomic transaction.
     *
     * @param  array<string, mixed>  $data
     * @return array{mode: string, affected_members: int, records_written: int}
     *
     * @throws AuthorizationException
     */
    public function bulkAssign(User $actor, array $data): array
    {
        /** @var array<int, int|string> $rawMemberIds */
        $rawMemberIds = is_array($data['member_ids'] ?? null) ? $data['member_ids'] : [];
        $memberIds = array_values(array_unique(array_map(static fn (int|string $id): int => (int) $id, $rawMemberIds)));

        $members = Member::query()
            ->active()
            ->whereIn('id', $memberIds)
            ->get()
            ->keyBy('id');

        if ($members->count() !== count($memberIds)) {
            throw ValidationException::withMessages([
                'member_ids' => 'Sebagian pegawai yang dipilih tidak ditemukan atau tidak aktif.',
            ]);
        }

        // Strict pre-check: reject entire bulk request if any member is outside verifier's unit scope.
        foreach ($memberIds as $memberId) {
            /** @var Member $targetMember */
            $targetMember = $members->get($memberId);
            $this->scheduleScopeService->assertCanManageMember($actor, $targetMember);
        }

        $mode = (string) ($data['mode'] ?? 'weekly_template');
        $actorMember = Member::findActiveForUser($actor);

        return DB::transaction(function () use ($mode, $memberIds, $members, $data, $actorMember): array {
            $recordsWritten = 0;

            if ($mode === 'clear_override') {
                $dates = $this->extractBulkDates($data);

                if ($dates !== []) {
                    $overridesToDelete = ScheduleOverride::query()
                        ->whereIn('member_id', $memberIds)
                        ->where(static function ($query) use ($dates): void {
                            foreach ($dates as $dateString) {
                                $query->orWhereDate('schedule_date', $dateString);
                            }
                        })
                        ->get();

                    $recordsWritten = $overridesToDelete->count();

                    if ($recordsWritten > 0) {
                        ScheduleOverride::withoutAuditing(function () use ($overridesToDelete): void {
                            ScheduleOverride::query()
                                ->whereIn('id', $overridesToDelete->pluck('id')->all())
                                ->delete();
                        });
                    }
                }

                $this->auditTrailService->record(
                    action: 'schedule_bulk_cleared',
                    auditableType: ScheduleOverride::class,
                    auditableLabel: 'Pembatalan Massal Roster Tanggal',
                    summary: "{$recordsWritten} entri roster tanggal dibatalkan untuk ".count($memberIds).' pegawai.',
                    metadata: [
                        'mode' => $mode,
                        'member_ids' => $memberIds,
                        'dates' => $dates,
                        'affected_members' => count($memberIds),
                        'records_deleted' => $recordsWritten,
                    ],
                );

                return [
                    'mode' => $mode,
                    'affected_members' => count($memberIds),
                    'records_written' => $recordsWritten,
                ];
            }

            if ($mode === 'date_override') {
                $dates = $this->extractBulkDates($data);

                foreach ($memberIds as $memberId) {
                    /** @var Member $targetMember */
                    $targetMember = $members->get($memberId);

                    foreach ($dates as $dateString) {
                        $this->persistDateOverride($targetMember, [
                            ...$data,
                            'schedule_date' => $dateString,
                        ], $actorMember?->id);
                        $recordsWritten++;
                    }
                }
            } else {
                foreach ($memberIds as $memberId) {
                    /** @var Member $targetMember */
                    $targetMember = $members->get($memberId);
                    $this->persistMemberWeeklySchedule($targetMember, $data, $actorMember?->id);
                    $recordsWritten++;
                }
            }

            $this->auditTrailService->record(
                action: 'schedule_bulk_assigned',
                auditableType: $mode === 'date_override' ? ScheduleOverride::class : MemberSchedule::class,
                auditableLabel: "Penetapan Massal Jadwal ({$mode})",
                summary: "Penetapan massal jadwal ({$mode}) diterapkan ke ".count($memberIds)." pegawai ({$recordsWritten} entri).",
                metadata: [
                    'mode' => $mode,
                    'member_ids' => $memberIds,
                    'affected_members' => count($memberIds),
                    'records_written' => $recordsWritten,
                ],
            );

            return [
                'mode' => $mode,
                'affected_members' => count($memberIds),
                'records_written' => $recordsWritten,
            ];
        });
    }

    /**
     * Copy all schedule overrides from the previous week (targetWeekStart - 7 days) into targetWeekStart.
     *
     * @return array{source_week_start: string, target_week_start: string, copied: int, skipped: int}
     *
     * @throws AuthorizationException
     */
    public function copyPreviousWeek(
        User $actor,
        string $rawTargetWeekStart,
        ?int $unitId = null,
        bool $overwriteExisting = false,
    ): array {
        if (! $actor->can('schedules.assign')) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk menyalin roster mingguan.');
        }

        if ($unitId !== null && ! $this->scheduleScopeService->canManageUnit($actor, $unitId)) {
            throw new AuthorizationException('Anda tidak memiliki wewenang menyalin roster untuk unit kerja di luar cakupan Anda.');
        }

        $targetWeekStart = $this->normalizeWeekStart($rawTargetWeekStart);
        $sourceWeekStart = $targetWeekStart->subDays(7);
        $sourceWeekEnd = $sourceWeekStart->addDays(6);

        $membersQuery = Member::query()->active();
        $this->scheduleScopeService->scopeManageableMembers($membersQuery, $actor);

        if ($unitId !== null) {
            $membersQuery->where('unit_id', $unitId);
        }

        /** @var array<int, int> $scopedMemberIds */
        $scopedMemberIds = $membersQuery->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        if ($scopedMemberIds === []) {
            return [
                'source_week_start' => $sourceWeekStart->toDateString(),
                'target_week_start' => $targetWeekStart->toDateString(),
                'copied' => 0,
                'skipped' => 0,
            ];
        }

        $sourceOverrides = ScheduleOverride::query()
            ->whereIn('member_id', $scopedMemberIds)
            ->whereDate('schedule_date', '>=', $sourceWeekStart->toDateString())
            ->whereDate('schedule_date', '<=', $sourceWeekEnd->toDateString())
            ->orderBy('member_id')
            ->orderBy('schedule_date')
            ->get();

        if ($sourceOverrides->isEmpty()) {
            return [
                'source_week_start' => $sourceWeekStart->toDateString(),
                'target_week_start' => $targetWeekStart->toDateString(),
                'copied' => 0,
                'skipped' => 0,
            ];
        }

        $targetWeekEnd = $targetWeekStart->addDays(6);
        $existingTargetKeys = ScheduleOverride::query()
            ->whereIn('member_id', $scopedMemberIds)
            ->whereDate('schedule_date', '>=', $targetWeekStart->toDateString())
            ->whereDate('schedule_date', '<=', $targetWeekEnd->toDateString())
            ->get(['member_id', 'schedule_date'])
            ->mapWithKeys(static fn (ScheduleOverride $row): array => [
                "{$row->member_id}:{$row->schedule_date->toDateString()}" => true,
            ])
            ->all();

        $actorMember = Member::findActiveForUser($actor);

        return DB::transaction(function () use (
            $sourceOverrides,
            $existingTargetKeys,
            $overwriteExisting,
            $actorMember,
            $sourceWeekStart,
            $targetWeekStart,
            $unitId,
        ): array {
            $copied = 0;
            $skipped = 0;

            foreach ($sourceOverrides as $source) {
                $targetDate = CarbonImmutable::instance($source->schedule_date)->addDays(7)->toDateString();
                $key = "{$source->member_id}:{$targetDate}";

                if (isset($existingTargetKeys[$key]) && ! $overwriteExisting) {
                    $skipped++;

                    continue;
                }

                ScheduleOverride::withoutAuditing(function () use ($source, $targetDate, $actorMember): void {
                    $existing = ScheduleOverride::query()
                        ->where('member_id', $source->member_id)
                        ->whereDate('schedule_date', $targetDate)
                        ->first();

                    $attributes = [
                        'override_type' => $source->override_type,
                        'shift_code' => $source->shift_code,
                        'start_time' => $source->start_time,
                        'end_time' => $source->end_time,
                        'break_minutes' => $source->break_minutes,
                        'crosses_midnight' => $source->crosses_midnight,
                        'policy_id' => $source->policy_id,
                        'reason' => $source->reason,
                        'assigned_by_member_id' => $actorMember?->id,
                    ];

                    if ($existing instanceof ScheduleOverride) {
                        $existing->update($attributes);
                    } else {
                        ScheduleOverride::query()->create([
                            'member_id' => $source->member_id,
                            'schedule_date' => $targetDate,
                            ...$attributes,
                        ]);
                    }
                });

                $copied++;
            }

            if ($copied > 0) {
                $this->auditTrailService->record(
                    action: 'schedule_week_copied',
                    auditableType: ScheduleOverride::class,
                    auditableLabel: "Salin Roster {$sourceWeekStart->toDateString()} ke {$targetWeekStart->toDateString()}",
                    summary: "{$copied} entri roster disalin dari minggu {$sourceWeekStart->toDateString()} ke {$targetWeekStart->toDateString()} ({$skipped} dilewati).",
                    metadata: [
                        'source_week_start' => $sourceWeekStart->toDateString(),
                        'target_week_start' => $targetWeekStart->toDateString(),
                        'unit_id' => $unitId,
                        'overwrite_existing' => $overwriteExisting,
                        'copied' => $copied,
                        'skipped' => $skipped,
                    ],
                );
            }

            return [
                'source_week_start' => $sourceWeekStart->toDateString(),
                'target_week_start' => $targetWeekStart->toDateString(),
                'copied' => $copied,
                'skipped' => $skipped,
            ];
        });
    }

    /**
     * Export the visible scoped weekly roster matrix as a round-trip importable UTF-8 CSV.
     */
    public function exportWeeklyCsv(
        User $actor,
        ?string $rawWeekStart = null,
        ?int $unitId = null,
        ?string $search = null,
        bool $templateOnly = false,
    ): StreamedResponse {
        $weekStart = $this->normalizeWeekStart($rawWeekStart);
        $filename = $templateOnly
            ? 'template-impor-roster.csv'
            : "roster-mingguan-{$weekStart->toDateString()}.csv";

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        if ($templateOnly) {
            return response()->stream(static function () use ($weekStart): void {
                $handle = fopen('php://output', 'w');
                if ($handle === false) {
                    return;
                }

                fwrite($handle, "\xEF\xBB\xBF");
                fputcsv($handle, [
                    'nip',
                    'schedule_date',
                    'override_type',
                    'shift_code',
                    'start_time',
                    'end_time',
                    'break_minutes',
                    'crosses_midnight',
                    'reason',
                ]);
                fputcsv($handle, [
                    'NIP-CONTOH-01',
                    $weekStart->toDateString(),
                    'working',
                    '',
                    '08:00',
                    '16:30',
                    '60',
                    '0',
                    'Contoh jadwal kerja reguler',
                ]);
                fputcsv($handle, [
                    'NIP-CONTOH-01',
                    $weekStart->addDay()->toDateString(),
                    'shift',
                    'MALAM',
                    '21:00',
                    '07:00',
                    '60',
                    '1',
                    'Contoh shift malam lintas hari',
                ]);
                fputcsv($handle, [
                    'NIP-CONTOH-01',
                    $weekStart->addDays(2)->toDateString(),
                    'off',
                    '',
                    '',
                    '',
                    '0',
                    '0',
                    'Contoh libur pengganti',
                ]);

                fclose($handle);
            }, 200, $headers);
        }

        $matrix = $this->getWeeklyMatrixData($actor, $rawWeekStart, $unitId, $search);
        /** @var array<int, array<string, mixed>> $days */
        $days = $matrix['days'];
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $matrix['rows'];

        return response()->stream(static function () use ($days, $rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [
                'nip',
                'member_name',
                'unit_name',
                'schedule_date',
                'override_type',
                'shift_code',
                'start_time',
                'end_time',
                'break_minutes',
                'crosses_midnight',
                'reason',
                'source',
            ]);

            foreach ($rows as $row) {
                /** @var array<string, mixed> $member */
                $member = $row['member'];
                /** @var array<string, array<string, mixed>> $memberDays */
                $memberDays = $row['days'];

                foreach ($days as $dayInfo) {
                    $dateKey = (string) $dayInfo['date'];
                    $cell = $memberDays[$dateKey] ?? null;
                    if (! is_array($cell)) {
                        continue;
                    }

                    $isWorking = (bool) ($cell['is_working_day'] ?? false);
                    $pattern = (string) ($cell['work_pattern'] ?? WorkSchedule::MODE_OFF);
                    $overrideType = ! $isWorking
                        ? ScheduleOverride::TYPE_OFF
                        : ($pattern === WorkSchedule::MODE_SHIFT ? ScheduleOverride::TYPE_SHIFT : ScheduleOverride::TYPE_WORKING);

                    fputcsv($handle, [
                        (string) ($member['nip'] ?? ''),
                        (string) ($member['name'] ?? ''),
                        (string) ($member['unit_name'] ?? ''),
                        $dateKey,
                        $overrideType,
                        (string) ($cell['shift_code'] ?? ''),
                        (string) ($cell['start_time'] ?? ''),
                        (string) ($cell['end_time'] ?? ''),
                        (string) ($cell['break_minutes'] ?? 0),
                        (bool) ($cell['crosses_midnight'] ?? false) ? '1' : '0',
                        (string) ($cell['override_reason'] ?? ($cell['holiday_name'] ?? '')),
                        (string) ($cell['source'] ?? ''),
                    ]);
                }
            }

            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Validate and atomically import weekly roster overrides from CSV.
     * Any validation or verifier-scope error aborts the entire import so zero partial rows are committed.
     *
     * @return array{
     *     imported: int,
     *     skipped: int,
     *     errors: array<int, array{row: int, message: string}>,
     * }
     *
     * @throws AuthorizationException
     */
    public function importWeeklyCsv(User $actor, UploadedFile|string $csvInput): array
    {
        if (! $actor->can('schedules.assign')) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mengimpor roster CSV.');
        }

        $rawContent = $csvInput instanceof UploadedFile
            ? (string) file_get_contents((string) $csvInput->getRealPath())
            : $csvInput;

        // Strip UTF-8 BOM if present.
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent) ?? $rawContent;
        $lines = preg_split('/\r\n|\n|\r/', trim($content));

        if (! is_array($lines) || count($lines) < 2) {
            return [
                'imported' => 0,
                'skipped' => 0,
                'errors' => [
                    ['row' => 1, 'message' => 'Berkas CSV kosong atau hanya berisi baris header tanpa data.'],
                ],
            ];
        }

        $headerLine = $lines[0];
        $delimiter = substr_count($headerLine, ';') > substr_count($headerLine, ',') ? ';' : ',';
        $rawHeaders = str_getcsv($headerLine, $delimiter);

        /** @var array<string, int> $headerIndex */
        $headerIndex = [];
        foreach ($rawHeaders as $idx => $colName) {
            $normalized = strtolower(trim((string) $colName));
            if ($normalized !== '') {
                $headerIndex[$normalized] = $idx;
            }
        }

        $hasIdentifier = isset($headerIndex['nip']) || isset($headerIndex['member_id']);
        if (! $hasIdentifier || ! isset($headerIndex['schedule_date']) || ! isset($headerIndex['override_type'])) {
            return [
                'imported' => 0,
                'skipped' => 0,
                'errors' => [
                    [
                        'row' => 1,
                        'message' => 'Header CSV wajib memuat kolom nip (atau member_id), schedule_date, dan override_type.',
                    ],
                ],
            ];
        }

        // Preload active members for fast lookup without per-row queries.
        $activeMembers = Member::query()->active()->get();
        /** @var array<string, Member> $membersByNip */
        $membersByNip = [];
        /** @var array<int, Member> $membersById */
        $membersById = [];

        foreach ($activeMembers as $member) {
            $membersById[$member->id] = $member;
            if (is_string($member->nip) && trim($member->nip) !== '') {
                $membersByNip[strtolower(trim($member->nip))] = $member;
            }
        }

        /** @var array<int, array{row: int, message: string}> $errors */
        $errors = [];
        /** @var array<int, array{member: Member, payload: array<string, mixed>}> $validatedEntries */
        $validatedEntries = [];
        $skipped = 0;

        $totalLines = count($lines);
        for ($i = 1; $i < $totalLines; $i++) {
            $lineNumber = $i + 1;
            $line = trim($lines[$i]);

            if ($line === '') {
                $skipped++;

                continue;
            }

            $cols = str_getcsv($line, $delimiter);
            $getCol = static function (string $name) use ($headerIndex, $cols): string {
                if (! isset($headerIndex[$name])) {
                    return '';
                }

                return trim((string) ($cols[$headerIndex[$name]] ?? ''));
            };

            $nip = $getCol('nip');
            $memberIdRaw = $getCol('member_id');
            $dateRaw = $getCol('schedule_date');
            $overrideType = strtolower($getCol('override_type'));

            if ($overrideType === '') {
                $skipped++;

                continue;
            }

            $member = null;
            if ($nip !== '') {
                $member = $membersByNip[strtolower($nip)] ?? null;
            } elseif ($memberIdRaw !== '' && is_numeric($memberIdRaw)) {
                $member = $membersById[(int) $memberIdRaw] ?? null;
            }

            if (! $member instanceof Member) {
                $identifier = $nip !== '' ? "NIP \"{$nip}\"" : "member_id \"{$memberIdRaw}\"";
                $errors[] = [
                    'row' => $lineNumber,
                    'message' => "Pegawai aktif dengan {$identifier} tidak ditemukan.",
                ];

                continue;
            }

            if (! $this->scheduleScopeService->canManageMember($actor, $member)) {
                $errors[] = [
                    'row' => $lineNumber,
                    'message' => "Pegawai \"{$member->name}\" berada di luar cakupan unit wewenang Anda.",
                ];

                continue;
            }

            $parsedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw) === 1
                ? CarbonImmutable::createFromFormat('Y-m-d', $dateRaw)
                : false;

            if (! $parsedDate instanceof CarbonImmutable || $parsedDate->toDateString() !== $dateRaw) {
                $errors[] = [
                    'row' => $lineNumber,
                    'message' => "Format tanggal \"{$dateRaw}\" tidak valid (wajib YYYY-MM-DD).",
                ];

                continue;
            }

            if (! in_array($overrideType, ScheduleOverride::TYPES, true)) {
                $errors[] = [
                    'row' => $lineNumber,
                    'message' => "Nilai override_type \"{$overrideType}\" tidak valid (gunakan: working, shift, atau off).",
                ];

                continue;
            }

            $shiftCodeRaw = strtoupper($getCol('shift_code'));
            $startRaw = $getCol('start_time');
            $endRaw = $getCol('end_time');
            $breakRaw = $getCol('break_minutes');
            $crossesRaw = strtolower($getCol('crosses_midnight'));
            $reasonRaw = $getCol('reason');

            $startTime = $startRaw !== '' ? $this->normalizeTime($startRaw) : null;
            $endTime = $endRaw !== '' ? $this->normalizeTime($endRaw) : null;

            if ($startRaw !== '' && $startTime === null) {
                $errors[] = [
                    'row' => $lineNumber,
                    'message' => "Format start_time \"{$startRaw}\" tidak valid (gunakan HH:MM).",
                ];

                continue;
            }

            if ($endRaw !== '' && $endTime === null) {
                $errors[] = [
                    'row' => $lineNumber,
                    'message' => "Format end_time \"{$endRaw}\" tidak valid (gunakan HH:MM).",
                ];

                continue;
            }

            $breakMinutes = 0;
            if ($breakRaw !== '') {
                if (! is_numeric($breakRaw) || (int) $breakRaw < 0 || (int) $breakRaw > 360) {
                    $errors[] = [
                        'row' => $lineNumber,
                        'message' => "Nilai break_minutes \"{$breakRaw}\" harus angka antara 0 sampai 360.",
                    ];

                    continue;
                }
                $breakMinutes = (int) $breakRaw;
            }

            $crossesMidnight = in_array($crossesRaw, ['1', 'true', 'yes', 'ya'], true);

            if ($overrideType === ScheduleOverride::TYPE_WORKING) {
                if ($startTime === null || $endTime === null) {
                    $errors[] = [
                        'row' => $lineNumber,
                        'message' => 'Baris bertipe working wajib mengisi start_time dan end_time.',
                    ];

                    continue;
                }
                if (! $crossesMidnight && $endTime <= $startTime) {
                    $errors[] = [
                        'row' => $lineNumber,
                        'message' => 'Jam pulang harus lebih akhir dari jam masuk, atau isi crosses_midnight = 1.',
                    ];

                    continue;
                }
            } elseif ($overrideType === ScheduleOverride::TYPE_SHIFT) {
                if ($shiftCodeRaw === '' && ($startTime === null || $endTime === null)) {
                    $errors[] = [
                        'row' => $lineNumber,
                        'message' => 'Baris bertipe shift wajib mengisi shift_code atau pasangan start_time dan end_time.',
                    ];

                    continue;
                }
                if (($startTime !== null && $endTime === null) || ($startTime === null && $endTime !== null)) {
                    $errors[] = [
                        'row' => $lineNumber,
                        'message' => 'Kolom start_time dan end_time harus diisi berpasangan.',
                    ];

                    continue;
                }
            }

            $validatedEntries[] = [
                'member' => $member,
                'payload' => [
                    'schedule_date' => $dateRaw,
                    'override_type' => $overrideType,
                    'shift_code' => $overrideType === ScheduleOverride::TYPE_SHIFT && $shiftCodeRaw !== '' ? $shiftCodeRaw : null,
                    'start_time' => $overrideType === ScheduleOverride::TYPE_OFF ? null : $startTime,
                    'end_time' => $overrideType === ScheduleOverride::TYPE_OFF ? null : $endTime,
                    'break_minutes' => $overrideType === ScheduleOverride::TYPE_OFF ? 0 : $breakMinutes,
                    'crosses_midnight' => $overrideType === ScheduleOverride::TYPE_OFF ? false : $crossesMidnight,
                    'reason' => $reasonRaw !== '' ? mb_substr($reasonRaw, 0, 255) : null,
                ],
            ];
        }

        // Strict atomic rule: do not write any row if any row failed validation or scope check.
        if ($errors !== []) {
            return [
                'imported' => 0,
                'skipped' => $skipped,
                'errors' => $errors,
            ];
        }

        if ($validatedEntries === []) {
            return [
                'imported' => 0,
                'skipped' => $skipped,
                'errors' => [],
            ];
        }

        $actorMember = Member::findActiveForUser($actor);

        DB::transaction(function () use ($validatedEntries, $actorMember, $skipped): void {
            foreach ($validatedEntries as $entry) {
                $this->persistDateOverride($entry['member'], $entry['payload'], $actorMember?->id);
            }

            $this->auditTrailService->record(
                action: 'schedule_csv_imported',
                auditableType: ScheduleOverride::class,
                auditableLabel: 'Impor Roster CSV',
                summary: count($validatedEntries)." baris roster berhasil diimpor dari CSV ({$skipped} dilewati).",
                metadata: [
                    'imported_count' => count($validatedEntries),
                    'skipped_count' => $skipped,
                ],
            );
        });

        return [
            'imported' => count($validatedEntries),
            'skipped' => $skipped,
            'errors' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistMemberWeeklySchedule(
        Member $member,
        array $data,
        ?int $assignedByMemberId,
    ): MemberSchedule {
        $effectiveFrom = trim((string) $data['effective_from']);
        $effectiveToRaw = $data['effective_to'] ?? null;
        $effectiveTo = is_string($effectiveToRaw) && trim($effectiveToRaw) !== ''
            ? trim($effectiveToRaw)
            : null;
        $workScheduleId = isset($data['work_schedule_id']) && is_numeric($data['work_schedule_id'])
            ? (int) $data['work_schedule_id']
            : null;

        /** @var array<int|string, array<string, mixed>>|null $customDays */
        $customDays = is_array($data['custom_weekly_days_json'] ?? null)
            ? $this->workScheduleService->normalizeWeeklyDays($data['custom_weekly_days_json'])
            : null;

        $notes = is_string($data['notes'] ?? null) && trim($data['notes']) !== ''
            ? trim($data['notes'])
            : null;

        // Auto-close prior open-ended schedule starting strictly before effective_from.
        $closeDate = CarbonImmutable::parse($effectiveFrom)->subDay()->toDateString();

        MemberSchedule::withoutAuditing(function () use ($member, $effectiveFrom, $closeDate): void {
            MemberSchedule::query()
                ->where('member_id', $member->id)
                ->whereNull('effective_to')
                ->whereDate('effective_from', '<', $effectiveFrom)
                ->update(['effective_to' => $closeDate]);
        });

        // If an existing record starts on the exact same effective_from, update it in place.
        $sameStart = MemberSchedule::query()
            ->where('member_id', $member->id)
            ->whereDate('effective_from', $effectiveFrom)
            ->first();

        $overlapQuery = MemberSchedule::query()
            ->where('member_id', $member->id)
            ->whereDate('effective_from', '<=', $effectiveTo ?? '9999-12-31')
            ->where(static function ($query) use ($effectiveFrom): void {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $effectiveFrom);
            });

        if ($sameStart instanceof MemberSchedule) {
            $overlapQuery->where('id', '!=', $sameStart->id);
        }

        if ($overlapQuery->exists()) {
            throw ValidationException::withMessages([
                'effective_from' => "Rentang berlaku jadwal untuk \"{$member->name}\" tumpang tindih dengan penugasan jadwal yang sudah ada.",
            ]);
        }

        if ($sameStart instanceof MemberSchedule) {
            MemberSchedule::withoutAuditing(function () use (
                $sameStart,
                $workScheduleId,
                $customDays,
                $effectiveTo,
                $notes,
                $assignedByMemberId,
            ): void {
                $sameStart->update([
                    'work_schedule_id' => $workScheduleId,
                    'custom_weekly_days_json' => $customDays,
                    'effective_to' => $effectiveTo,
                    'notes' => $notes,
                    'assigned_by_member_id' => $assignedByMemberId,
                ]);
            });

            return $sameStart->refresh();
        }

        return MemberSchedule::withoutAuditing(function () use (
            $member,
            $workScheduleId,
            $customDays,
            $effectiveFrom,
            $effectiveTo,
            $notes,
            $assignedByMemberId,
        ): MemberSchedule {
            return MemberSchedule::query()->create([
                'member_id' => $member->id,
                'work_schedule_id' => $workScheduleId,
                'custom_weekly_days_json' => $customDays,
                'effective_from' => $effectiveFrom,
                'effective_to' => $effectiveTo,
                'notes' => $notes,
                'assigned_by_member_id' => $assignedByMemberId,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistDateOverride(
        Member $member,
        array $data,
        ?int $assignedByMemberId,
    ): ScheduleOverride {
        $dateString = trim((string) $data['schedule_date']);
        $overrideType = (string) $data['override_type'];
        $isOff = $overrideType === ScheduleOverride::TYPE_OFF;

        $shiftCode = ! $isOff && $overrideType === ScheduleOverride::TYPE_SHIFT
            && is_string($data['shift_code'] ?? null)
            && trim($data['shift_code']) !== ''
            ? strtoupper(trim($data['shift_code']))
            : null;

        $startTime = ! $isOff ? $this->normalizeTime($data['start_time'] ?? null) : null;
        $endTime = ! $isOff ? $this->normalizeTime($data['end_time'] ?? null) : null;
        $breakMinutes = ! $isOff && is_numeric($data['break_minutes'] ?? null)
            ? max(0, (int) $data['break_minutes'])
            : 0;
        $crossesMidnight = ! $isOff && (bool) ($data['crosses_midnight'] ?? false);
        $policyId = isset($data['policy_id']) && is_numeric($data['policy_id'])
            ? (int) $data['policy_id']
            : null;
        $reason = is_string($data['reason'] ?? null) && trim($data['reason']) !== ''
            ? trim($data['reason'])
            : null;

        return ScheduleOverride::withoutAuditing(function () use (
            $member,
            $dateString,
            $overrideType,
            $shiftCode,
            $startTime,
            $endTime,
            $breakMinutes,
            $crossesMidnight,
            $policyId,
            $reason,
            $assignedByMemberId,
        ): ScheduleOverride {
            $attributes = [
                'override_type' => $overrideType,
                'shift_code' => $shiftCode,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'break_minutes' => $breakMinutes,
                'crosses_midnight' => $crossesMidnight,
                'policy_id' => $policyId,
                'reason' => $reason,
                'assigned_by_member_id' => $assignedByMemberId,
            ];

            $existing = ScheduleOverride::query()
                ->where('member_id', $member->id)
                ->whereDate('schedule_date', $dateString)
                ->first();

            if ($existing instanceof ScheduleOverride) {
                $existing->update($attributes);

                return $existing->refresh();
            }

            return ScheduleOverride::query()->create([
                'member_id' => $member->id,
                'schedule_date' => $dateString,
                ...$attributes,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function extractBulkDates(array $data): array
    {
        if (is_array($data['dates'] ?? null) && $data['dates'] !== []) {
            $dates = [];
            foreach ($data['dates'] as $date) {
                if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($date)) === 1) {
                    $dates[trim($date)] = true;
                }
            }

            $list = array_keys($dates);
            sort($list);

            return $list;
        }

        $from = CarbonImmutable::parse((string) $data['date_from'])->startOfDay();
        $to = CarbonImmutable::parse((string) ($data['date_to'] ?? $data['date_from']))->startOfDay();

        $dates = [];
        for ($cursor = $from; $cursor->lessThanOrEqualTo($to); $cursor = $cursor->addDay()) {
            $dates[] = $cursor->toDateString();
            if (count($dates) >= 31) {
                break;
            }
        }

        return $dates;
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
}
