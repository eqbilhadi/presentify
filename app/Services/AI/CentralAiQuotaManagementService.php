<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\CentralAuditTrail;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Central\CentralAuditTrailService;
use App\Services\Central\Dashboard\AiAnalyticsDashboardService;
use App\Services\Dashboard\DashboardCacheService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CentralAiQuotaManagementService
{
    /** @var array<int, string> */
    public const VALID_FEATURES = [
        AiUsageLog::FEATURE_FRAUD_SCORING,
        AiUsageLog::FEATURE_OCR_DOCUMENT,
        AiUsageLog::FEATURE_COMMAND_BAR,
        AiUsageLog::FEATURE_POLICY_DRAFT,
    ];

    /** @var array<int, string> */
    public const VALID_STATUSES = [
        AiUsageLog::STATUS_SUCCESS,
        AiUsageLog::STATUS_FAILED,
        AiUsageLog::STATUS_QUOTA_EXCEEDED,
    ];

    public function __construct(
        private readonly CentralAuditTrailService $auditTrailService,
        private readonly DashboardCacheService $dashboardCacheService,
    ) {}

    public function normalizePeriodMonth(?string $periodMonth = null): string
    {
        if (is_string($periodMonth) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($periodMonth)) === 1) {
            return trim($periodMonth);
        }

        return now()->format('Y-m');
    }

    /**
     * Aggregates monthly AI quota usage, per-tenant status, and usage logs from Central DB.
     *
     * @return array{
     *     period_month: string,
     *     available_months: array<int, string>,
     *     default_monthly_token_limit: int,
     *     active_driver: string,
     *     summary: array{
     *         total_tenants: int,
     *         ai_enabled_tenants: int,
     *         near_or_over_limit_tenants: int,
     *         total_tokens_used: int,
     *         total_token_limit: int,
     *         total_requests: int,
     *         success_requests: int,
     *         failed_requests: int,
     *         quota_exceeded_requests: int,
     *     },
     *     feature_breakdown: array<int, array{
     *         feature: string,
     *         requests: int,
     *         tokens: int,
     *         avg_latency_ms: int,
     *     }>,
     *     tenants: array<int, array{
     *         tenant_id: string,
     *         name: string,
     *         slug: string,
     *         is_active: bool,
     *         contact_email: string|null,
     *         period_month: string,
     *         has_quota_record: bool,
     *         monthly_token_limit: int,
     *         tokens_used: int,
     *         remaining_tokens: int,
     *         usage_percent: float,
     *         is_enabled: bool,
     *         requests_count: int,
     *         failed_count: int,
     *         last_used_at: string|null,
     *     }>,
     *     logs: array<int, array{
     *         id: int,
     *         tenant_id: string,
     *         tenant_name: string,
     *         tenant_slug: string|null,
     *         user_id: int|null,
     *         user_name: string|null,
     *         feature: string,
     *         model: string,
     *         prompt_tokens: int,
     *         completion_tokens: int,
     *         total_tokens: int,
     *         latency_ms: int,
     *         status: string,
     *         error_message: string|null,
     *         created_at: string|null,
     *     }>,
     *     tenant_options: array<int, array{id: string, name: string, slug: string}>,
     *     filters: array{
     *         period_month: string,
     *         search: string,
     *         log_tenant_id: string,
     *         log_feature: string,
     *         log_status: string,
     *     },
     * }
     */
    public function getWorkspaceData(
        ?string $periodMonth = null,
        ?string $search = null,
        ?string $logTenantId = null,
        ?string $logFeature = null,
        ?string $logStatus = null,
        int $logLimit = 50,
    ): array {
        $resolvedPeriod = $this->normalizePeriodMonth($periodMonth);
        $defaultLimit = max(0, (int) config('ai.default_monthly_token_limit', 500000));
        $activeDriver = strtolower(trim((string) config('ai.default', 'mock')));
        $trimmedSearch = is_string($search) ? trim($search) : '';
        $resolvedLogTenantId = is_string($logTenantId) && trim($logTenantId) !== '' && trim($logTenantId) !== 'all'
            ? trim($logTenantId)
            : '';
        $resolvedLogFeature = is_string($logFeature) && in_array($logFeature, self::VALID_FEATURES, true)
            ? $logFeature
            : '';
        $resolvedLogStatus = is_string($logStatus) && in_array($logStatus, self::VALID_STATUSES, true)
            ? $logStatus
            : '';
        $resolvedLogLimit = max(1, min(200, $logLimit));

        [$periodStart, $periodEnd] = $this->resolvePeriodRange($resolvedPeriod);

        $allTenants = Tenant::query()
            ->orderBy('name')
            ->get();

        /** @var Collection<string, AiQuota> $quotasByTenant */
        $quotasByTenant = AiQuota::query()
            ->where('period_month', $resolvedPeriod)
            ->get()
            ->keyBy('tenant_id');

        $periodLogs = AiUsageLog::query()
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->get([
                'id',
                'tenant_id',
                'feature',
                'prompt_tokens',
                'completion_tokens',
                'latency_ms',
                'status',
                'created_at',
            ]);

        /** @var array<string, array{requests: int, failed: int, last_used_at: string|null}> $logStatsByTenant */
        $logStatsByTenant = [];
        /** @var array<string, array{requests: int, tokens: int, latency_sum: int}> $featureAccumulator */
        $featureAccumulator = [];
        foreach (self::VALID_FEATURES as $featureKey) {
            $featureAccumulator[$featureKey] = [
                'requests' => 0,
                'tokens' => 0,
                'latency_sum' => 0,
            ];
        }

        $totalRequests = 0;
        $successRequests = 0;
        $failedRequests = 0;
        $quotaExceededRequests = 0;

        foreach ($periodLogs as $log) {
            $totalRequests++;
            if ($log->status === AiUsageLog::STATUS_SUCCESS) {
                $successRequests++;
            } elseif ($log->status === AiUsageLog::STATUS_FAILED) {
                $failedRequests++;
            } elseif ($log->status === AiUsageLog::STATUS_QUOTA_EXCEEDED) {
                $quotaExceededRequests++;
            }

            $tenantId = $log->tenant_id;
            if (! isset($logStatsByTenant[$tenantId])) {
                $logStatsByTenant[$tenantId] = [
                    'requests' => 0,
                    'failed' => 0,
                    'last_used_at' => null,
                ];
            }

            $logStatsByTenant[$tenantId]['requests']++;
            if ($log->status !== AiUsageLog::STATUS_SUCCESS) {
                $logStatsByTenant[$tenantId]['failed']++;
            }

            $createdIso = $log->created_at?->toIso8601String();
            if ($createdIso !== null) {
                $previous = $logStatsByTenant[$tenantId]['last_used_at'];
                if ($previous === null || $createdIso > $previous) {
                    $logStatsByTenant[$tenantId]['last_used_at'] = $createdIso;
                }
            }

            if (isset($featureAccumulator[$log->feature])) {
                $featureAccumulator[$log->feature]['requests']++;
                $featureAccumulator[$log->feature]['tokens'] += $log->prompt_tokens + $log->completion_tokens;
                $featureAccumulator[$log->feature]['latency_sum'] += $log->latency_ms;
            }
        }

        $aiEnabledTenants = 0;
        $nearOrOverLimitTenants = 0;
        $totalTokensUsed = 0;
        $totalTokenLimit = 0;

        $tenantRows = [];
        $tenantOptions = [];

        foreach ($allTenants as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenantId = (string) $tenant->getTenantKey();
            $tenantOptions[] = [
                'id' => $tenantId,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
            ];

            $quota = $quotasByTenant->get($tenantId);
            $hasQuotaRecord = $quota instanceof AiQuota;
            $limit = $hasQuotaRecord ? $quota->monthly_token_limit : $defaultLimit;
            $used = $hasQuotaRecord ? $quota->tokens_used : 0;
            $isEnabled = $hasQuotaRecord ? $quota->is_enabled : true;
            $remaining = max(0, $limit - $used);
            $usagePercent = $limit > 0
                ? round(($used / $limit) * 100, 1)
                : ($used > 0 ? 100.0 : 0.0);

            if ($isEnabled) {
                $aiEnabledTenants++;
                $totalTokenLimit += $limit;
            }

            if ($isEnabled && ($usagePercent >= 80.0 || $limit === 0)) {
                $nearOrOverLimitTenants++;
            }

            $totalTokensUsed += $used;

            if ($trimmedSearch !== '') {
                $needle = strtolower($trimmedSearch);
                $haystack = strtolower(implode(' ', [
                    $tenant->name,
                    $tenant->slug,
                    (string) ($tenant->contact_email ?? ''),
                ]));

                if (! str_contains($haystack, $needle)) {
                    continue;
                }
            }

            $stats = $logStatsByTenant[$tenantId] ?? [
                'requests' => 0,
                'failed' => 0,
                'last_used_at' => null,
            ];

            $tenantRows[] = [
                'tenant_id' => $tenantId,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'is_active' => $tenant->is_active,
                'contact_email' => $tenant->contact_email,
                'period_month' => $resolvedPeriod,
                'has_quota_record' => $hasQuotaRecord,
                'monthly_token_limit' => $limit,
                'tokens_used' => $used,
                'remaining_tokens' => $remaining,
                'usage_percent' => $usagePercent,
                'is_enabled' => $isEnabled,
                'requests_count' => $stats['requests'],
                'failed_count' => $stats['failed'],
                'last_used_at' => $stats['last_used_at'],
            ];
        }

        usort($tenantRows, static function (array $a, array $b): int {
            if ($a['tokens_used'] !== $b['tokens_used']) {
                return $b['tokens_used'] <=> $a['tokens_used'];
            }

            return strcmp($a['name'], $b['name']);
        });

        $logsQuery = AiUsageLog::query()
            ->with(['tenant', 'user:id,name,email'])
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->latest('id');

        if ($resolvedLogTenantId !== '') {
            $logsQuery->where('tenant_id', $resolvedLogTenantId);
        }

        if ($resolvedLogFeature !== '') {
            $logsQuery->where('feature', $resolvedLogFeature);
        }

        if ($resolvedLogStatus !== '') {
            $logsQuery->where('status', $resolvedLogStatus);
        }

        $logs = $logsQuery
            ->limit($resolvedLogLimit)
            ->get()
            ->map(static function (AiUsageLog $log): array {
                $tenant = $log->tenant;
                $user = $log->user;

                return [
                    'id' => $log->id,
                    'tenant_id' => $log->tenant_id,
                    'tenant_name' => $tenant instanceof Tenant ? $tenant->name : $log->tenant_id,
                    'tenant_slug' => $tenant instanceof Tenant ? $tenant->slug : null,
                    'user_id' => $log->user_id,
                    'user_name' => $user instanceof User ? $user->name : null,
                    'feature' => $log->feature,
                    'model' => $log->model,
                    'prompt_tokens' => $log->prompt_tokens,
                    'completion_tokens' => $log->completion_tokens,
                    'total_tokens' => $log->totalTokens(),
                    'latency_ms' => $log->latency_ms,
                    'status' => $log->status,
                    'error_message' => $log->error_message,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $featureBreakdown = [];
        foreach (self::VALID_FEATURES as $featureKey) {
            $item = $featureAccumulator[$featureKey];
            $featureBreakdown[] = [
                'feature' => $featureKey,
                'requests' => $item['requests'],
                'tokens' => $item['tokens'],
                'avg_latency_ms' => $item['requests'] > 0
                    ? (int) round($item['latency_sum'] / $item['requests'])
                    : 0,
            ];
        }

        $availableMonths = $this->resolveAvailableMonths($resolvedPeriod);

        return [
            'period_month' => $resolvedPeriod,
            'available_months' => $availableMonths,
            'default_monthly_token_limit' => $defaultLimit,
            'active_driver' => $activeDriver,
            'summary' => [
                'total_tenants' => $allTenants->count(),
                'ai_enabled_tenants' => $aiEnabledTenants,
                'near_or_over_limit_tenants' => $nearOrOverLimitTenants,
                'total_tokens_used' => $totalTokensUsed,
                'total_token_limit' => $totalTokenLimit,
                'total_requests' => $totalRequests,
                'success_requests' => $successRequests,
                'failed_requests' => $failedRequests,
                'quota_exceeded_requests' => $quotaExceededRequests,
            ],
            'feature_breakdown' => $featureBreakdown,
            'tenants' => $tenantRows,
            'logs' => $logs,
            'tenant_options' => $tenantOptions,
            'filters' => [
                'period_month' => $resolvedPeriod,
                'search' => $trimmedSearch,
                'log_tenant_id' => $resolvedLogTenantId,
                'log_feature' => $resolvedLogFeature,
                'log_status' => $resolvedLogStatus,
            ],
        ];
    }

    /**
     * Updates or creates a tenant's AI quota settings for the specified month in Central DB.
     *
     * @param  array{
     *     period_month?: string|null,
     *     monthly_token_limit: int,
     *     is_enabled: bool,
     *     reset_usage?: bool,
     *     tokens_used?: int|null,
     * }  $data
     */
    public function updateTenantQuota(Tenant $tenant, array $data): AiQuota
    {
        $periodMonth = $this->normalizePeriodMonth($data['period_month'] ?? null);
        $monthlyLimit = max(0, $data['monthly_token_limit']);
        $isEnabled = $data['is_enabled'];
        $resetUsage = (bool) ($data['reset_usage'] ?? false);
        $explicitTokensUsed = array_key_exists('tokens_used', $data) && $data['tokens_used'] !== null
            ? max(0, $data['tokens_used'])
            : null;

        $tenantKey = (string) $tenant->getTenantKey();
        $existingQuota = AiQuota::query()
            ->where('tenant_id', $tenantKey)
            ->where('period_month', $periodMonth)
            ->first();

        $before = $existingQuota instanceof AiQuota ? [
            'period_month' => $existingQuota->period_month,
            'monthly_token_limit' => $existingQuota->monthly_token_limit,
            'tokens_used' => $existingQuota->tokens_used,
            'is_enabled' => $existingQuota->is_enabled,
        ] : null;

        $updatedQuota = DB::transaction(function () use (
            $tenantKey,
            $periodMonth,
            $monthlyLimit,
            $isEnabled,
            $resetUsage,
            $explicitTokensUsed,
        ): AiQuota {
            $quota = AiQuota::query()->firstOrCreate(
                [
                    'tenant_id' => $tenantKey,
                    'period_month' => $periodMonth,
                ],
                [
                    'monthly_token_limit' => $monthlyLimit,
                    'tokens_used' => 0,
                    'is_enabled' => $isEnabled,
                ],
            );

            $updates = [
                'monthly_token_limit' => $monthlyLimit,
                'is_enabled' => $isEnabled,
            ];

            if ($resetUsage) {
                $updates['tokens_used'] = 0;
            } elseif ($explicitTokensUsed !== null) {
                $updates['tokens_used'] = $explicitTokensUsed;
            }

            $quota->update($updates);

            return $quota->refresh();
        });

        $this->auditTrailService->record(
            action: CentralAuditTrail::ACTION_AI_QUOTA_UPDATED,
            auditableType: AiQuota::class,
            auditableId: (string) $updatedQuota->id,
            auditableLabel: "{$tenant->name} ({$periodMonth})",
            summary: sprintf(
                'Memperbarui kuota AI "%s" periode %s (batas %d token, status %s%s).',
                $tenant->name,
                $periodMonth,
                $updatedQuota->monthly_token_limit,
                $updatedQuota->is_enabled ? 'aktif' : 'nonaktif',
                $resetUsage ? ', pemakaian direset' : '',
            ),
            before: $before,
            after: [
                'period_month' => $updatedQuota->period_month,
                'monthly_token_limit' => $updatedQuota->monthly_token_limit,
                'tokens_used' => $updatedQuota->tokens_used,
                'is_enabled' => $updatedQuota->is_enabled,
            ],
            metadata: [
                'reset_usage' => $resetUsage,
            ],
            tenantId: $tenantKey,
        );

        $this->dashboardCacheService->invalidate(AiAnalyticsDashboardService::CACHE_SECTION, 'central');

        return $updatedQuota;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolvePeriodRange(string $periodMonth): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $periodMonth);
        if (! $start instanceof CarbonImmutable) {
            $start = CarbonImmutable::now()->startOfMonth();
        } else {
            $start = $start->startOfMonth();
        }

        return [$start, $start->endOfMonth()];
    }

    /**
     * @return array<int, string>
     */
    private function resolveAvailableMonths(string $selectedPeriod): array
    {
        $months = AiQuota::query()
            ->distinct()
            ->pluck('period_month')
            ->filter(static fn (mixed $value): bool => is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1)
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();

        $months[] = now()->format('Y-m');
        $months[] = $selectedPeriod;

        $unique = array_values(array_unique($months));
        rsort($unique);

        return $unique;
    }
}
