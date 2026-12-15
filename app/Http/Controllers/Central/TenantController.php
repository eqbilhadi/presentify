<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\AttachTenantUserRequest;
use App\Http\Requests\Central\DeleteTenantRequest;
use App\Http\Requests\Central\ImpersonateTenantRequest;
use App\Http\Requests\Central\StoreTenantRequest;
use App\Http\Requests\Central\UpdateTenantRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Central\CentralTenantManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class TenantController extends Controller
{
    public function __construct(
        private readonly CentralTenantManagementService $tenantManagementService,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $search = is_string($request->query('search')) ? $request->query('search') : null;
        $status = is_string($request->query('status')) ? $request->query('status') : null;

        $data = $this->tenantManagementService->getWorkspaceData(
            search: $search,
            status: $status,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($data);
        }

        return Inertia::render('central/tenants/index', $data);
    }

    public function store(StoreTenantRequest $request): RedirectResponse|JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $tenant = $this->tenantManagementService->createTenant([
            'name' => (string) $validated['name'],
            'slug' => (string) $validated['slug'],
            'contact_email' => is_string($validated['contact_email'] ?? null) ? $validated['contact_email'] : null,
            'phone' => is_string($validated['phone'] ?? null) ? $validated['phone'] : null,
            'address' => is_string($validated['address'] ?? null) ? $validated['address'] : null,
            'website' => is_string($validated['website'] ?? null) ? $validated['website'] : null,
            'tagline' => is_string($validated['tagline'] ?? null) ? $validated['tagline'] : null,
            'is_active' => array_key_exists('is_active', $validated)
                ? filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN)
                : true,
            'admin_mode' => is_string($validated['admin_mode'] ?? null) ? $validated['admin_mode'] : 'none',
            'admin_user_id' => is_numeric($validated['admin_user_id'] ?? null) ? (int) $validated['admin_user_id'] : null,
            'admin_name' => is_string($validated['admin_name'] ?? null) ? $validated['admin_name'] : null,
            'admin_email' => is_string($validated['admin_email'] ?? null) ? $validated['admin_email'] : null,
            'admin_password' => is_string($validated['admin_password'] ?? null) ? $validated['admin_password'] : null,
        ]);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Instansi \"{$tenant->name}\" berhasil dibuat dan diprovisioning.",
                'tenant' => [
                    'id' => (string) $tenant->getTenantKey(),
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'is_active' => $tenant->is_active,
                    'contact_email' => $tenant->contact_email,
                ],
            ], 201);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Instansi \"{$tenant->name}\" ({$tenant->slug}) berhasil dibuat.",
        ]);

        return to_route('central.tenants.index');
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant): RedirectResponse|JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $payload = [
            'name' => (string) $validated['name'],
            'contact_email' => is_string($validated['contact_email'] ?? null) ? $validated['contact_email'] : null,
            'phone' => is_string($validated['phone'] ?? null) ? $validated['phone'] : null,
            'address' => is_string($validated['address'] ?? null) ? $validated['address'] : null,
            'website' => is_string($validated['website'] ?? null) ? $validated['website'] : null,
            'tagline' => is_string($validated['tagline'] ?? null) ? $validated['tagline'] : null,
        ];

        if (array_key_exists('is_active', $validated)) {
            $payload['is_active'] = filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        $updated = $this->tenantManagementService->updateTenant($tenant, $payload);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Profil instansi \"{$updated->name}\" berhasil diperbarui.",
                'tenant' => [
                    'id' => (string) $updated->getTenantKey(),
                    'name' => $updated->name,
                    'slug' => $updated->slug,
                    'is_active' => $updated->is_active,
                    'contact_email' => $updated->contact_email,
                ],
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Profil instansi \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('central.tenants.index');
    }

    public function toggleStatus(Request $request, Tenant $tenant): RedirectResponse|JsonResponse
    {
        $updated = $this->tenantManagementService->toggleStatus($tenant);
        $statusLabel = $updated->is_active ? 'diaktifkan' : 'disuspend';

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Instansi \"{$updated->name}\" berhasil {$statusLabel}.",
                'tenant' => [
                    'id' => (string) $updated->getTenantKey(),
                    'is_active' => $updated->is_active,
                ],
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Instansi \"{$updated->name}\" berhasil {$statusLabel}.",
        ]);

        return to_route('central.tenants.index');
    }

    public function attachUser(AttachTenantUserRequest $request, Tenant $tenant): RedirectResponse|JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $userId = is_numeric($validated['user_id'] ?? null) ? (int) $validated['user_id'] : 0;
        $user = User::query()->findOrFail($userId);
        $role = is_string($validated['role'] ?? null) ? $validated['role'] : 'member';
        $isActive = array_key_exists('is_active', $validated)
            ? filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $mapping = $this->tenantManagementService->attachUser($tenant, $user, $role, $isActive);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Pengguna \"{$user->name}\" berhasil dihubungkan ke \"{$tenant->name}\".",
                'mapping' => [
                    'tenant_id' => $mapping->tenant_id,
                    'user_id' => $mapping->user_id,
                    'is_active' => $mapping->is_active,
                ],
            ], 201);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Pengguna \"{$user->name}\" berhasil ditambahkan ke \"{$tenant->name}\".",
        ]);

        return to_route('central.tenants.index');
    }

    public function detachUser(Request $request, Tenant $tenant, User $user): RedirectResponse|JsonResponse
    {
        $this->tenantManagementService->detachUser($tenant, $user);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Akses \"{$user->name}\" pada \"{$tenant->name}\" berhasil dicabut.",
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Akses \"{$user->name}\" pada \"{$tenant->name}\" berhasil dicabut.",
        ]);

        return to_route('central.tenants.index');
    }

    public function impersonate(ImpersonateTenantRequest $request, Tenant $tenant): SymfonyResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array{reason: string, target_user_id?: int|null} $validated */
        $validated = $request->validated();
        $targetUserId = is_numeric($validated['target_user_id'] ?? null)
            ? (int) $validated['target_user_id']
            : null;

        $result = $this->tenantManagementService->createImpersonationRedirect(
            tenant: $tenant,
            actor: $actor,
            reason: $validated['reason'],
            request: $request,
            targetUserId: $targetUserId,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Sesi dukungan untuk instansi \"{$tenant->name}\" siap dibuka.",
                'callback_url' => $result['callback_url'],
                'target_user' => $result['target_user'],
            ]);
        }

        return Inertia::location($result['callback_url']);
    }

    public function destroy(DeleteTenantRequest $request, Tenant $tenant): RedirectResponse|JsonResponse
    {
        /** @var array{confirmation_slug: string} $validated */
        $validated = $request->validated();
        $tenantName = $tenant->name;

        $this->tenantManagementService->deleteTenant($tenant, $validated['confirmation_slug']);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Instansi \"{$tenantName}\" beserta databasenya berhasil dihapus.",
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Instansi \"{$tenantName}\" berhasil dihapus.",
        ]);

        return to_route('central.tenants.index');
    }
}
