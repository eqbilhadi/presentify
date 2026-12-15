<?php

declare(strict_types=1);

namespace App\Services\Central;

use App\Models\CentralAuditTrail;
use App\Models\Domain;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Auth\SsoService;
use App\Services\Rbac\MenuService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class CentralTenantManagementService
{
    /** @var array<int, string> */
    public const RESERVED_SLUGS = [
        'www',
        'app',
        'api',
        'admin',
        'central',
        'mail',
        'smtp',
        'ftp',
        'static',
        'assets',
        'localhost',
        'presentify',
    ];

    /** @var array<int, string> */
    public const ASSIGNABLE_TENANT_ROLES = [
        'admin_tenant',
        'verifier',
        'member',
    ];

    public function __construct(
        private readonly MenuService $menuService,
        private readonly CentralAuditTrailService $auditTrailService,
        private readonly SsoService $ssoService,
    ) {}

    /**
     * Builds Central Tenant Management workspace payload without touching Tenant DBs.
     *
     * @return array{
     *     base_domain: string,
     *     summary: array{
     *         total_tenants: int,
     *         active_tenants: int,
     *         suspended_tenants: int,
     *         total_mapped_users: int,
     *     },
     *     tenants: array<int, array{
     *         id: string,
     *         name: string,
     *         slug: string,
     *         is_active: bool,
     *         contact_email: string|null,
     *         phone: string|null,
     *         address: string|null,
     *         website: string|null,
     *         tagline: string|null,
     *         primary_domain: string,
     *         domains: array<int, array{id: int, domain: string}>,
     *         users_count: int,
     *         active_users_count: int,
     *         users: array<int, array{
     *             user_id: int,
     *             name: string,
     *             email: string,
     *             is_active: bool,
     *             last_accessed_at: string|null,
     *         }>,
     *         created_at: string|null,
     *     }>,
     *     available_users: array<int, array{id: int, name: string, email: string}>,
     *     filters: array{
     *         search: string,
     *         status: string,
     *     },
     * }
     */
    public function getWorkspaceData(?string $search = null, ?string $status = null): array
    {
        $trimmedSearch = is_string($search) ? trim($search) : '';
        $normalizedStatus = is_string($status) && in_array($status, ['active', 'suspended'], true)
            ? $status
            : 'all';

        $allTenants = Tenant::query()
            ->with([
                'domains:id,tenant_id,domain',
                'tenantUsers.user:id,name,email',
            ])
            ->orderByDesc('created_at')
            ->orderBy('name')
            ->get();

        $totalTenants = 0;
        $activeTenants = 0;
        $suspendedTenants = 0;
        $totalMappedUsers = 0;
        $tenantRows = [];

        foreach ($allTenants as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $totalTenants++;
            if ($tenant->is_active) {
                $activeTenants++;
            } else {
                $suspendedTenants++;
            }

            $domains = [];
            foreach ($tenant->domains as $domain) {
                if ($domain instanceof Domain) {
                    $domains[] = [
                        'id' => (int) $domain->id,
                        'domain' => $domain->domain,
                    ];
                }
            }

            $primaryDomain = $domains[0]['domain'] ?? $tenant->slug;

            $mappedUsers = [];
            $activeUsersCount = 0;
            foreach ($tenant->tenantUsers as $mapping) {
                if ($mapping->is_active) {
                    $activeUsersCount++;
                    $totalMappedUsers++;
                }

                $user = $mapping->user;
                if ($user instanceof User) {
                    $mappedUsers[] = [
                        'user_id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'is_active' => $mapping->is_active,
                        'last_accessed_at' => $mapping->last_accessed_at?->toIso8601String(),
                    ];
                }
            }

            if ($normalizedStatus === 'active' && ! $tenant->is_active) {
                continue;
            }

            if ($normalizedStatus === 'suspended' && $tenant->is_active) {
                continue;
            }

            if ($trimmedSearch !== '') {
                $needle = strtolower($trimmedSearch);
                $domainText = implode(' ', array_map(static fn (array $item): string => $item['domain'], $domains));
                $haystack = strtolower(implode(' ', [
                    $tenant->name,
                    $tenant->slug,
                    (string) ($tenant->contact_email ?? ''),
                    $domainText,
                ]));

                if (! str_contains($haystack, $needle)) {
                    continue;
                }
            }

            $tenantRows[] = [
                'id' => (string) $tenant->getTenantKey(),
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'is_active' => $tenant->is_active,
                'contact_email' => $tenant->contact_email,
                'phone' => is_string($tenant->phone) ? $tenant->phone : null,
                'address' => is_string($tenant->address) ? $tenant->address : null,
                'website' => is_string($tenant->website) ? $tenant->website : null,
                'tagline' => is_string($tenant->tagline) ? $tenant->tagline : null,
                'primary_domain' => $primaryDomain,
                'domains' => $domains,
                'users_count' => count($mappedUsers),
                'active_users_count' => $activeUsersCount,
                'users' => $mappedUsers,
                'created_at' => $tenant->created_at->toIso8601String(),
            ];
        }

        $availableUsers = User::query()
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'email'])
            ->map(static fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->values()
            ->all();

        return [
            'base_domain' => $this->resolveBaseDomain(),
            'summary' => [
                'total_tenants' => $totalTenants,
                'active_tenants' => $activeTenants,
                'suspended_tenants' => $suspendedTenants,
                'total_mapped_users' => $totalMappedUsers,
            ],
            'tenants' => $tenantRows,
            'available_users' => $availableUsers,
            'filters' => [
                'search' => $trimmedSearch,
                'status' => $normalizedStatus,
            ],
        ];
    }

    /**
     * Provisions a new tenant, its subdomain, its isolated database, and optional initial admin.
     *
     * @param  array{
     *     name: string,
     *     slug: string,
     *     contact_email?: string|null,
     *     phone?: string|null,
     *     address?: string|null,
     *     website?: string|null,
     *     tagline?: string|null,
     *     is_active?: bool,
     *     admin_mode?: string,
     *     admin_user_id?: int|null,
     *     admin_name?: string|null,
     *     admin_email?: string|null,
     *     admin_password?: string|null,
     * }  $data
     */
    public function createTenant(array $data): Tenant
    {
        $slug = strtolower(trim($data['slug']));
        $adminMode = $data['admin_mode'] ?? 'none';

        $initialAdmin = $this->resolveInitialAdminUser($adminMode, $data);

        // Create outside a DB transaction because MySQL CREATE DATABASE triggers an implicit commit.
        $attributes = [
            'name' => trim($data['name']),
            'slug' => $slug,
            'is_active' => $data['is_active'] ?? true,
            'contact_email' => $this->nullableTrim($data['contact_email'] ?? null),
        ];

        $optionalVirtualFields = ['phone', 'address', 'website', 'tagline'];
        foreach ($optionalVirtualFields as $field) {
            $value = $this->nullableTrim($data[$field] ?? null);
            if ($value !== null) {
                $attributes[$field] = $value;
            }
        }

        /** @var Tenant $tenant */
        $tenant = Tenant::create($attributes);
        $tenant->domains()->create(['domain' => $slug]);

        if ($initialAdmin instanceof User) {
            $this->attachUser($tenant, $initialAdmin, 'admin_tenant', true, recordAudit: false);
        }

        $refreshed = $tenant->refresh();

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_TENANT_CREATED,
            auditableType: Tenant::class,
            auditableId: (string) $refreshed->getTenantKey(),
            auditableLabel: "{$refreshed->name} ({$refreshed->slug})",
            summary: "Provisioning instansi baru \"{$refreshed->name}\" ({$refreshed->slug}).",
            after: $this->tenantSnapshot($refreshed),
            metadata: [
                'admin_mode' => $adminMode,
                'initial_admin_user_id' => $initialAdmin?->id,
                'initial_admin_email' => $initialAdmin?->email,
            ],
            tenantId: (string) $refreshed->getTenantKey(),
        );

        return $refreshed;
    }

    /**
     * Updates mutable tenant profile metadata (slug remains fixed after provisioning).
     *
     * @param  array{
     *     name: string,
     *     contact_email?: string|null,
     *     phone?: string|null,
     *     address?: string|null,
     *     website?: string|null,
     *     tagline?: string|null,
     *     is_active?: bool,
     * }  $data
     */
    public function updateTenant(Tenant $tenant, array $data): Tenant
    {
        $before = $this->tenantSnapshot($tenant);

        $tenant->name = trim($data['name']);
        $tenant->contact_email = $this->nullableTrim($data['contact_email'] ?? null);
        $tenant->phone = $this->nullableTrim($data['phone'] ?? null);
        $tenant->address = $this->nullableTrim($data['address'] ?? null);
        $tenant->website = $this->nullableTrim($data['website'] ?? null);
        $tenant->tagline = $this->nullableTrim($data['tagline'] ?? null);

        if (array_key_exists('is_active', $data)) {
            $tenant->is_active = $data['is_active'];
        }

        $tenant->save();
        $refreshed = $tenant->refresh();

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_TENANT_UPDATED,
            auditableType: Tenant::class,
            auditableId: (string) $refreshed->getTenantKey(),
            auditableLabel: "{$refreshed->name} ({$refreshed->slug})",
            summary: "Memperbarui profil instansi \"{$refreshed->name}\" ({$refreshed->slug}).",
            before: $before,
            after: $this->tenantSnapshot($refreshed),
            tenantId: (string) $refreshed->getTenantKey(),
        );

        return $refreshed;
    }

    public function toggleStatus(Tenant $tenant): Tenant
    {
        $beforeActive = $tenant->is_active;
        $tenant->is_active = ! $tenant->is_active;
        $tenant->save();
        $refreshed = $tenant->refresh();

        $statusLabel = $refreshed->is_active ? 'diaktifkan kembali' : 'disuspend';

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_TENANT_STATUS_TOGGLED,
            auditableType: Tenant::class,
            auditableId: (string) $refreshed->getTenantKey(),
            auditableLabel: "{$refreshed->name} ({$refreshed->slug})",
            summary: "Instansi \"{$refreshed->name}\" ({$refreshed->slug}) {$statusLabel}.",
            before: ['is_active' => $beforeActive],
            after: ['is_active' => $refreshed->is_active],
            tenantId: (string) $refreshed->getTenantKey(),
        );

        return $refreshed;
    }

    /**
     * Maps a global user to a tenant and assigns their initial role in the tenant DB.
     */
    public function attachUser(
        Tenant $tenant,
        User $user,
        string $tenantRoleName = 'member',
        bool $isActive = true,
        bool $recordAudit = true,
    ): TenantUser {
        $mapping = TenantUser::query()->updateOrCreate(
            [
                'tenant_id' => (string) $tenant->getTenantKey(),
                'user_id' => $user->id,
            ],
            [
                'is_active' => $isActive,
            ],
        );

        $roleName = in_array($tenantRoleName, self::ASSIGNABLE_TENANT_ROLES, true)
            ? $tenantRoleName
            : 'member';

        $this->runInsideTenant($tenant, function () use ($user, $roleName): void {
            $role = Role::query()
                ->where('name', $roleName)
                ->where('guard_name', 'web')
                ->first();

            if ($role instanceof Role && ! $user->hasRole($role)) {
                $user->assignRole($role);
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->menuService->invalidateForUser($user);
        });

        if ($recordAudit) {
            $this->auditTrailService->record(
                action: CentralAuditTrail::ACTION_TENANT_USER_ATTACHED,
                auditableType: TenantUser::class,
                auditableId: (string) $mapping->id,
                auditableLabel: "{$user->name} -> {$tenant->name}",
                summary: "Menghubungkan pengguna \"{$user->name}\" ({$user->email}) ke instansi \"{$tenant->name}\" sebagai {$roleName}.",
                after: [
                    'user_id' => $user->id,
                    'user_email' => $user->email,
                    'role' => $roleName,
                    'is_active' => $isActive,
                ],
                tenantId: (string) $tenant->getTenantKey(),
            );
        }

        return $mapping->refresh();
    }

    /**
     * Detaches a global user from a tenant and revokes their tenant-scoped roles.
     */
    public function detachUser(Tenant $tenant, User $user): void
    {
        TenantUser::query()
            ->where('tenant_id', (string) $tenant->getTenantKey())
            ->where('user_id', $user->id)
            ->delete();

        $this->runInsideTenant($tenant, function () use ($user): void {
            $user->syncRoles([]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->menuService->invalidateForUser($user);
        });

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_TENANT_USER_DETACHED,
            auditableType: TenantUser::class,
            auditableId: (string) $user->id,
            auditableLabel: "{$user->name} <- {$tenant->name}",
            summary: "Mencabut akses pengguna \"{$user->name}\" ({$user->email}) dari instansi \"{$tenant->name}\".",
            before: [
                'user_id' => $user->id,
                'user_email' => $user->email,
            ],
            tenantId: (string) $tenant->getTenantKey(),
        );
    }

    /**
     * Permanently deletes a tenant and drops its isolated database after slug confirmation.
     */
    public function deleteTenant(Tenant $tenant, string $confirmationSlug): void
    {
        if (strtolower(trim($confirmationSlug)) !== strtolower($tenant->slug)) {
            throw ValidationException::withMessages([
                'confirmation_slug' => "Ketik slug \"{$tenant->slug}\" secara persis untuk mengonfirmasi penghapusan instansi.",
            ]);
        }

        $tenantKey = (string) $tenant->getTenantKey();
        $before = $this->tenantSnapshot($tenant);
        $tenantName = $tenant->name;
        $tenantSlug = $tenant->slug;

        TenantUser::query()->where('tenant_id', $tenantKey)->delete();
        File::deleteDirectory(storage_path('tenant'.$tenantKey));

        // Fires TenantDeleted -> Jobs\DeleteDatabase outside any DB transaction.
        $tenant->delete();

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_TENANT_DELETED,
            auditableType: Tenant::class,
            auditableId: $tenantKey,
            auditableLabel: "{$tenantName} ({$tenantSlug})",
            summary: "Menghapus permanen instansi \"{$tenantName}\" ({$tenantSlug}) beserta databasenya.",
            before: $before,
            tenantId: $tenantKey,
        );
    }

    /**
     * Issues a 60-second audited one-time SSO callback URL for Support Impersonation.
     *
     * @return array{
     *     callback_url: string,
     *     target_user: array{id: int, name: string, email: string},
     * }
     */
    public function createImpersonationRedirect(
        Tenant $tenant,
        User $actor,
        string $reason,
        Request $request,
        ?int $targetUserId = null,
    ): array {
        if (! $tenant->is_active) {
            throw ValidationException::withMessages([
                'tenant' => 'Instansi sedang disuspend. Aktifkan instansi terlebih dahulu sebelum memulai sesi dukungan.',
            ]);
        }

        $trimmedReason = trim($reason);
        $tenantKey = (string) $tenant->getTenantKey();

        /** @var array<int, int> $activeMappedUserIds */
        $activeMappedUserIds = TenantUser::query()
            ->where('tenant_id', $tenantKey)
            ->where('is_active', true)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        if ($activeMappedUserIds === []) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Instansi ini belum memiliki pengguna aktif untuk sesi dukungan.',
            ]);
        }

        $resolvedTargetUserId = null;
        if ($targetUserId !== null) {
            if (! in_array($targetUserId, $activeMappedUserIds, true)) {
                throw ValidationException::withMessages([
                    'target_user_id' => 'Pengguna target tidak memiliki akses aktif pada instansi ini.',
                ]);
            }

            $resolvedTargetUserId = $targetUserId;
        } else {
            $this->runInsideTenant($tenant, static function () use ($activeMappedUserIds, &$resolvedTargetUserId): void {
                $adminRoleId = DB::table('rbac_roles')
                    ->where('name', 'admin_tenant')
                    ->where('guard_name', 'web')
                    ->value('id');

                if ($adminRoleId === null) {
                    return;
                }

                $candidateId = DB::table('rbac_model_has_roles')
                    ->where('role_id', $adminRoleId)
                    ->where('model_type', User::class)
                    ->whereIn('model_id', $activeMappedUserIds)
                    ->orderBy('model_id')
                    ->value('model_id');

                if (is_numeric($candidateId)) {
                    $resolvedTargetUserId = (int) $candidateId;
                }
            });
        }

        if ($resolvedTargetUserId === null) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Instansi ini belum memiliki Admin Tenant aktif untuk sesi dukungan.',
            ]);
        }

        $targetUser = User::query()->find($resolvedTargetUserId);
        if (! $targetUser instanceof User) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Akun Admin Tenant target tidak ditemukan di Central DB.',
            ]);
        }

        $tenant->loadMissing('domains');
        $callbackUrl = $this->ssoService->createCallbackUrl(
            user: $targetUser,
            tenant: $tenant,
            request: $request,
            state: null,
            impersonator: $actor,
            impersonationReason: $trimmedReason,
        );

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_IMPERSONATION_STARTED,
            auditableType: Tenant::class,
            auditableId: $tenantKey,
            auditableLabel: "{$tenant->name} ({$tenant->slug})",
            summary: sprintf(
                'Memulai sesi dukungan ke instansi "%s" sebagai %s (%s).',
                $tenant->name,
                $targetUser->name,
                $targetUser->email,
            ),
            before: null,
            after: [
                'target_user_id' => $targetUser->id,
                'target_user_name' => $targetUser->name,
                'target_user_email' => $targetUser->email,
                'reason' => $trimmedReason,
            ],
            metadata: [
                'ttl_seconds' => 60,
                'impersonated_by_user_id' => $actor->id,
            ],
            tenantId: $tenantKey,
            actorUser: $actor,
        );

        return [
            'callback_url' => $callbackUrl,
            'target_user' => [
                'id' => $targetUser->id,
                'name' => $targetUser->name,
                'email' => $targetUser->email,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantSnapshot(Tenant $tenant): array
    {
        return [
            'id' => (string) $tenant->getTenantKey(),
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'is_active' => $tenant->is_active,
            'contact_email' => $tenant->contact_email,
            'phone' => is_string($tenant->phone) ? $tenant->phone : null,
            'address' => is_string($tenant->address) ? $tenant->address : null,
            'website' => is_string($tenant->website) ? $tenant->website : null,
            'tagline' => is_string($tenant->tagline) ? $tenant->tagline : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveInitialAdminUser(string $adminMode, array $data): ?User
    {
        if ($adminMode === 'existing' && is_numeric($data['admin_user_id'] ?? null)) {
            return User::query()->findOrFail((int) $data['admin_user_id']);
        }

        if ($adminMode === 'create') {
            $name = is_string($data['admin_name'] ?? null) ? trim($data['admin_name']) : '';
            $email = is_string($data['admin_email'] ?? null) ? strtolower(trim($data['admin_email'])) : '';
            $password = is_string($data['admin_password'] ?? null) ? $data['admin_password'] : '';

            if ($name === '' || $email === '' || $password === '') {
                return null;
            }

            return User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        }

        return null;
    }

    private function runInsideTenant(Tenant $tenant, callable $callback): void
    {
        $wasInitialized = tenancy()->initialized;
        $previousTenant = $wasInitialized ? tenancy()->tenant : null;

        tenancy()->initialize($tenant);

        try {
            $callback();
        } finally {
            tenancy()->end();
            DB::purge('tenant');

            if ($wasInitialized && $previousTenant instanceof Tenant) {
                tenancy()->initialize($previousTenant);
            }
        }
    }

    private function resolveBaseDomain(): string
    {
        $domains = config('tenancy.central_domains', ['presentify.test']);
        if (! is_array($domains)) {
            return 'presentify.test';
        }

        foreach ($domains as $domain) {
            if (! is_string($domain) || trim($domain) === '') {
                continue;
            }

            $normalized = strtolower(trim($domain));
            if (
                $normalized !== 'localhost'
                && filter_var($normalized, FILTER_VALIDATE_IP) === false
                && ! str_starts_with($normalized, 'app.')
            ) {
                return $normalized;
            }
        }

        return 'presentify.test';
    }

    private function nullableTrim(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
