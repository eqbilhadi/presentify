<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\AiUsageLog;
use App\Models\Approval;
use App\Models\Attendance;
use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceFraudAssessment;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Delegation;
use App\Models\Holiday;
use App\Models\KioskDevice;
use App\Models\LeaveRequest;
use App\Models\LocationAnomaly;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\MemberSchedule;
use App\Models\Menu;
use App\Models\OvertimeRequest;
use App\Models\Role;
use App\Models\ScheduleOverride;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class AuditTrailService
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
        'device_fingerprint',
    ];

    /** @var array<class-string<Model>, string> */
    private const ENTITY_LABELS = [
        Unit::class => 'Unit Kerja',
        Member::class => 'Pegawai',
        MemberDevice::class => 'Perangkat Pegawai',
        KioskDevice::class => 'Perangkat Kiosk',
        Delegation::class => 'Delegasi Wewenang',
        AttendancePolicy::class => 'Kebijakan Presensi',
        WorkSchedule::class => 'Template Jadwal Mingguan',
        MemberSchedule::class => 'Jadwal Mingguan Pegawai',
        ScheduleOverride::class => 'Roster Tanggal',
        Holiday::class => 'Hari Libur',
        Attendance::class => 'Kehadiran',
        AttendanceFraudAssessment::class => 'Penilaian Risiko Fraud',
        LocationAnomaly::class => 'Anomali Lokasi',
        Workflow::class => 'Alur Persetujuan',
        LeaveRequest::class => 'Pengajuan Izin & Cuti',
        OvertimeRequest::class => 'Pengajuan Lembur',
        AttendanceCorrectionRequest::class => 'Pengajuan Koreksi Presensi',
        Approval::class => 'Langkah Persetujuan',
        Role::class => 'Peran RBAC',
        Menu::class => 'Menu RBAC',
        AiUsageLog::class => 'AI Command Bar',
    ];

    /**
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
        ?User $actorUser = null,
        ?Member $actorMember = null,
    ): ?AuditTrail {
        if (! tenancy()->initialized) {
            return null;
        }

        $resolvedUser = $actorUser;
        if (! $resolvedUser instanceof User) {
            $authUser = Auth::user();
            if ($authUser instanceof User) {
                $resolvedUser = $authUser;
            }
        }

        $resolvedMember = $actorMember;
        if (! $resolvedMember instanceof Member && $resolvedUser instanceof User) {
            $resolvedMember = Member::findActiveForUser($resolvedUser);
        }

        $actorName = $resolvedMember instanceof Member
            ? $resolvedMember->name
            : ($resolvedUser instanceof User ? $resolvedUser->name : 'Sistem');

        $req = app()->bound('request') ? request() : null;
        $ipAddress = $req !== null ? $req->ip() : null;
        $userAgent = $req !== null && $req->userAgent() !== null
            ? Str::limit((string) $req->userAgent(), 500, '')
            : null;

        /** @var AuditTrail $entry */
        $entry = AuditTrail::query()->create([
            'actor_user_id' => $resolvedUser?->id,
            'actor_member_id' => $resolvedMember?->id,
            'actor_name' => $actorName,
            'action' => $action,
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId !== null ? (string) $auditableId : null,
            'auditable_label' => $auditableLabel !== null ? Str::limit($auditableLabel, 255, '') : null,
            'summary' => $summary !== null ? Str::limit($summary, 500, '') : null,
            'before_json' => $this->sanitizePayload($before),
            'after_json' => $this->sanitizePayload($after),
            'metadata_json' => $this->sanitizePayload($metadata),
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'created_at' => CarbonImmutable::now(),
        ]);

        return $entry;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>  $metadata
     */
    public function recordModelEvent(
        Model $model,
        string $action,
        ?array $before = null,
        ?array $after = null,
        ?string $summary = null,
        array $metadata = [],
    ): ?AuditTrail {
        $label = $this->resolveModelLabel($model);
        $entityLabel = $this->entityLabel($model::class);
        $rawKey = $model->getKey();
        $id = is_int($rawKey) || is_string($rawKey) ? $rawKey : null;

        $defaultSummary = $summary ?? $this->buildDefaultSummary($action, $entityLabel, $label);

        return $this->record(
            action: $action,
            auditableType: $model::class,
            auditableId: $id,
            auditableLabel: $label,
            summary: $defaultSummary,
            before: $before,
            after: $after,
            metadata: $metadata === [] ? null : $metadata,
        );
    }

    /**
     * @return array{
     *     logs: array<int, array<string, mixed>>,
     *     pagination: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *         from: int|null,
     *         to: int|null,
     *     },
     *     summary: array{
     *         total: int,
     *         today_count: int,
     *         mutation_count: int,
     *         deleted_count: int,
     *         distinct_actors: int,
     *     },
     *     action_options: array<int, array{value: string, label: string}>,
     *     entity_options: array<int, array{value: string, label: string}>,
     * }
     */
    public function getWorkspaceData(
        ?string $search = null,
        ?string $action = null,
        ?string $entityType = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        int $perPage = 25,
    ): array {
        $todayStart = CarbonImmutable::now()->startOfDay();

        $total = AuditTrail::query()->count();
        $todayCount = AuditTrail::query()->where('created_at', '>=', $todayStart)->count();
        $mutationCount = AuditTrail::query()
            ->whereIn('action', [AuditTrail::ACTION_CREATED, AuditTrail::ACTION_UPDATED])
            ->count();
        $deletedCount = AuditTrail::query()->where('action', AuditTrail::ACTION_DELETED)->count();
        $distinctActors = AuditTrail::query()
            ->whereNotNull('actor_name')
            ->distinct('actor_name')
            ->count('actor_name');

        /** @var Builder<AuditTrail> $query */
        $query = AuditTrail::query()
            ->with('actorMember:id,name,nip,position')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($action !== null && $action !== 'all' && trim($action) !== '') {
            $query->where('action', trim($action));
        }

        if ($entityType !== null && $entityType !== 'all' && trim($entityType) !== '') {
            $query->where('auditable_type', trim($entityType));
        }

        if ($dateFrom !== null && trim($dateFrom) !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($dateFrom)->startOfDay());
        }

        if ($dateTo !== null && trim($dateTo) !== '') {
            $query->where('created_at', '<=', CarbonImmutable::parse($dateTo)->endOfDay());
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%'.strtolower(trim($search)).'%';
            $query->where(static function (Builder $sub) use ($term): void {
                $sub->whereRaw('LOWER(COALESCE(actor_name, \'\')) like ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(auditable_label, \'\')) like ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(summary, \'\')) like ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(ip_address, \'\')) like ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(auditable_id, \'\')) like ?', [$term]);
            });
        }

        $paginator = $query->paginate(max(10, min(100, $perPage)))->withQueryString();

        $logs = collect($paginator->items())
            ->map(fn (AuditTrail $trail): array => $this->formatAuditTrail($trail))
            ->values()
            ->all();

        $recordedEntities = AuditTrail::query()
            ->select('auditable_type')
            ->distinct()
            ->pluck('auditable_type')
            ->all();

        $entityTypes = array_values(array_unique(array_merge(
            array_keys(self::ENTITY_LABELS),
            array_map(static fn (mixed $v): string => (string) $v, $recordedEntities),
        )));

        $entityOptions = array_map(fn (string $type): array => [
            'value' => $type,
            'label' => $this->entityLabel($type),
        ], $entityTypes);

        return [
            'logs' => $logs,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'summary' => [
                'total' => $total,
                'today_count' => $todayCount,
                'mutation_count' => $mutationCount,
                'deleted_count' => $deletedCount,
                'distinct_actors' => $distinctActors,
            ],
            'action_options' => $this->actionOptions(),
            'entity_options' => $entityOptions,
        ];
    }

    public function entityLabel(string $auditableType): string
    {
        if (isset(self::ENTITY_LABELS[$auditableType])) {
            return self::ENTITY_LABELS[$auditableType];
        }

        return class_basename($auditableType);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function sanitizePayload(?array $payload): ?array
    {
        if ($payload === null || $payload === []) {
            return null;
        }

        $clean = [];

        foreach ($payload as $key => $value) {
            if (in_array((string) $key, self::REDACTED_KEYS, true)) {
                $clean[$key] = '[REDACTED]';

                continue;
            }

            if (is_string($value) && str_starts_with($value, '{') && json_validate($value)) {
                $decoded = json_decode($value, true);
                $clean[$key] = is_array($decoded) ? $decoded : $value;

                continue;
            }

            if (is_string($value) && str_starts_with($value, '[') && json_validate($value)) {
                $decoded = json_decode($value, true);
                $clean[$key] = is_array($decoded) ? $decoded : $value;

                continue;
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    private function resolveModelLabel(Model $model): string
    {
        if (method_exists($model, 'auditLabel')) {
            /** @var string $customLabel */
            $customLabel = $model->auditLabel();

            return $customLabel;
        }

        foreach (['name', 'label_name', 'step_name', 'code', 'request_type'] as $attr) {
            $value = $model->getAttribute($attr);
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        $key = $model->getKey();
        $idString = is_int($key) || is_string($key) ? (string) $key : '';

        return class_basename($model).' #'.$idString;
    }

    private function buildDefaultSummary(string $action, string $entityLabel, string $label): string
    {
        return match ($action) {
            AuditTrail::ACTION_CREATED => "Membuat {$entityLabel}: {$label}",
            AuditTrail::ACTION_UPDATED => "Memperbarui {$entityLabel}: {$label}",
            AuditTrail::ACTION_DELETED => "Menghapus {$entityLabel}: {$label}",
            AuditTrail::ACTION_RESTORED => "Memulihkan {$entityLabel}: {$label}",
            default => "{$action} pada {$entityLabel}: {$label}",
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAuditTrail(AuditTrail $trail): array
    {
        return [
            'id' => $trail->id,
            'actor_user_id' => $trail->actor_user_id,
            'actor_member_id' => $trail->actor_member_id,
            'actor_name' => $trail->actor_name ?? 'Sistem',
            'actor_position' => $trail->actorMember?->position,
            'actor_nip' => $trail->actorMember?->nip,
            'action' => $trail->action,
            'auditable_type' => $trail->auditable_type,
            'entity_label' => $this->entityLabel($trail->auditable_type),
            'auditable_id' => $trail->auditable_id,
            'auditable_label' => $trail->auditable_label,
            'summary' => $trail->summary,
            'before_json' => $trail->before_json,
            'after_json' => $trail->after_json,
            'metadata_json' => $trail->metadata_json,
            'ip_address' => $trail->ip_address,
            'user_agent' => $trail->user_agent,
            'created_at' => $trail->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function actionOptions(): array
    {
        return [
            ['value' => AuditTrail::ACTION_CREATED, 'label' => 'Dibuat (created)'],
            ['value' => AuditTrail::ACTION_UPDATED, 'label' => 'Diubah (updated)'],
            ['value' => AuditTrail::ACTION_DELETED, 'label' => 'Dihapus (deleted)'],
            ['value' => AuditTrail::ACTION_RESTORED, 'label' => 'Dipulihkan (restored)'],
        ];
    }
}
