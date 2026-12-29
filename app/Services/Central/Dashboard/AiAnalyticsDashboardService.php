<?php

declare(strict_types=1);

namespace App\Services\Central\Dashboard;

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\Tenant;
use App\Services\Dashboard\DashboardCacheService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class AiAnalyticsDashboardService
{
    public const CACHE_SECTION = 'central.ai_analytics';

    public const RANGE_7D = '7d';

    public const RANGE_14D = '14d';

    public const RANGE_30D = '30d';

    /** @var array<string, int> */
    private const RANGE_DAYS = [
        self::RANGE_7D => 7,
        self::RANGE_14D => 14,
        self::RANGE_30D => 30,
    ];

    /** @var array<string, string> */
    public const FEATURE_LABELS = [
        AiUsageLog::FEATURE_COMMAND_BAR => 'Command Bar',
        AiUsageLog::FEATURE_POLICY_DRAFT => 'Draf Kebijakan',
        AiUsageLog::FEATURE_OCR_DOCUMENT => 'OCR Surat',
        AiUsageLog::FEATURE_FRAUD_SCORING => 'Fraud Scoring',
    ];

    /** @var array<int, string> */
    private const MONTH_SHORT_ID = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    public function __construct(
        private readonly DashboardCacheService $dashboardCacheService,
    ) {}

    /**
     * @return '7d'|'14d'|'30d'
     */
    public function normalizeRange(?string $range): string
    {
        return match ($range) {
            self::RANGE_7D => self::RANGE_7D,
            self::RANGE_14D => self::RANGE_14D,
            default => self::RANGE_30D,
        };
    }

    /**
     * Aggregates AI quota health, usage trends, feature breakdown, driver latency, and error logs from Central DB.
     *
     * @return array{
     *     range: '7d'|'14d'|'30d',
     *     period_month: string,
     *     active_driver: string,
     *     default_monthly_token_limit: int,
     *     metrics: array{
     *         total_requests: int,
     *         success_requests: int,
     *         total_tokens: int,
     *         prompt_tokens: int,
     *         completion_tokens: int,
     *         tenants_over_85_count: int,
     *         error_and_rate_limit_count: int,
     *         failed_requests_count: int,
     *         quota_exceeded_count: int,
     *         avg_latency_ms: int,
     *     },
     *     daily_usage_series: array<int, array{
     *         date: string,
     *         label: string,
     *         requests: int,
     *         tokens: int,
     *         errors: int,
     *     }>,
     *     feature_breakdown: array<int, array{
     *         feature: string,
     *         label: string,
     *         requests: int,
     *         tokens: int,
     *         share_percent: float,
     *         avg_latency_ms: int,
     *         errors: int,
     *     }>,
     *     driver_latency: array<int, array{
     *         driver: string,
     *         label: string,
     *         requests: int,
     *         avg_latency_ms: int,
     *         error_rate_percent: float,
     *     }>,
     *     top_consuming_tenants: array<int, array{
     *         tenant_id: string,
     *         name: string,
     *         slug: string,
     *         period_month: string,
     *         tokens_used: int,
     *         monthly_token_limit: int,
     *         remaining_tokens: int,
     *         usage_percent: float,
     *         is_enabled: bool,
     *         requests_in_range: int,
     *         errors_in_range: int,
     *     }>,
     *     recent_error_logs: array<int, array{
     *         id: int,
     *         tenant_id: string,
     *         tenant_name: string,
     *         feature: string,
     *         feature_label: string,
     *         model: string,
     *         status: string,
     *         latency_ms: int,
     *         error_message: string|null,
     *         created_at: string|null,
     *     }>,
     * }
     */
    public function getDashboardData(?string $range = null, bool $forceRefresh = false): array
    {
        $normalizedRange = $this->normalizeRange($range);

        return $this->dashboardCacheService->remember(
            section: self::CACHE_SECTION,
            params: ['range' => $normalizedRange],
            ttlSeconds: DashboardCacheService::TTL_ANALYTICS,
            resolver: fn (): array => $this->computeDashboardData($normalizedRange),
            forceRefresh: $forceRefresh,
            contextOverride: 'central',
        );
    }

    /**
     * @param  '7d'|'14d'|'30d'  $normalizedRange
     * @return array{
     *     range: '7d'|'14d'|'30d',
     *     period_month: string,
     *     active_driver: string,
     *     default_monthly_token_limit: int,
     *     metrics: array{
     *         total_requests: int,
     *         success_requests: int,
     *         total_tokens: int,
     *         prompt_tokens: int,
     *         completion_tokens: int,
     *         tenants_over_85_count: int,
     *         error_and_rate_limit_count: int,
     *         failed_requests_count: int,
     *         quota_exceeded_count: int,
     *         avg_latency_ms: int,
     *     },
     *     daily_usage_series: array<int, array{
     *         date: string,
     *         label: string,
     *         requests: int,
     *         tokens: int,
     *         errors: int,
     *     }>,
     *     feature_breakdown: array<int, array{
     *         feature: string,
     *         label: string,
     *         requests: int,
     *         tokens: int,
     *         share_percent: float,
     *         avg_latency_ms: int,
     *         errors: int,
     *     }>,
     *     driver_latency: array<int, array{
     *         driver: string,
     *         label: string,
     *         requests: int,
     *         avg_latency_ms: int,
     *         error_rate_percent: float,
     *     }>,
     *     top_consuming_tenants: array<int, array{
     *         tenant_id: string,
     *         name: string,
     *         slug: string,
     *         period_month: string,
     *         tokens_used: int,
     *         monthly_token_limit: int,
     *         remaining_tokens: int,
     *         usage_percent: float,
     *         is_enabled: bool,
     *         requests_in_range: int,
     *         errors_in_range: int,
     *     }>,
     *     recent_error_logs: array<int, array{
     *         id: int,
     *         tenant_id: string,
     *         tenant_name: string,
     *         feature: string,
     *         feature_label: string,
     *         model: string,
     *         status: string,
     *         latency_ms: int,
     *         error_message: string|null,
     *         created_at: string|null,
     *     }>,
     * }
     */
    private function computeDashboardData(string $normalizedRange): array
    {
        $now = CarbonImmutable::now();
        $days = self::RANGE_DAYS[$normalizedRange];
        $rangeStart = $now->subDays($days - 1)->startOfDay();
        $rangeEnd = $now->endOfDay();

        $periodMonth = $now->format('Y-m');
        $activeDriver = strtolower(trim((string) config('ai.default', 'mock')));
        $defaultLimit = max(0, (int) config('ai.default_monthly_token_limit', 500000));

        $allTenants = Tenant::query()
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'is_active']);

        /** @var array<string, Tenant> $tenantsById */
        $tenantsById = [];
        foreach ($allTenants as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenantsById[(string) $tenant->getTenantKey()] = $tenant;
        }

        /** @var Collection<string, AiQuota> $quotasByTenant */
        $quotasByTenant = AiQuota::query()
            ->where('period_month', $periodMonth)
            ->get()
            ->keyBy('tenant_id');

        $logsInRange = AiUsageLog::query()
            ->whereBetween('created_at', [$rangeStart, $rangeEnd])
            ->orderByDesc('id')
            ->get([
                'id',
                'tenant_id',
                'feature',
                'model',
                'prompt_tokens',
                'completion_tokens',
                'latency_ms',
                'status',
                'error_message',
                'created_at',
            ]);

        /** @var array<string, array{date: string, label: string, requests: int, tokens: int, errors: int}> $dailyBuckets */
        $dailyBuckets = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $now->subDays($i);
            $dateKey = $day->format('Y-m-d');
            $monthLabel = self::MONTH_SHORT_ID[$day->month] ?? $day->format('M');

            $dailyBuckets[$dateKey] = [
                'date' => $dateKey,
                'label' => $day->format('d').' '.$monthLabel,
                'requests' => 0,
                'tokens' => 0,
                'errors' => 0,
            ];
        }

        /** @var array<string, array{requests: int, tokens: int, latency_sum: int, errors: int}> $featureStats */
        $featureStats = [];
        foreach (array_keys(self::FEATURE_LABELS) as $featureKey) {
            $featureStats[$featureKey] = [
                'requests' => 0,
                'tokens' => 0,
                'latency_sum' => 0,
                'errors' => 0,
            ];
        }

        /** @var array<string, array{label: string, requests: int, latency_sum: int, errors: int}> $driverStats */
        $driverStats = [];
        /** @var array<string, array{requests: int, errors: int}> $tenantRangeStats */
        $tenantRangeStats = [];
        $recentErrorLogs = [];

        $totalRequests = 0;
        $successRequests = 0;
        $promptTokens = 0;
        $completionTokens = 0;
        $failedRequestsCount = 0;
        $quotaExceededCount = 0;
        $totalLatencyMs = 0;

        foreach ($logsInRange as $log) {
            $totalRequests++;
            $tokens = $log->prompt_tokens + $log->completion_tokens;
            $promptTokens += $log->prompt_tokens;
            $completionTokens += $log->completion_tokens;
            $totalLatencyMs += $log->latency_ms;

            $isError = $log->status !== AiUsageLog::STATUS_SUCCESS;
            if ($log->status === AiUsageLog::STATUS_SUCCESS) {
                $successRequests++;
            } elseif ($log->status === AiUsageLog::STATUS_QUOTA_EXCEEDED) {
                $quotaExceededCount++;
            } else {
                $failedRequestsCount++;
            }

            $dateKey = $log->created_at?->format('Y-m-d');
            if ($dateKey !== null && isset($dailyBuckets[$dateKey])) {
                $dailyBuckets[$dateKey]['requests']++;
                $dailyBuckets[$dateKey]['tokens'] += $tokens;
                if ($isError) {
                    $dailyBuckets[$dateKey]['errors']++;
                }
            }

            $feature = $log->feature;
            if (! isset($featureStats[$feature])) {
                $featureStats[$feature] = [
                    'requests' => 0,
                    'tokens' => 0,
                    'latency_sum' => 0,
                    'errors' => 0,
                ];
            }
            $featureStats[$feature]['requests']++;
            $featureStats[$feature]['tokens'] += $tokens;
            $featureStats[$feature]['latency_sum'] += $log->latency_ms;
            if ($isError) {
                $featureStats[$feature]['errors']++;
            }

            [$driverKey, $driverLabel] = $this->resolveDriverFromModel($log->model);
            if (! isset($driverStats[$driverKey])) {
                $driverStats[$driverKey] = [
                    'label' => $driverLabel,
                    'requests' => 0,
                    'latency_sum' => 0,
                    'errors' => 0,
                ];
            }
            $driverStats[$driverKey]['requests']++;
            $driverStats[$driverKey]['latency_sum'] += $log->latency_ms;
            if ($isError) {
                $driverStats[$driverKey]['errors']++;
            }

            $tenantId = $log->tenant_id;
            if (! isset($tenantRangeStats[$tenantId])) {
                $tenantRangeStats[$tenantId] = ['requests' => 0, 'errors' => 0];
            }
            $tenantRangeStats[$tenantId]['requests']++;
            if ($isError) {
                $tenantRangeStats[$tenantId]['errors']++;
            }

            if ($isError && count($recentErrorLogs) < 20) {
                $tenant = $tenantsById[$tenantId] ?? null;
                $recentErrorLogs[] = [
                    'id' => (int) $log->id,
                    'tenant_id' => $tenantId,
                    'tenant_name' => $tenant instanceof Tenant ? $tenant->name : $tenantId,
                    'feature' => $feature,
                    'feature_label' => self::FEATURE_LABELS[$feature] ?? $feature,
                    'model' => $log->model,
                    'status' => $log->status,
                    'latency_ms' => $log->latency_ms,
                    'error_message' => $log->error_message,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            }
        }

        $featureBreakdown = [];
        foreach ($featureStats as $featureKey => $stat) {
            $sharePercent = $totalRequests > 0
                ? round(($stat['requests'] / $totalRequests) * 100, 1)
                : 0.0;
            $avgFeatureLatency = $stat['requests'] > 0
                ? (int) round($stat['latency_sum'] / $stat['requests'])
                : 0;

            $featureBreakdown[] = [
                'feature' => $featureKey,
                'label' => self::FEATURE_LABELS[$featureKey] ?? $featureKey,
                'requests' => $stat['requests'],
                'tokens' => $stat['tokens'],
                'share_percent' => $sharePercent,
                'avg_latency_ms' => $avgFeatureLatency,
                'errors' => $stat['errors'],
            ];
        }

        usort($featureBreakdown, static function (array $a, array $b): int {
            if ($a['requests'] !== $b['requests']) {
                return $b['requests'] <=> $a['requests'];
            }

            return $b['tokens'] <=> $a['tokens'];
        });

        $driverLatency = [];
        foreach ($driverStats as $driverKey => $stat) {
            $driverLatency[] = [
                'driver' => $driverKey,
                'label' => $stat['label'],
                'requests' => $stat['requests'],
                'avg_latency_ms' => $stat['requests'] > 0
                    ? (int) round($stat['latency_sum'] / $stat['requests'])
                    : 0,
                'error_rate_percent' => $stat['requests'] > 0
                    ? round(($stat['errors'] / $stat['requests']) * 100, 1)
                    : 0.0,
            ];
        }

        usort($driverLatency, static fn (array $a, array $b): int => $b['requests'] <=> $a['requests']);

        $tenantsOver85Count = 0;
        $topConsumingTenants = [];

        foreach ($tenantsById as $tenantId => $tenant) {
            $quota = $quotasByTenant->get($tenantId);
            $limit = $quota instanceof AiQuota ? $quota->monthly_token_limit : $defaultLimit;
            $used = $quota instanceof AiQuota ? $quota->tokens_used : 0;
            $isEnabled = $quota instanceof AiQuota ? $quota->is_enabled : true;

            $usagePercent = $limit > 0
                ? round(($used / $limit) * 100, 1)
                : ($used > 0 ? 100.0 : 0.0);

            if ($isEnabled && ($usagePercent > 85.0 || ($limit === 0 && $used > 0))) {
                $tenantsOver85Count++;
            }

            $topConsumingTenants[] = [
                'tenant_id' => $tenantId,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'period_month' => $periodMonth,
                'tokens_used' => $used,
                'monthly_token_limit' => $limit,
                'remaining_tokens' => max(0, $limit - $used),
                'usage_percent' => $usagePercent,
                'is_enabled' => $isEnabled,
                'requests_in_range' => $tenantRangeStats[$tenantId]['requests'] ?? 0,
                'errors_in_range' => $tenantRangeStats[$tenantId]['errors'] ?? 0,
            ];
        }

        usort($topConsumingTenants, static function (array $a, array $b): int {
            if ($a['tokens_used'] !== $b['tokens_used']) {
                return $b['tokens_used'] <=> $a['tokens_used'];
            }

            if ($a['requests_in_range'] !== $b['requests_in_range']) {
                return $b['requests_in_range'] <=> $a['requests_in_range'];
            }

            return strcasecmp($a['name'], $b['name']);
        });
        $topConsumingTenants = array_slice($topConsumingTenants, 0, 10);

        $totalTokens = $promptTokens + $completionTokens;
        $errorAndRateLimitCount = $failedRequestsCount + $quotaExceededCount;
        $avgLatencyMs = $totalRequests > 0
            ? (int) round($totalLatencyMs / $totalRequests)
            : 0;

        return [
            'range' => $normalizedRange,
            'period_month' => $periodMonth,
            'active_driver' => $activeDriver,
            'default_monthly_token_limit' => $defaultLimit,
            'metrics' => [
                'total_requests' => $totalRequests,
                'success_requests' => $successRequests,
                'total_tokens' => $totalTokens,
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'tenants_over_85_count' => $tenantsOver85Count,
                'error_and_rate_limit_count' => $errorAndRateLimitCount,
                'failed_requests_count' => $failedRequestsCount,
                'quota_exceeded_count' => $quotaExceededCount,
                'avg_latency_ms' => $avgLatencyMs,
            ],
            'daily_usage_series' => array_values($dailyBuckets),
            'feature_breakdown' => $featureBreakdown,
            'driver_latency' => $driverLatency,
            'top_consuming_tenants' => $topConsumingTenants,
            'recent_error_logs' => $recentErrorLogs,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveDriverFromModel(string $model): array
    {
        $normalized = strtolower(trim($model));

        if (str_contains($normalized, 'gemini')) {
            return ['gemini', 'Google Gemini'];
        }

        if (str_contains($normalized, 'mock')) {
            return ['mock', 'Mock Deterministik'];
        }

        return ['openai_compatible', 'OpenAI-Compatible'];
    }
}
