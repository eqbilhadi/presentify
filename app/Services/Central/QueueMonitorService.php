<?php

declare(strict_types=1);

namespace App\Services\Central;

use App\Models\CentralAuditTrail;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class QueueMonitorService
{
    public function __construct(
        private readonly CentralAuditTrailService $auditTrailService,
    ) {}

    /**
     * Reads pending jobs and failed jobs from the Central DB for monitoring.
     *
     * @return array{
     *     summary: array{
     *         pending_count: int,
     *         reserved_count: int,
     *         failed_count: int,
     *         queues_count: int,
     *         queue_driver: string,
     *     },
     *     failed_jobs: array<int, array{
     *         id: int,
     *         uuid: string,
     *         connection: string,
     *         queue: string,
     *         display_name: string,
     *         short_name: string,
     *         tenant_id: string|null,
     *         tenant_name: string|null,
     *         exception_summary: string,
     *         exception_full: string,
     *         payload_meta: array<string, mixed>,
     *         failed_at: string,
     *     }>,
     *     pending_jobs: array<int, array{
     *         id: int,
     *         uuid: string|null,
     *         queue: string,
     *         display_name: string,
     *         short_name: string,
     *         tenant_id: string|null,
     *         tenant_name: string|null,
     *         attempts: int,
     *         is_reserved: bool,
     *         reserved_at: string|null,
     *         available_at: string,
     *         created_at: string,
     *     }>,
     *     queue_options: array<int, string>,
     *     filters: array{
     *         queue: string,
     *         search: string,
     *     },
     * }
     */
    public function getWorkspaceData(
        ?string $queue = null,
        ?string $search = null,
        int $limit = 100,
    ): array {
        $connection = $this->centralConnection();
        $jobsTable = $this->jobsTable();
        $failedTable = $this->failedJobsTable();

        $resolvedQueue = is_string($queue) && trim($queue) !== '' && trim($queue) !== 'all'
            ? trim($queue)
            : '';
        $trimmedSearch = is_string($search) ? trim($search) : '';
        $resolvedLimit = max(1, min(200, $limit));

        $hasJobsTable = Schema::connection($connection)->hasTable($jobsTable);
        $hasFailedTable = Schema::connection($connection)->hasTable($failedTable);

        $pendingCount = $hasJobsTable
            ? DB::connection($connection)->table($jobsTable)->count()
            : 0;
        $reservedCount = $hasJobsTable
            ? DB::connection($connection)->table($jobsTable)->whereNotNull('reserved_at')->count()
            : 0;
        $failedCount = $hasFailedTable
            ? DB::connection($connection)->table($failedTable)->count()
            : 0;

        $queueNames = [];
        if ($hasJobsTable) {
            foreach (DB::connection($connection)->table($jobsTable)->distinct()->pluck('queue') as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $queueNames[] = trim($item);
                }
            }
        }
        if ($hasFailedTable) {
            foreach (DB::connection($connection)->table($failedTable)->distinct()->pluck('queue') as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $queueNames[] = trim($item);
                }
            }
        }
        $queueOptions = array_values(array_unique($queueNames));
        sort($queueOptions);

        $rawFailedRows = [];
        if ($hasFailedTable) {
            $failedQuery = DB::connection($connection)->table($failedTable);
            if ($resolvedQueue !== '') {
                $failedQuery->where('queue', $resolvedQueue);
            }
            if ($trimmedSearch !== '') {
                $like = '%'.strtolower($trimmedSearch).'%';
                $failedQuery->where(static function (Builder $builder) use ($like): void {
                    $builder
                        ->whereRaw('LOWER(COALESCE(uuid, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(queue, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(payload, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(exception, \'\')) LIKE ?', [$like]);
                });
            }

            $rawFailedRows = $failedQuery
                ->orderByDesc('failed_at')
                ->orderByDesc('id')
                ->limit($resolvedLimit)
                ->get()
                ->all();
        }

        $rawPendingRows = [];
        if ($hasJobsTable) {
            $pendingQuery = DB::connection($connection)->table($jobsTable);
            if ($resolvedQueue !== '') {
                $pendingQuery->where('queue', $resolvedQueue);
            }
            if ($trimmedSearch !== '') {
                $like = '%'.strtolower($trimmedSearch).'%';
                $pendingQuery->where(static function (Builder $builder) use ($like): void {
                    $builder
                        ->whereRaw('LOWER(COALESCE(queue, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(payload, \'\')) LIKE ?', [$like]);
                });
            }

            $rawPendingRows = $pendingQuery
                ->orderBy('id')
                ->limit($resolvedLimit)
                ->get()
                ->all();
        }

        $parsedFailed = [];
        $parsedPending = [];
        $referencedTenantIds = [];

        foreach ($rawFailedRows as $row) {
            $payload = is_string($row->payload ?? null) ? $row->payload : '';
            $meta = $this->parseJobPayload($payload);
            if ($meta['tenant_id'] !== null) {
                $referencedTenantIds[] = $meta['tenant_id'];
            }
            $parsedFailed[] = ['row' => $row, 'meta' => $meta];
        }

        foreach ($rawPendingRows as $row) {
            $payload = is_string($row->payload ?? null) ? $row->payload : '';
            $meta = $this->parseJobPayload($payload);
            if ($meta['tenant_id'] !== null) {
                $referencedTenantIds[] = $meta['tenant_id'];
            }
            $parsedPending[] = ['row' => $row, 'meta' => $meta];
        }

        $tenantNames = $this->resolveTenantNames(array_values(array_unique($referencedTenantIds)));

        $failedJobs = [];
        foreach ($parsedFailed as $entry) {
            $row = $entry['row'];
            $meta = $entry['meta'];
            $exceptionRaw = is_string($row->exception ?? null) ? $row->exception : '';
            $failedAtRaw = is_string($row->failed_at ?? null) ? $row->failed_at : '';
            $tenantId = $meta['tenant_id'];

            $failedJobs[] = [
                'id' => is_numeric($row->id ?? null) ? (int) $row->id : 0,
                'uuid' => is_string($row->uuid ?? null) ? $row->uuid : '',
                'connection' => is_string($row->connection ?? null) ? $row->connection : 'database',
                'queue' => is_string($row->queue ?? null) ? $row->queue : 'default',
                'display_name' => $meta['display_name'],
                'short_name' => $meta['short_name'],
                'tenant_id' => $tenantId,
                'tenant_name' => $tenantId !== null ? ($tenantNames[$tenantId] ?? null) : null,
                'exception_summary' => $this->summarizeException($exceptionRaw),
                'exception_full' => Str::limit($exceptionRaw, 20000, "\n... (dipotong karena melebihi batas tampilan)"),
                'payload_meta' => $meta['safe_meta'],
                'failed_at' => $this->formatDateTimeString($failedAtRaw),
            ];
        }

        $pendingJobs = [];
        foreach ($parsedPending as $entry) {
            $row = $entry['row'];
            $meta = $entry['meta'];
            $tenantId = $meta['tenant_id'];
            $reservedAtRaw = is_numeric($row->reserved_at ?? null) ? (int) $row->reserved_at : null;
            $availableAtRaw = is_numeric($row->available_at ?? null) ? (int) $row->available_at : time();
            $createdAtRaw = is_numeric($row->created_at ?? null) ? (int) $row->created_at : time();

            $pendingJobs[] = [
                'id' => is_numeric($row->id ?? null) ? (int) $row->id : 0,
                'uuid' => $meta['uuid'],
                'queue' => is_string($row->queue ?? null) ? $row->queue : 'default',
                'display_name' => $meta['display_name'],
                'short_name' => $meta['short_name'],
                'tenant_id' => $tenantId,
                'tenant_name' => $tenantId !== null ? ($tenantNames[$tenantId] ?? null) : null,
                'attempts' => is_numeric($row->attempts ?? null) ? (int) $row->attempts : 0,
                'is_reserved' => $reservedAtRaw !== null,
                'reserved_at' => $reservedAtRaw !== null
                    ? CarbonImmutable::createFromTimestamp($reservedAtRaw)->toIso8601String()
                    : null,
                'available_at' => CarbonImmutable::createFromTimestamp($availableAtRaw)->toIso8601String(),
                'created_at' => CarbonImmutable::createFromTimestamp($createdAtRaw)->toIso8601String(),
            ];
        }

        return [
            'summary' => [
                'pending_count' => $pendingCount,
                'reserved_count' => $reservedCount,
                'failed_count' => $failedCount,
                'queues_count' => count($queueOptions),
                'queue_driver' => (string) config('queue.default', 'database'),
            ],
            'failed_jobs' => $failedJobs,
            'pending_jobs' => $pendingJobs,
            'queue_options' => $queueOptions,
            'filters' => [
                'queue' => $resolvedQueue,
                'search' => $trimmedSearch,
            ],
        ];
    }

    /**
     * Retries a single failed job by UUID and records an audit entry.
     *
     * @return array{retried: bool, message: string}
     */
    public function retryJob(string $uuid, ?User $actor = null): array
    {
        $row = $this->findFailedJobOrFail($uuid);
        $payload = is_string($row->payload ?? null) ? $row->payload : '';
        $meta = $this->parseJobPayload($payload);
        $queue = is_string($row->queue ?? null) ? $row->queue : 'default';
        $connection = is_string($row->connection ?? null) ? $row->connection : 'database';

        $wasTenancyInitialized = tenancy()->initialized;
        try {
            $exitCode = Artisan::call('queue:retry', ['id' => [$uuid]]);
        } finally {
            $this->endTenancyIfLeaked($wasTenancyInitialized);
        }
        if ($exitCode !== 0) {
            throw new RuntimeException('Gagal menjadwalkan ulang job gagal pada antrean.');
        }

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_QUEUE_RETRIED,
            auditableType: 'failed_job',
            auditableId: $uuid,
            auditableLabel: $meta['short_name'],
            summary: sprintf('Menjadwalkan ulang job gagal %s pada antrean %s.', $meta['short_name'], $queue),
            before: [
                'uuid' => $uuid,
                'connection' => $connection,
                'queue' => $queue,
                'display_name' => $meta['display_name'],
            ],
            after: [
                'status' => 'requeued',
            ],
            metadata: [
                'scope' => 'single',
                'queue' => $queue,
            ],
            tenantId: $meta['tenant_id'],
            actorUser: $actor,
        );

        return [
            'retried' => true,
            'message' => sprintf('Job %s berhasil dijadwalkan ulang ke antrean %s.', $meta['short_name'], $queue),
        ];
    }

    /**
     * Retries all failed jobs (optionally scoped to one queue) and records an audit entry.
     *
     * @return array{count: int, message: string}
     */
    public function retryAll(?string $queue = null, ?User $actor = null): array
    {
        $connection = $this->centralConnection();
        $failedTable = $this->failedJobsTable();

        if (! Schema::connection($connection)->hasTable($failedTable)) {
            return [
                'count' => 0,
                'message' => 'Tidak ada job gagal yang tersedia untuk dijadwalkan ulang.',
            ];
        }

        $resolvedQueue = is_string($queue) && trim($queue) !== '' && trim($queue) !== 'all'
            ? trim($queue)
            : null;

        $query = DB::connection($connection)->table($failedTable);
        if ($resolvedQueue !== null) {
            $query->where('queue', $resolvedQueue);
        }

        $uuids = $query
            ->orderBy('id')
            ->pluck('uuid')
            ->filter(static fn (mixed $item): bool => is_string($item) && $item !== '')
            ->values()
            ->all();

        if ($uuids === []) {
            return [
                'count' => 0,
                'message' => 'Tidak ada job gagal yang cocok untuk dijadwalkan ulang.',
            ];
        }

        $wasTenancyInitialized = tenancy()->initialized;
        try {
            $exitCode = Artisan::call('queue:retry', ['id' => $uuids]);
        } finally {
            $this->endTenancyIfLeaked($wasTenancyInitialized);
        }
        if ($exitCode !== 0) {
            throw new RuntimeException('Gagal menjadwalkan ulang seluruh job gagal.');
        }

        $count = count($uuids);
        $scopeLabel = $resolvedQueue !== null ? "antrean {$resolvedQueue}" : 'semua antrean';

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_QUEUE_RETRIED,
            auditableType: 'failed_job',
            auditableId: $resolvedQueue ?? 'all',
            auditableLabel: $scopeLabel,
            summary: sprintf('Menjadwalkan ulang %d job gagal pada %s.', $count, $scopeLabel),
            before: [
                'failed_count' => $count,
                'queue' => $resolvedQueue ?? 'all',
            ],
            after: [
                'status' => 'requeued',
                'requeued_count' => $count,
            ],
            metadata: [
                'scope' => 'bulk',
                'queue' => $resolvedQueue ?? 'all',
                'uuids' => array_slice($uuids, 0, 50),
            ],
            actorUser: $actor,
        );

        return [
            'count' => $count,
            'message' => sprintf('%d job gagal pada %s berhasil dijadwalkan ulang.', $count, $scopeLabel),
        ];
    }

    /**
     * Permanently deletes a single failed job entry and records an audit entry.
     *
     * @return array{deleted: bool, message: string}
     */
    public function deleteFailedJob(string $uuid, ?User $actor = null): array
    {
        $row = $this->findFailedJobOrFail($uuid);
        $payload = is_string($row->payload ?? null) ? $row->payload : '';
        $meta = $this->parseJobPayload($payload);
        $queue = is_string($row->queue ?? null) ? $row->queue : 'default';
        $connection = is_string($row->connection ?? null) ? $row->connection : 'database';

        DB::connection($this->centralConnection())
            ->table($this->failedJobsTable())
            ->where('uuid', $uuid)
            ->delete();

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_QUEUE_DELETED,
            auditableType: 'failed_job',
            auditableId: $uuid,
            auditableLabel: $meta['short_name'],
            summary: sprintf('Menghapus catatan job gagal %s dari antrean %s.', $meta['short_name'], $queue),
            before: [
                'uuid' => $uuid,
                'connection' => $connection,
                'queue' => $queue,
                'display_name' => $meta['display_name'],
            ],
            after: null,
            metadata: [
                'scope' => 'single',
                'queue' => $queue,
            ],
            tenantId: $meta['tenant_id'],
            actorUser: $actor,
        );

        return [
            'deleted' => true,
            'message' => sprintf('Catatan job gagal %s berhasil dihapus.', $meta['short_name']),
        ];
    }

    /**
     * Flushes failed jobs (optionally scoped to one queue) and records an audit entry.
     *
     * @return array{count: int, message: string}
     */
    public function flushFailedJobs(?string $queue = null, ?User $actor = null): array
    {
        $connection = $this->centralConnection();
        $failedTable = $this->failedJobsTable();

        if (! Schema::connection($connection)->hasTable($failedTable)) {
            return [
                'count' => 0,
                'message' => 'Tidak ada catatan job gagal untuk dikosongkan.',
            ];
        }

        $resolvedQueue = is_string($queue) && trim($queue) !== '' && trim($queue) !== 'all'
            ? trim($queue)
            : null;

        $query = DB::connection($connection)->table($failedTable);
        if ($resolvedQueue !== null) {
            $query->where('queue', $resolvedQueue);
        }

        $count = (clone $query)->count();
        if ($count === 0) {
            return [
                'count' => 0,
                'message' => 'Tidak ada catatan job gagal yang cocok untuk dikosongkan.',
            ];
        }

        $query->delete();

        $scopeLabel = $resolvedQueue !== null ? "antrean {$resolvedQueue}" : 'semua antrean';

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_QUEUE_DELETED,
            auditableType: 'failed_job',
            auditableId: $resolvedQueue ?? 'all',
            auditableLabel: $scopeLabel,
            summary: sprintf('Mengosongkan %d catatan job gagal pada %s.', $count, $scopeLabel),
            before: [
                'failed_count' => $count,
                'queue' => $resolvedQueue ?? 'all',
            ],
            after: [
                'failed_count' => 0,
            ],
            metadata: [
                'scope' => 'flush',
                'queue' => $resolvedQueue ?? 'all',
            ],
            actorUser: $actor,
        );

        return [
            'count' => $count,
            'message' => sprintf('%d catatan job gagal pada %s berhasil dikosongkan.', $count, $scopeLabel),
        ];
    }

    private function endTenancyIfLeaked(bool $wasInitializedBefore): void
    {
        if ($wasInitializedBefore) {
            return;
        }

        // QueueTenancyBootstrapper initializes tenancy on JobRetryRequested without reverting.
        if (tenancy()->initialized) {
            tenancy()->end();
        }
    }

    private function findFailedJobOrFail(string $uuid): object
    {
        $connection = $this->centralConnection();
        $failedTable = $this->failedJobsTable();

        if (! Schema::connection($connection)->hasTable($failedTable)) {
            throw new NotFoundHttpException("Catatan job gagal [{$uuid}] tidak ditemukan.");
        }

        $row = DB::connection($connection)
            ->table($failedTable)
            ->where('uuid', $uuid)
            ->first();

        if ($row === null) {
            throw new NotFoundHttpException("Catatan job gagal [{$uuid}] tidak ditemukan.");
        }

        return $row;
    }

    /**
     * Parses Laravel queue JSON payload safely without invoking PHP unserialize().
     *
     * @return array{
     *     display_name: string,
     *     short_name: string,
     *     uuid: string|null,
     *     tenant_id: string|null,
     *     safe_meta: array<string, mixed>,
     * }
     */
    private function parseJobPayload(string $rawPayload): array
    {
        $decoded = json_decode($rawPayload, true);

        if (! is_array($decoded)) {
            return [
                'display_name' => 'Unknown Job',
                'short_name' => 'Unknown Job',
                'uuid' => null,
                'tenant_id' => null,
                'safe_meta' => [],
            ];
        }

        $displayName = 'Unknown Job';
        if (is_string($decoded['displayName'] ?? null) && trim($decoded['displayName']) !== '') {
            $displayName = trim($decoded['displayName']);
        } elseif (is_string($decoded['job'] ?? null) && trim($decoded['job']) !== '') {
            $displayName = trim($decoded['job']);
        }

        $shortName = class_basename($displayName);
        if ($shortName === '') {
            $shortName = $displayName;
        }

        $uuid = is_string($decoded['uuid'] ?? null) && trim($decoded['uuid']) !== ''
            ? trim($decoded['uuid'])
            : null;

        $tenantId = is_string($decoded['tenant_id'] ?? null) && trim($decoded['tenant_id']) !== ''
            ? trim($decoded['tenant_id'])
            : null;

        $safeMeta = [
            'display_name' => $displayName,
            'job_handler' => is_string($decoded['job'] ?? null) ? $decoded['job'] : null,
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'max_tries' => is_numeric($decoded['maxTries'] ?? null) ? (int) $decoded['maxTries'] : null,
            'timeout' => is_numeric($decoded['timeout'] ?? null) ? (int) $decoded['timeout'] : null,
            'backoff' => is_scalar($decoded['backoff'] ?? null) ? $decoded['backoff'] : null,
        ];

        $commandName = is_array($decoded['data'] ?? null) && is_string($decoded['data']['commandName'] ?? null)
            ? $decoded['data']['commandName']
            : null;
        if ($commandName !== null) {
            $safeMeta['command_name'] = $commandName;
        }

        return [
            'display_name' => $displayName,
            'short_name' => $shortName,
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'safe_meta' => array_filter($safeMeta, static fn (mixed $value): bool => $value !== null),
        ];
    }

    private function summarizeException(string $exception): string
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($exception));
        if (! is_array($lines)) {
            return 'Tidak ada rincian error.';
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                return Str::limit($trimmed, 240);
            }
        }

        return 'Tidak ada rincian error.';
    }

    private function formatDateTimeString(string $raw): string
    {
        if (trim($raw) === '') {
            return now()->toIso8601String();
        }

        try {
            return CarbonImmutable::parse($raw)->toIso8601String();
        } catch (\Throwable) {
            return $raw;
        }
    }

    /**
     * @param  array<int, string>  $tenantIds
     * @return array<string, string>
     */
    private function resolveTenantNames(array $tenantIds): array
    {
        if ($tenantIds === []) {
            return [];
        }

        $names = [];
        foreach (Tenant::query()->whereIn('id', $tenantIds)->get(['id', 'name']) as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }
            $names[(string) $tenant->getTenantKey()] = $tenant->name;
        }

        return $names;
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    private function jobsTable(): string
    {
        return (string) config('queue.connections.database.table', 'jobs');
    }

    private function failedJobsTable(): string
    {
        return (string) config('queue.failed.table', 'failed_jobs');
    }
}
