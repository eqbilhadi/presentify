<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Member;
use App\Models\Unit;
use App\Models\User;
use App\Services\Organization\DelegationService;
use App\Services\Organization\UnitHierarchyService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

class ScheduleScopeService
{
    public const SCOPE_ALL = 'all';

    public const SCOPE_UNIT = 'unit';

    public const SCOPE_NONE = 'none';

    public function __construct(
        private readonly DelegationService $delegationService,
        private readonly UnitHierarchyService $unitHierarchyService,
    ) {}

    /**
     * Resolve the management scope for a user viewing or assigning schedules/rosters.
     *
     * @return array{
     *     scope: 'all'|'unit'|'none',
     *     scope_label: string,
     *     unit_ids: array<int, int>,
     *     actor_member: Member|null,
     * }
     */
    public function resolveManagementScope(User $user, ?CarbonInterface $at = null): array
    {
        $point = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $actorMember = Member::findActiveForUser($user);

        if ($user->hasAnyRole(['superadmin_saas', 'admin_tenant']) || $user->can('leave.approve_all_units')) {
            return [
                'scope' => self::SCOPE_ALL,
                'scope_label' => 'Seluruh unit aktif',
                'unit_ids' => [],
                'actor_member' => $actorMember,
            ];
        }

        if (! $actorMember instanceof Member || ! $user->can('schedules.view')) {
            return [
                'scope' => self::SCOPE_NONE,
                'scope_label' => 'Akses terbatas',
                'unit_ids' => [],
                'actor_member' => $actorMember,
            ];
        }

        $unitIds = $this->resolveAuthorizedUnitIds($actorMember, $point);

        if ($unitIds === []) {
            return [
                'scope' => self::SCOPE_NONE,
                'scope_label' => 'Tidak ada unit dalam cakupan',
                'unit_ids' => [],
                'actor_member' => $actorMember,
            ];
        }

        $unitNames = Unit::query()
            ->whereIn('id', $unitIds)
            ->orderBy('name')
            ->pluck('name')
            ->values()
            ->all();

        return [
            'scope' => self::SCOPE_UNIT,
            'scope_label' => count($unitNames) === 1
                ? "Unit {$unitNames[0]}"
                : count($unitNames).' unit dalam cakupan jadwal',
            'unit_ids' => $unitIds,
            'actor_member' => $actorMember,
        ];
    }

    /**
     * Apply unit-scoped filtering to a Member query for schedule management screens.
     *
     * @param  Builder<Member>  $query
     */
    public function scopeManageableMembers(Builder $query, User $user, ?CarbonInterface $at = null): void
    {
        $context = $this->resolveManagementScope($user, $at);

        if ($context['scope'] === self::SCOPE_ALL) {
            return;
        }

        if ($context['scope'] === self::SCOPE_NONE || $context['unit_ids'] === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('unit_id', $context['unit_ids']);
    }

    public function canManageUnit(User $user, int $unitId, ?CarbonInterface $at = null): bool
    {
        if (! $user->can('schedules.assign')) {
            return false;
        }

        $context = $this->resolveManagementScope($user, $at);

        if ($context['scope'] === self::SCOPE_ALL) {
            return true;
        }

        if ($context['scope'] === self::SCOPE_UNIT) {
            return in_array($unitId, $context['unit_ids'], true);
        }

        return false;
    }

    public function canManageMember(User $user, Member $target, ?CarbonInterface $at = null): bool
    {
        if (! $user->can('schedules.assign')) {
            return false;
        }

        $context = $this->resolveManagementScope($user, $at);

        if ($context['scope'] === self::SCOPE_ALL) {
            return true;
        }

        if ($context['scope'] === self::SCOPE_UNIT) {
            return $target->unit_id !== null
                && in_array($target->unit_id, $context['unit_ids'], true);
        }

        return false;
    }

    /**
     * @throws AuthorizationException
     */
    public function assertCanManageMember(User $user, Member $target, ?CarbonInterface $at = null): void
    {
        if (! $this->canManageMember($user, $target, $at)) {
            throw new AuthorizationException(
                'Anda tidak memiliki wewenang untuk mengatur jadwal pegawai di luar cakupan unit Anda.',
            );
        }
    }

    /**
     * Combine led/delegated units (plus descendants) with the verifier's own active unit subtree.
     *
     * @return array<int, int>
     */
    private function resolveAuthorizedUnitIds(Member $member, CarbonImmutable $at): array
    {
        $ids = [];

        foreach ($this->delegationService->getAuthorizedUnitIdsForMember($member, $at) as $unitId) {
            $ids[$unitId] = $unitId;
        }

        if ($member->unit_id !== null) {
            $ownUnit = Unit::query()->active()->find($member->unit_id);
            if ($ownUnit instanceof Unit) {
                $descendantIds = $this->unitHierarchyService
                    ->descendantsQuery($ownUnit, true)
                    ->where('is_active', true)
                    ->pluck('id');

                foreach ($descendantIds as $unitId) {
                    $ids[(int) $unitId] = (int) $unitId;
                }
            }
        }

        $result = array_values($ids);
        sort($result);

        return $result;
    }
}
