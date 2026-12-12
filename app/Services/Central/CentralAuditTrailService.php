<?php

declare(strict_types=1);

namespace App\Services\Central;

use App\Models\CentralAuditTrail;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class CentralAuditTrailService
{
    /** @var array<int, string> */
    private const REDACTED_KEYS = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
        'token_hash',
        'totp_secret',
        'code_hash',
        'api_key',
    ];

    /** @var array<string, string> */
    public const ACTION_LABELS = [
        CentralAuditTrail::ACTION_TENANT_CREATED => 'Provisioning Instansi',
        CentralAuditTrail::ACTION_TENANT_UPDATED => 'Perbarui Profil Instansi',
        CentralAuditTrail::ACTION_TENANT_STATUS_TOGGLED => 'Ubah Status Instansi',
        CentralAuditTrail::ACTION_TENANT_USER_ATTACHED => 'Hubungkan User ke Instansi',
        CentralAuditTrail::ACTION_TENANT_USER_DETACHED => 'Cabut Akses User Instansi',
        CentralAuditTrail::ACTION_TENANT_DELETED => 'Hapus Instansi',
        CentralAuditTrail::ACTION_AI_QUOTA_UPDATED => 'Ubah Kuota AI Tenant',
        CentralAuditTrail::ACTION_CENTRAL_USER_CREATED => 'Tambah Pengguna Central',
        CentralAuditTrail::ACTION_CENTRAL_USER_UPDATED => 'Perbarui Pengguna Central',
        CentralAuditTrail::ACTION_CENTRAL_USER_DELETED => 'Hapus Pengguna Central',
        CentralAuditTrail::ACTION_CENTRAL_ROLE_CREATED => 'Buat Peran Central',
        CentralAuditTrail::ACTION_CENTRAL_ROLE_UPDATED => 'Perbarui Peran Central',
        CentralAuditTrail::ACTION_CENTRAL_ROLE_DELETED => 'Hapus Peran Central',
        CentralAuditTrail::ACTION_QUEUE_RETRIED => 'Retry Antrean Job',
        CentralAuditTrail::ACTION_QUEUE_DELETED => 'Hapus Job Gagal',
        CentralAuditTrail::ACTION_IMPERSONATION_STARTED => 'Mulai Sesi Dukungan Tenant',
    ];

    /** @var array<int, string> */
    private const TENANT_ACTIONS = [
        CentralAuditTrail::ACTION_TENANT_CREATED,
        CentralAuditTrail::ACTION_TENANT_UPDATED,
        CentralAuditTrail::ACTION_TENANT_STATUS_TOGGLED,
        CentralAuditTrail::ACTION_TENANT_USER_ATTACHED,
        CentralAuditTrail::ACTION_TENANT_USER_DETACHED,
        CentralAuditTrail::ACTION_TENANT_DELETED,
        CentralAuditTrail::ACTION_AI_QUOTA_UPDATED,
    ];

    /** @var array<int, string> */
    private const SECURITY_ACTIONS = [
        CentralAuditTrail::ACTION_CENTRAL_USER_CREATED,
        CentralAuditTrail::ACTION_CENTRAL_USER_UPDATED,
        CentralAuditTrail::ACTION_CENTRAL_USER_DELETED,
        CentralAuditTrail::ACTION_CENTRAL_ROLE_CREATED,
        CentralAuditTrail::ACTION_CENTRAL_ROLE_UPDATED,
        CentralAuditTrail::ACTION_CENTRAL_ROLE_DELETED,
        CentralAuditTrail::ACTION_IMPERSONATION_STARTED,
    ];

    /**
     * Records an immutable Central SaaS audit log entry in sys_audit_trails.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>|null  $metadata
     */
    public function record(
        string $action,
        string $auditableType,
        string|int|null $auditableId = null,
        ?string $auditableLabel = null,
        ?string $summary = null,
        ?array $before = null,
        ?array $after = null,
        ?array $metadata = null,
        ?string $tenantId = null,
        ?User $actorUser = null,
    ): CentralAuditTrail {
        $resolvedUser = $actorUser;
        if (! $resolvedUser instanceof User) {
            $authUser = Auth::user();
            if ($authUser instanceof User) {
                $resolvedUser = $authUser;
            }
        }

        $actorName = $resolvedUser instanceof User ? $resolvedUser->name : 'Sistem';
        $actorEmail = $resolvedUser instanceof User ? $resolvedUser->email : null;

        $req = app()->bound('request') ? request() : null;
        $ipAddress = $req !== null ? $req->ip() : null;
        $userAgent = $req !== null && $req->userAgent() !== null
            ? Str::limit((string) $req->userAgent(), 500, '')
            : null;

        /** @var CentralAuditTrail $entry */
        $entry = CentralAuditTrail::query()->create([
            'actor_user_id' => $resolvedUser?->id,
            'actor_name' => Str::limit($actorName, 150, ''),
            'actor_email' => $actorEmail !== null ? Str::limit($actorEmail, 150, '') : null,
            'tenant_id' => $tenantId !== null && trim($tenantId) !== '' ? trim($tenantId) : null,
            'action' => Str::limit(trim($action), 80, ''),
            'auditable_type' => Str::limit($auditableType, 180, ''),
            'auditable_id' => $auditableId !== null ? Str::limit((string) $auditableId, 64, '') : null,
            'auditable_label' => $auditableLabel !== null ? Str::limit($auditableLabel, 255, '') : null,
            'summary' => $summary !== null ? Str::limit($summary, 500, '') : null,
            'before_json' => $before !== null ? $this->redactPayload($before) : null,
            'after_json' => $after !== null ? $this->redactPayload($after) : null,
            'metadata_json' => $metadata !== null ? $this->redactPayload($metadata) : null,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'created_at' => now(),
        ]);

        return $entry;
    }

    /**
     * Lists Central system audit trails with filtering and workspace metadata.
     *
     * @return array{
     *     logs: array<int, array{
     *         id: int,
     *         actor_user_id: int|null,
     *         actor_name: string,
     *         actor_email: string|null,
     *         tenant_id: string|null,
     *         tenant_name: string|null,
     *         action: string,
     *         action_label: string,
     *         auditable_type: string,
     *         auditable_id: string|null,
     *         auditable_label: string|null,
     *         summary: string|null,
     *         before_json: array<string, mixed>|null,
     *         after_json: array<string, mixed>|null,
     *         metadata_json: array<string, mixed>|null,
     *         ip_address: string|null,
     *         user_agent: string|null,
     *         created_at: string,
     *     }>,
     *     summary: array{
     *         total_filtered: int,
     *         today_count: int,
     *         tenant_events_count: int,
     *         security_events_count: int,
     *     },
     *     action_options: array<int, array{value: string, label: string}>,
     *     tenant_options: array<int, array{id: string, name: string, slug: string}>,
     *     actor_options: array<int, array{id: int, name: string, email: string}>,
     *     filters: array{
     *         action: string,
     *         tenant_id: string,
     *         actor_user_id: string,
     *         date_from: string,
     *         date_to: string,
     *         search: string,
     *     },
     * }
     */
    public function listLogs(
        ?string $action = null,
        ?string $tenantId = null,
        ?int $actorUserId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $search = null,
        int $limit = 100,
    ): array {
        $resolvedAction = is_string($action) && trim($action) !== '' && trim($action) !== 'all'
            ? trim($action)
            : '';
        $resolvedTenantId = is_string($tenantId) && trim($tenantId) !== '' && trim($tenantId) !== 'all'
            ? trim($tenantId)
            : '';
        $resolvedActorId = $actorUserId !== null && $actorUserId > 0 ? $actorUserId : null;
        $resolvedDateFrom = $this->normalizeDate($dateFrom);
        $resolvedDateTo = $this->normalizeDate($dateTo);
        $trimmedSearch = is_string($search) ? trim($search) : '';
        $resolvedLimit = max(1, min(200, $limit));

        $query = CentralAuditTrail::query()->with('tenant');

        if ($resolvedAction !== '') {
            $query->where('action', $resolvedAction);
        }

        if ($resolvedTenantId !== '') {
            $query->where('tenant_id', $resolvedTenantId);
        }

        if ($resolvedActorId !== null) {
            $query->where('actor_user_id', $resolvedActorId);
        }

        if ($resolvedDateFrom !== '') {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $resolvedDateFrom);
            if ($start instanceof CarbonImmutable) {
                $query->where('created_at', '>=', $start->startOfDay());
            }
        }

        if ($resolvedDateTo !== '') {
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $resolvedDateTo);
            if ($end instanceof CarbonImmutable) {
                $query->where('created_at', '<=', $end->endOfDay());
            }
        }

        if ($trimmedSearch !== '') {
            $like = '%'.strtolower($trimmedSearch).'%';
            $query->where(static function (Builder $builder) use ($like): void {
                $builder
                    ->whereRaw('LOWER(COALESCE(summary, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(auditable_label, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(actor_name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(actor_email, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(action, \'\')) LIKE ?', [$like]);
            });
        }

        $totalFiltered = (clone $query)->count();

        $logs = $query
            ->orderByDesc('id')
            ->limit($resolvedLimit)
            ->get()
            ->map(static function (CentralAuditTrail $entry): array {
                $tenant = $entry->tenant;

                return [
                    'id' => $entry->id,
                    'actor_user_id' => $entry->actor_user_id,
                    'actor_name' => $entry->actor_name ?? 'Sistem',
                    'actor_email' => $entry->actor_email,
                    'tenant_id' => $entry->tenant_id,
                    'tenant_name' => $tenant instanceof Tenant ? $tenant->name : null,
                    'action' => $entry->action,
                    'action_label' => self::ACTION_LABELS[$entry->action] ?? $entry->action,
                    'auditable_type' => $entry->auditable_type,
                    'auditable_id' => $entry->auditable_id,
                    'auditable_label' => $entry->auditable_label,
                    'summary' => $entry->summary,
                    'before_json' => $entry->before_json,
                    'after_json' => $entry->after_json,
                    'metadata_json' => $entry->metadata_json,
                    'ip_address' => $entry->ip_address,
                    'user_agent' => $entry->user_agent,
                    'created_at' => $entry->created_at->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $todayStart = CarbonImmutable::now()->startOfDay();
        $todayCount = CentralAuditTrail::query()->where('created_at', '>=', $todayStart)->count();
        $tenantEventsCount = CentralAuditTrail::query()->whereIn('action', self::TENANT_ACTIONS)->count();
        $securityEventsCount = CentralAuditTrail::query()->whereIn('action', self::SECURITY_ACTIONS)->count();

        $actionOptions = [];
        foreach (self::ACTION_LABELS as $value => $label) {
            $actionOptions[] = [
                'value' => $value,
                'label' => $label,
            ];
        }

        $tenantOptions = [];
        foreach (Tenant::query()->orderBy('name')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }
            $tenantOptions[] = [
                'id' => (string) $tenant->getTenantKey(),
                'name' => $tenant->name,
                'slug' => $tenant->slug,
            ];
        }

        $actorIds = CentralAuditTrail::query()
            ->whereNotNull('actor_user_id')
            ->distinct()
            ->pluck('actor_user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $actorOptions = $actorIds === []
            ? []
            : User::query()
                ->whereIn('id', $actorIds)
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(static fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ])
                ->values()
                ->all();

        return [
            'logs' => $logs,
            'summary' => [
                'total_filtered' => $totalFiltered,
                'today_count' => $todayCount,
                'tenant_events_count' => $tenantEventsCount,
                'security_events_count' => $securityEventsCount,
            ],
            'action_options' => $actionOptions,
            'tenant_options' => $tenantOptions,
            'actor_options' => $actorOptions,
            'filters' => [
                'action' => $resolvedAction,
                'tenant_id' => $resolvedTenantId,
                'actor_user_id' => $resolvedActorId !== null ? (string) $resolvedActorId : '',
                'date_from' => $resolvedDateFrom,
                'date_to' => $resolvedDateTo,
                'search' => $trimmedSearch,
            ],
        ];
    }

    private function normalizeDate(?string $raw): string
    {
        if (! is_string($raw)) {
            return '';
        }

        $trimmed = trim($raw);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1 ? $trimmed : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function redactPayload(array $payload): array
    {
        $sanitized = [];

        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), self::REDACTED_KEYS, true)) {
                $sanitized[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $sanitized[$key] = $this->redactPayload($nested);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }
}
