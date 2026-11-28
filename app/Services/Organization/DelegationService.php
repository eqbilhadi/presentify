<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Models\Delegation;
use App\Models\Member;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DelegationService
{
    public function __construct(
        private readonly UnitHierarchyService $unitHierarchyService,
    ) {}

    /**
     * @return array{
     *     delegations: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         active_now: int,
     *         upcoming: int,
     *         inactive_or_expired: int,
     *     },
     *     member_options: array<int, array{
     *         id: int,
     *         name: string,
     *         nip: string|null,
     *         position: string|null,
     *         unit_name: string|null,
     *     }>,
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
        ?string $search = null,
        ?string $state = null,
        ?int $unitId = null,
    ): array {
        $now = CarbonImmutable::now();

        $allDelegations = Delegation::query()
            ->with([
                'fromMember:id,name,nip,position',
                'toMember:id,name,nip,position',
                'unit:id,name,code,depth,path',
            ])
            ->orderByDesc('is_active')
            ->orderByDesc('starts_at')
            ->get();

        $total = $allDelegations->count();
        $activeNow = 0;
        $upcoming = 0;
        $inactiveOrExpired = 0;

        foreach ($allDelegations as $delegation) {
            $runtimeState = $this->resolveRuntimeState($delegation, $now);
            if ($runtimeState === 'active_now') {
                $activeNow++;
            } elseif ($runtimeState === 'upcoming') {
                $upcoming++;
            } else {
                $inactiveOrExpired++;
            }
        }

        $filtered = $allDelegations;

        if ($unitId !== null) {
            $targetUnit = Unit::query()->find($unitId);
            if ($targetUnit instanceof Unit) {
                $unitIds = $this->unitHierarchyService->descendantsOf($targetUnit, true)->pluck('id')->all();
                $filtered = $filtered->whereIn('unit_id', $unitIds);
            } else {
                $filtered = collect();
            }
        }

        if ($state !== null && in_array($state, ['active_now', 'upcoming', 'expired', 'revoked'], true)) {
            $filtered = $filtered->filter(
                fn (Delegation $delegation): bool => $this->resolveRuntimeState($delegation, $now) === $state,
            );
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (Delegation $delegation) use ($term): bool {
                $haystacks = [
                    strtolower($delegation->fromMember->name),
                    strtolower((string) ($delegation->fromMember->nip ?? '')),
                    strtolower($delegation->toMember->name),
                    strtolower((string) ($delegation->toMember->nip ?? '')),
                    strtolower($delegation->unit->name),
                    strtolower((string) ($delegation->unit->code ?? '')),
                    strtolower((string) ($delegation->notes ?? '')),
                ];

                foreach ($haystacks as $value) {
                    if ($value !== '' && str_contains($value, $term)) {
                        return true;
                    }
                }

                return false;
            });
        }

        $delegationsPayload = $filtered->values()->map(fn (Delegation $delegation): array => [
            'id' => $delegation->id,
            'from_member_id' => $delegation->from_member_id,
            'to_member_id' => $delegation->to_member_id,
            'unit_id' => $delegation->unit_id,
            'starts_at' => $delegation->starts_at->toIso8601String(),
            'ends_at' => $delegation->ends_at->toIso8601String(),
            'starts_at_local' => $delegation->starts_at->format('Y-m-d\TH:i'),
            'ends_at_local' => $delegation->ends_at->format('Y-m-d\TH:i'),
            'notes' => $delegation->notes,
            'is_active' => $delegation->is_active,
            'runtime_state' => $this->resolveRuntimeState($delegation, $now),
            'from_member' => [
                'id' => $delegation->fromMember->id,
                'name' => $delegation->fromMember->name,
                'nip' => $delegation->fromMember->nip,
                'position' => $delegation->fromMember->position,
            ],
            'to_member' => [
                'id' => $delegation->toMember->id,
                'name' => $delegation->toMember->name,
                'nip' => $delegation->toMember->nip,
                'position' => $delegation->toMember->position,
            ],
            'unit' => [
                'id' => $delegation->unit->id,
                'name' => $delegation->unit->name,
                'code' => $delegation->unit->code,
                'depth' => $delegation->unit->depth,
                'path' => $delegation->unit->path,
            ],
        ])->all();

        $memberOptions = Member::query()
            ->active()
            ->with('unit:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'nip', 'position', 'unit_id'])
            ->map(static fn (Member $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'nip' => $member->nip,
                'position' => $member->position,
                'unit_name' => $member->unit?->name,
            ])
            ->values()
            ->all();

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
            'delegations' => $delegationsPayload,
            'summary' => [
                'total' => $total,
                'active_now' => $activeNow,
                'upcoming' => $upcoming,
                'inactive_or_expired' => $inactiveOrExpired,
            ],
            'member_options' => $memberOptions,
            'unit_options' => $unitOptions,
        ];
    }

    /**
     * @param  array{
     *     from_member_id: int,
     *     to_member_id: int,
     *     unit_id: int,
     *     starts_at: string,
     *     ends_at: string,
     *     notes?: string|null,
     *     is_active?: bool,
     * }  $data
     */
    public function create(array $data): Delegation
    {
        $normalized = $this->validateAndNormalize($data);

        return DB::transaction(function () use ($normalized): Delegation {
            $delegation = Delegation::query()->create($normalized);

            return $delegation->refresh();
        });
    }

    /**
     * @param  array{
     *     from_member_id: int,
     *     to_member_id: int,
     *     unit_id: int,
     *     starts_at: string,
     *     ends_at: string,
     *     notes?: string|null,
     *     is_active?: bool,
     * }  $data
     */
    public function update(Delegation $delegation, array $data): Delegation
    {
        $normalized = $this->validateAndNormalize($data, $delegation);

        return DB::transaction(function () use ($delegation, $normalized): Delegation {
            $delegation->update($normalized);

            return $delegation->refresh();
        });
    }

    public function toggleStatus(Delegation $delegation): Delegation
    {
        $nextActive = ! $delegation->is_active;

        if ($nextActive) {
            $this->assertNoOverlap(
                $delegation->from_member_id,
                $delegation->to_member_id,
                $delegation->unit_id,
                $delegation->starts_at,
                $delegation->ends_at,
                $delegation->id,
            );
        }

        $delegation->update(['is_active' => $nextActive]);

        return $delegation->refresh();
    }

    public function delete(Delegation $delegation): void
    {
        $delegation->delete();
    }

    /**
     * @return Collection<int, Delegation>
     */
    public function getActiveDelegationsForReceiver(Member $member, ?CarbonInterface $at = null): Collection
    {
        return Delegation::query()
            ->where('to_member_id', $member->id)
            ->activeAt($at)
            ->with('unit')
            ->get();
    }

    /**
     * Resolves all unit IDs where a supervisor has approval authority, combining
     * led units (plus their descendants) and active delegated units (plus descendants).
     *
     * @return array<int, int>
     */
    public function getAuthorizedUnitIdsForMember(Member $member, ?CarbonInterface $at = null): array
    {
        if (! $member->is_active || $member->status !== 'active') {
            return [];
        }

        /** @var array<int, Unit> $anchorUnits */
        $anchorUnits = [];

        $ledUnits = Unit::query()
            ->active()
            ->where('leader_member_id', $member->id)
            ->get();

        foreach ($ledUnits as $unit) {
            $anchorUnits[$unit->id] = $unit;
        }

        $delegations = $this->getActiveDelegationsForReceiver($member, $at);

        foreach ($delegations as $delegation) {
            if ($delegation->unit->is_active) {
                $anchorUnits[$delegation->unit->id] = $delegation->unit;
            }
        }

        if ($anchorUnits === []) {
            return [];
        }

        /** @var array<int, int> $authorizedIds */
        $authorizedIds = [];

        foreach ($anchorUnits as $anchorUnit) {
            $descendantIds = $this->unitHierarchyService
                ->descendantsQuery($anchorUnit, true)
                ->where('is_active', true)
                ->pluck('id');

            foreach ($descendantIds as $unitId) {
                $authorizedIds[(int) $unitId] = (int) $unitId;
            }
        }

        $result = array_values($authorizedIds);
        sort($result);

        return $result;
    }

    public function canApproveForUnit(Member $approver, Unit|int $targetUnit, ?CarbonInterface $at = null): bool
    {
        $targetUnitId = $targetUnit instanceof Unit ? $targetUnit->id : $targetUnit;

        return in_array($targetUnitId, $this->getAuthorizedUnitIdsForMember($approver, $at), true);
    }

    public function canApproveForMember(Member $approver, Member $subordinate, ?CarbonInterface $at = null): bool
    {
        if ($approver->id === $subordinate->id || $subordinate->unit_id === null) {
            return false;
        }

        return $this->canApproveForUnit($approver, $subordinate->unit_id, $at);
    }

    public function resolveRuntimeState(Delegation $delegation, ?CarbonInterface $at = null): string
    {
        $point = $at ?? CarbonImmutable::now();

        if (! $delegation->is_active) {
            return 'revoked';
        }

        if ($delegation->starts_at->greaterThan($point)) {
            return 'upcoming';
        }

        if ($delegation->ends_at->lessThan($point)) {
            return 'expired';
        }

        return 'active_now';
    }

    /**
     * @param  array{
     *     from_member_id: int,
     *     to_member_id: int,
     *     unit_id: int,
     *     starts_at: string,
     *     ends_at: string,
     *     notes?: string|null,
     *     is_active?: bool,
     * }  $data
     * @return array{
     *     from_member_id: int,
     *     to_member_id: int,
     *     unit_id: int,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     notes: string|null,
     *     is_active: bool,
     * }
     */
    private function validateAndNormalize(array $data, ?Delegation $ignore = null): array
    {
        $fromMemberId = (int) $data['from_member_id'];
        $toMemberId = (int) $data['to_member_id'];
        $unitId = (int) $data['unit_id'];

        if ($fromMemberId === $toMemberId) {
            throw ValidationException::withMessages([
                'to_member_id' => 'Penerima delegasi tidak boleh sama dengan pemberi wewenang.',
            ]);
        }

        $fromMember = Member::query()->find($fromMemberId);
        if (! $fromMember instanceof Member || ! $fromMember->is_active) {
            throw ValidationException::withMessages([
                'from_member_id' => 'Pemberi wewenang harus merupakan pegawai aktif.',
            ]);
        }

        $toMember = Member::query()->find($toMemberId);
        if (! $toMember instanceof Member || ! $toMember->is_active) {
            throw ValidationException::withMessages([
                'to_member_id' => 'Penerima delegasi harus merupakan pegawai aktif.',
            ]);
        }

        $startsAt = CarbonImmutable::parse($data['starts_at']);
        $endsAt = CarbonImmutable::parse($data['ends_at']);

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'Waktu selesai delegasi harus lebih akhir daripada waktu mulai.',
            ]);
        }

        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;

        if ($isActive) {
            $this->assertNoOverlap(
                $fromMemberId,
                $toMemberId,
                $unitId,
                $startsAt,
                $endsAt,
                $ignore?->id,
            );
        }

        $notes = isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null;

        return [
            'from_member_id' => $fromMemberId,
            'to_member_id' => $toMemberId,
            'unit_id' => $unitId,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'notes' => $notes,
            'is_active' => $isActive,
        ];
    }

    private function assertNoOverlap(
        int $fromMemberId,
        int $toMemberId,
        int $unitId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $ignoreId = null,
    ): void {
        $overlapQuery = Delegation::query()
            ->where('is_active', true)
            ->where('from_member_id', $fromMemberId)
            ->where('to_member_id', $toMemberId)
            ->where('unit_id', $unitId)
            ->where('starts_at', '<=', $endsAt)
            ->where('ends_at', '>=', $startsAt);

        if ($ignoreId !== null) {
            $overlapQuery->where('id', '!=', $ignoreId);
        }

        if ($overlapQuery->exists()) {
            throw ValidationException::withMessages([
                'starts_at' => 'Sudah terdapat delegasi aktif pada unit dan rentang tanggal yang bertumpukan.',
            ]);
        }
    }
}
