<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\Rbac\MenuService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class MemberManagementService
{
    public function __construct(
        private readonly UnitHierarchyService $unitHierarchyService,
        private readonly MenuService $menuService,
        private readonly PermissionRegistrar $permissionRegistrar,
    ) {}

    /**
     * @return array{
     *     members: array<int, array<string, mixed>>,
     *     summary: array{
     *         total_members: int,
     *         active_members: int,
     *         unassigned_unit: int,
     *         bound_devices: int,
     *     },
     *     unit_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         depth: int,
     *         path: string,
     *         is_active: bool,
     *     }>,
     *     role_options: array<int, array{id: string, name: string}>,
     *     available_tenant_users: array<int, array{
     *         user_id: int,
     *         name: string,
     *         email: string,
     *         roles: array<int, array{id: string, name: string}>,
     *         role_ids: array<int, string>,
     *     }>,
     * }
     */
    public function getWorkspaceData(
        Tenant $tenant,
        ?string $search = null,
        ?int $unitId = null,
        ?string $status = null,
        bool $includeSubunits = true,
    ): array {
        $allMembers = Member::query()
            ->with([
                'unit:id,name,code,depth,path',
                'activeDevice:id,member_id,device_label,bound_at,last_seen_at',
            ])
            ->orderBy('name')
            ->get();

        $totalMembers = $allMembers->count();
        $activeMembers = $allMembers->where('is_active', true)->count();
        $unassignedUnit = $allMembers->whereNull('unit_id')->count();
        $boundDevices = $allMembers->filter(
            static fn (Member $member): bool => is_string($member->device_fingerprint) && $member->device_fingerprint !== '',
        )->count();

        $filteredMembers = $allMembers;

        if ($unitId !== null) {
            if ($unitId === 0) {
                $filteredMembers = $filteredMembers->whereNull('unit_id');
            } else {
                $targetUnit = Unit::query()->find($unitId);
                if ($targetUnit instanceof Unit) {
                    $unitIds = $includeSubunits
                        ? $this->unitHierarchyService->descendantsOf($targetUnit, true)->pluck('id')->all()
                        : [$targetUnit->id];
                    $filteredMembers = $filteredMembers->whereIn('unit_id', $unitIds);
                } else {
                    $filteredMembers = collect();
                }
            }
        }

        if ($status === 'active') {
            $filteredMembers = $filteredMembers->where('is_active', true);
        } elseif ($status === 'inactive') {
            $filteredMembers = $filteredMembers->where('is_active', false);
        }

        $userIds = $allMembers->pluck('global_user_id')->unique()->values()->all();
        $usersById = $userIds === []
            ? collect()
            : User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filteredMembers = $filteredMembers->filter(static function (Member $member) use ($term, $usersById): bool {
                /** @var User|null $globalUser */
                $globalUser = $usersById->get($member->global_user_id);

                $haystacks = [
                    strtolower($member->name),
                    strtolower((string) ($member->nip ?? '')),
                    strtolower((string) ($member->position ?? '')),
                    strtolower($globalUser instanceof User ? $globalUser->email : ''),
                    strtolower($member->unit instanceof Unit ? $member->unit->name : ''),
                ];

                foreach ($haystacks as $value) {
                    if ($value !== '' && str_contains($value, $term)) {
                        return true;
                    }
                }

                return false;
            });
        }

        $rolesByUser = $this->loadTenantRolesByUserId($userIds);

        $membersPayload = $filteredMembers->values()->map(static function (Member $member) use ($usersById, $rolesByUser): array {
            /** @var User|null $globalUser */
            $globalUser = $usersById->get($member->global_user_id);
            $roles = $rolesByUser[$member->global_user_id] ?? [];

            return [
                'id' => $member->id,
                'global_user_id' => $member->global_user_id,
                'name' => $member->name,
                'email' => $globalUser instanceof User ? $globalUser->email : null,
                'nip' => $member->nip,
                'position' => $member->position,
                'unit_id' => $member->unit_id,
                'unit' => $member->unit instanceof Unit ? [
                    'id' => $member->unit->id,
                    'name' => $member->unit->name,
                    'code' => $member->unit->code,
                    'depth' => $member->unit->depth,
                    'path' => $member->unit->path,
                ] : null,
                'device_fingerprint' => $member->device_fingerprint,
                'active_device' => $member->activeDevice instanceof MemberDevice ? [
                    'device_label' => $member->activeDevice->device_label,
                    'bound_at' => $member->activeDevice->bound_at->toIso8601String(),
                    'last_seen_at' => $member->activeDevice->last_seen_at?->toIso8601String(),
                ] : null,
                'status' => $member->status,
                'is_active' => $member->is_active,
                'roles' => $roles,
                'role_ids' => array_map(static fn (array $role): string => $role['id'], $roles),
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

        $roleOptions = Role::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
            ])
            ->values()
            ->all();

        $availableTenantUsers = $this->getAvailableTenantUsers($tenant, $userIds);

        return [
            'members' => $membersPayload,
            'summary' => [
                'total_members' => $totalMembers,
                'active_members' => $activeMembers,
                'unassigned_unit' => $unassignedUnit,
                'bound_devices' => $boundDevices,
            ],
            'unit_options' => $unitOptions,
            'role_options' => $roleOptions,
            'available_tenant_users' => $availableTenantUsers,
        ];
    }

    /**
     * @param  array{
     *     tenant_user_id?: int|null,
     *     name: string,
     *     email?: string|null,
     *     password?: string|null,
     *     nip?: string|null,
     *     position?: string|null,
     *     unit_id?: int|null,
     *     is_active?: bool,
     *     role_ids: array<int, string>,
     * }  $data
     */
    public function create(Tenant $tenant, array $data): Member
    {
        $tenantUserId = isset($data['tenant_user_id']) ? (int) $data['tenant_user_id'] : null;
        $email = isset($data['email']) ? strtolower(trim((string) $data['email'])) : '';
        $name = trim($data['name']);
        $nip = isset($data['nip']) && trim((string) $data['nip']) !== '' ? trim((string) $data['nip']) : null;
        $position = isset($data['position']) && trim((string) $data['position']) !== '' ? trim((string) $data['position']) : null;
        $unitId = isset($data['unit_id']) ? (int) $data['unit_id'] : null;
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;

        if ($nip !== null && Member::query()->where('nip', $nip)->exists()) {
            throw ValidationException::withMessages([
                'nip' => 'NIP sudah digunakan oleh pegawai lain di instansi ini.',
            ]);
        }

        if ($tenantUserId !== null) {
            $membership = TenantUser::query()
                ->where('tenant_id', $tenant->getTenantKey())
                ->where('user_id', $tenantUserId)
                ->where('is_active', true)
                ->first();

            if (! $membership instanceof TenantUser) {
                throw ValidationException::withMessages([
                    'tenant_user_id' => 'Pengguna tenant tidak ditemukan atau tidak aktif pada instansi ini.',
                ]);
            }

            $existingUser = User::query()->findOrFail($tenantUserId);
        } else {
            $existingUser = User::query()->where('email', $email)->first();
        }

        if ($existingUser instanceof User) {
            $alreadyActiveMember = Member::query()
                ->where('global_user_id', $existingUser->id)
                ->exists();

            if ($alreadyActiveMember) {
                $errorField = $tenantUserId !== null ? 'tenant_user_id' : 'email';

                throw ValidationException::withMessages([
                    $errorField => 'Pengguna ini sudah terdaftar sebagai pegawai di instansi ini.',
                ]);
            }
        }

        $centralConnection = (string) config('tenancy.database.central_connection', config('database.default'));

        $user = DB::connection($centralConnection)->transaction(function () use ($tenant, $existingUser, $data, $email, $name, $isActive): User {
            if ($existingUser instanceof User) {
                $user = $existingUser;
            } else {
                /** @var User $user */
                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => (string) ($data['password'] ?? ''),
                ]);
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            TenantUser::query()->updateOrCreate(
                [
                    'tenant_id' => $tenant->getTenantKey(),
                    'user_id' => $user->id,
                ],
                [
                    'is_active' => $isActive,
                ],
            );

            return $user;
        });

        $member = DB::transaction(function () use ($user, $data, $name, $nip, $position, $unitId, $isActive): Member {
            $roles = Role::query()
                ->whereIn('id', array_values(array_unique($data['role_ids'])))
                ->where('guard_name', 'web')
                ->get();

            $user->syncRoles($roles);

            return Member::withTrashed()->updateOrCreate(
                ['global_user_id' => $user->id],
                [
                    'name' => $name,
                    'nip' => $nip,
                    'position' => $position,
                    'unit_id' => $unitId,
                    'status' => $isActive ? 'active' : 'inactive',
                    'is_active' => $isActive,
                    'deleted_at' => null,
                ],
            );
        });

        $this->permissionRegistrar->forgetCachedPermissions();
        $this->menuService->invalidateForUser($user);

        return $member->refresh();
    }

    /**
     * @param  array{
     *     name: string,
     *     nip?: string|null,
     *     position?: string|null,
     *     unit_id?: int|null,
     *     is_active?: bool,
     *     role_ids: array<int, string>,
     * }  $data
     */
    public function update(Tenant $tenant, Member $member, array $data, User $actor): Member
    {
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $member->is_active;

        if ($member->global_user_id === $actor->id && ! $isActive) {
            throw ValidationException::withMessages([
                'is_active' => 'Anda tidak dapat menonaktifkan keanggotaan Anda sendiri.',
            ]);
        }

        $nip = isset($data['nip']) && trim((string) $data['nip']) !== '' ? trim((string) $data['nip']) : null;
        $position = isset($data['position']) && trim((string) $data['position']) !== '' ? trim((string) $data['position']) : null;
        $unitId = isset($data['unit_id']) ? (int) $data['unit_id'] : null;

        if ($nip !== null && Member::query()->where('nip', $nip)->where('id', '!=', $member->id)->exists()) {
            throw ValidationException::withMessages([
                'nip' => 'NIP sudah digunakan oleh pegawai lain di instansi ini.',
            ]);
        }

        $user = User::query()->findOrFail($member->global_user_id);

        TenantUser::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->getTenantKey(),
                'user_id' => $user->id,
            ],
            [
                'is_active' => $isActive,
            ],
        );

        DB::transaction(function () use ($member, $user, $data, $nip, $position, $unitId, $isActive): void {
            $roles = Role::query()
                ->whereIn('id', array_values(array_unique($data['role_ids'])))
                ->where('guard_name', 'web')
                ->get();

            $user->syncRoles($roles);

            $member->update([
                'name' => trim($data['name']),
                'nip' => $nip,
                'position' => $position,
                'unit_id' => $unitId,
                'status' => $isActive ? 'active' : 'inactive',
                'is_active' => $isActive,
            ]);
        });

        $this->permissionRegistrar->forgetCachedPermissions();
        $this->menuService->invalidateForUser($user);

        return $member->refresh();
    }

    public function updateUnit(Member $member, ?int $unitId): Member
    {
        return DB::transaction(function () use ($member, $unitId): Member {
            $member->update(['unit_id' => $unitId]);

            return $member->refresh();
        });
    }

    public function delete(Tenant $tenant, Member $member, User $actor): void
    {
        if ($member->global_user_id === $actor->id) {
            throw ValidationException::withMessages([
                'member' => 'Anda tidak dapat menghapus data keanggotaan Anda sendiri.',
            ]);
        }

        if (Unit::query()->where('leader_member_id', $member->id)->exists()) {
            throw ValidationException::withMessages([
                'member' => 'Pegawai ini masih tercatat sebagai pimpinan unit kerja. Ubah pimpinan unit terlebih dahulu sebelum menghapus.',
            ]);
        }

        $user = User::query()->find($member->global_user_id);

        DB::transaction(function () use ($member, $user): void {
            if ($user instanceof User) {
                $user->syncRoles([]);
            }

            $member->update([
                'status' => 'inactive',
                'is_active' => false,
                'unit_id' => null,
            ]);
            $member->delete();
        });

        TenantUser::query()
            ->where('tenant_id', $tenant->getTenantKey())
            ->where('user_id', $member->global_user_id)
            ->update(['is_active' => false]);

        $this->permissionRegistrar->forgetCachedPermissions();

        if ($user instanceof User) {
            $this->menuService->invalidateForUser($user);
        }
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, array<int, array{id: string, name: string}>>
     */
    private function loadTenantRolesByUserId(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $rolesTable = (string) config('permission.table_names.roles', 'rbac_roles');
        $pivotTable = (string) config('permission.table_names.model_has_roles', 'rbac_model_has_roles');
        $rolePivotKey = (string) (config('permission.column_names.role_pivot_key') ?: 'role_id');
        $morphKey = (string) (config('permission.column_names.model_morph_key') ?: 'model_id');

        $rows = DB::table($pivotTable)
            ->join($rolesTable, "{$rolesTable}.id", '=', "{$pivotTable}.{$rolePivotKey}")
            ->where("{$pivotTable}.model_type", User::class)
            ->whereIn("{$pivotTable}.{$morphKey}", $userIds)
            ->orderBy("{$rolesTable}.name")
            ->get([
                "{$pivotTable}.{$morphKey} as user_id",
                "{$rolesTable}.id as role_id",
                "{$rolesTable}.name as role_name",
            ]);

        /** @var array<int, array<int, array{id: string, name: string}>> $grouped */
        $grouped = [];

        foreach ($rows as $row) {
            $userId = (int) $row->user_id;
            $grouped[$userId][] = [
                'id' => (string) $row->role_id,
                'name' => (string) $row->role_name,
            ];
        }

        return $grouped;
    }

    /**
     * @param  array<int, int>  $existingMemberUserIds
     * @return array<int, array{
     *     user_id: int,
     *     name: string,
     *     email: string,
     *     roles: array<int, array{id: string, name: string}>,
     *     role_ids: array<int, string>,
     * }>
     */
    private function getAvailableTenantUsers(Tenant $tenant, array $existingMemberUserIds): array
    {
        $query = TenantUser::query()
            ->where('tenant_id', $tenant->getTenantKey())
            ->where('is_active', true)
            ->with('user:id,name,email');

        if ($existingMemberUserIds !== []) {
            $query->whereNotIn('user_id', $existingMemberUserIds);
        }

        $memberships = $query->get()
            ->filter(static fn (TenantUser $membership): bool => $membership->user instanceof User)
            ->sortBy(static fn (TenantUser $membership): string => strtolower($membership->user instanceof User ? $membership->user->name : ''))
            ->values();

        $candidateUserIds = $memberships
            ->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $rolesByUser = $this->loadTenantRolesByUserId($candidateUserIds);

        return $memberships->map(static function (TenantUser $membership) use ($rolesByUser): array {
            /** @var User $user */
            $user = $membership->user;
            $roles = $rolesByUser[$user->id] ?? [];

            return [
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $roles,
                'role_ids' => array_map(static fn (array $role): string => $role['id'], $roles),
            ];
        })->all();
    }
}
