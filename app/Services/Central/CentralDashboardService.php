<?php

declare(strict_types=1);

namespace App\Services\Central;

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\CentralAuditTrail;
use App\Models\Domain;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CentralDashboardService
{
    public const GROWTH_RANGE_MONTHLY = 'monthly';

    public const GROWTH_RANGE_WEEKLY = 'weekly';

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

    /**
     * Checks whether a Central user holds at least one platform administration permission.
     */
    public function hasPlatformAccess(User $user): bool
    {
        return $user->can('dashboard.executive.view')
            || $user->can('tenants.view')
            || $user->can('system.audit.view')
            || $user->can('users.view')
            || $user->can('roles.view');
    }

    public function normalizeGrowthRange(?string $range): string
    {
        return $range === self::GROWTH_RANGE_WEEKLY
            ? self::GROWTH_RANGE_WEEKLY
            : self::GROWTH_RANGE_MONTHLY;
    }

    /**
     * Builds real-time executive platform metrics strictly from Central DB.
     *
     * @return array{
     *     has_platform_access: bool,
     *     period_month: string,
     *     growth_range: string,
     *     active_driver: string,
     *     base_domain: string,
     *     metrics: array{
     *         total_tenants: int,
     *         active_tenants: int,
     *         operational_tenants: int,
     *         onboarding_tenants: int,
     *         suspended_tenants: int,
     *         total_users: int,
     *         active_mapped_users: int,
     *         ai_tokens_used_month: int,
     *         ai_tokens_limit_month: int,
     *         ai_requests_month: int,
     *         ai_failed_requests_month: int,
     *         pending_jobs_count: int,
     *         failed_jobs_count: int,
     *         audit_today_count: int,
     *     }|null,
     *     tenant_growth_series: array<int, array{
     *         period: string,
     *         label: string,
     *         new_tenants: int,
     *         cumulative_tenants: int,
     *     }>,
     *     tenant_status_distribution: array<int, array{
     *         status: 'active'|'onboarding'|'suspended',
     *         label: string,
     *         count: int,
     *         percentage: float,
     *     }>,
     *     actionable_alerts: array<int, array{
     *         id: string,
     *         severity: 'critical'|'warning',
     *         category: 'ai_quota'|'failed_jobs'|'provisioning',
     *         category_label: string,
     *         title: string,
     *         description: string,
     *         target_name: string,
     *         metric_value: string,
     *         action_target: 'ai_quotas'|'queue_monitor'|'tenants',
     *         detected_at: string|null,
     *     }>,
     *     recent_tenants: array<int, array{
     *         id: string,
     *         name: string,
     *         slug: string,
     *         primary_domain: string,
     *         is_active: bool,
     *         users_count: int,
     *         created_at: string,
     *     }>,
     *     near_limit_tenants: array<int, array{
     *         tenant_id: string,
     *         name: string,
     *         slug: string,
     *         tokens_used: int,
     *         monthly_token_limit: int,
     *         usage_percent: float,
     *         is_enabled: bool,
     *     }>,
     *     recent_audits: array<int, array{
     *         id: int,
     *         actor_name: string,
     *         action: string,
     *         action_label: string,
     *         tenant_name: string|null,
     *         summary: string|null,
     *         created_at: string,
     *     }>,
     * }
     */
    public function getExecutiveData(User $user, ?string $growthRange = null): array
    {
        $now = CarbonImmutable::now();
        $periodMonth = $now->format('Y-m');
        $normalizedGrowthRange = $this->normalizeGrowthRange($growthRange);
        $activeDriver = strtolower(trim((string) config('ai.default', 'mock')));
        $baseDomain = $this->resolveBaseDomain();

        if (! $this->hasPlatformAccess($user)) {
            return [
                'has_platform_access' => false,
                'period_month' => $periodMonth,
                'growth_range' => $normalizedGrowthRange,
                'active_driver' => $activeDriver,
                'base_domain' => $baseDomain,
                'metrics' => null,
                'tenant_growth_series' => [],
                'tenant_status_distribution' => [],
                'actionable_alerts' => [],
                'recent_tenants' => [],
                'near_limit_tenants' => [],
                'recent_audits' => [],
            ];
        }

        $defaultLimit = max(0, (int) config('ai.default_monthly_token_limit', 500000));
        $monthStart = $now->startOfMonth();
        $monthEnd = $now->endOfMonth();

        $allTenants = Tenant::query()
            ->with('domains:id,tenant_id,domain')
            ->withCount(['tenantUsers as active_users_count' => static function ($query): void {
                $query->where('is_active', true);
            }])
            ->orderByDesc('created_at')
            ->orderBy('name')
            ->get();

        /** @var Collection<string, AiQuota> $quotasByTenant */
        $quotasByTenant = AiQuota::query()
            ->where('period_month', $periodMonth)
            ->get()
            ->keyBy('tenant_id');

        $totalTenants = 0;
        $activeTenants = 0;
        $operationalTenants = 0;
        $onboardingTenants = 0;
        $suspendedTenants = 0;
        $aiTokensUsedMonth = 0;
        $aiTokensLimitMonth = 0;
        $recentTenants = [];
        $nearLimitTenants = [];
        $actionableAlerts = [];
        /** @var array<int, CarbonImmutable> $tenantCreatedDates */
        $tenantCreatedDates = [];

        foreach ($allTenants as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenantId = (string) $tenant->getTenantKey();
            $totalTenants++;
            $tenantCreatedDates[] = $tenant->created_at->toImmutable();

            $activeUsersAttr = $tenant->getAttribute('active_users_count');
            $activeUsersCount = is_numeric($activeUsersAttr) ? (int) $activeUsersAttr : 0;
            $hasDomain = $tenant->domains->isNotEmpty();

            if (! $tenant->is_active) {
                $suspendedTenants++;
            } else {
                $activeTenants++;

                if ($hasDomain && $activeUsersCount > 0) {
                    $operationalTenants++;
                } else {
                    $onboardingTenants++;
                }
            }

            $primaryDomain = $tenant->slug;
            foreach ($tenant->domains as $domain) {
                if ($domain instanceof Domain) {
                    $primaryDomain = $domain->domain;
                    break;
                }
            }

            $createdAtIso = $tenant->created_at->toIso8601String();

            if (count($recentTenants) < 5) {
                $recentTenants[] = [
                    'id' => $tenantId,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'primary_domain' => $primaryDomain,
                    'is_active' => $tenant->is_active,
                    'users_count' => $activeUsersCount,
                    'created_at' => $createdAtIso,
                ];
            }

            if (! $hasDomain) {
                $actionableAlerts[] = [
                    'id' => "provisioning-domain-{$tenantId}",
                    'severity' => 'critical',
                    'category' => 'provisioning',
                    'category_label' => 'Provisioning',
                    'title' => 'Domain instansi belum terpasang',
                    'description' => "Instansi {$tenant->name} ({$tenant->slug}) belum memiliki catatan subdomain pada sys_domains.",
                    'target_name' => $tenant->name,
                    'metric_value' => '0 domain',
                    'action_target' => 'tenants',
                    'detected_at' => $createdAtIso,
                ];
            } elseif ($tenant->is_active && $activeUsersCount === 0) {
                $actionableAlerts[] = [
                    'id' => "provisioning-users-{$tenantId}",
                    'severity' => 'warning',
                    'category' => 'provisioning',
                    'category_label' => 'Provisioning',
                    'title' => 'Instansi aktif belum memiliki pengguna',
                    'description' => "Instansi {$tenant->name} masih berada pada tahap onboarding tanpa admin atau pengguna aktif.",
                    'target_name' => $tenant->name,
                    'metric_value' => '0 akun aktif',
                    'action_target' => 'tenants',
                    'detected_at' => $createdAtIso,
                ];
            }

            $quota = $quotasByTenant->get($tenantId);
            $limit = $quota instanceof AiQuota ? $quota->monthly_token_limit : $defaultLimit;
            $used = $quota instanceof AiQuota ? $quota->tokens_used : 0;
            $isEnabled = $quota instanceof AiQuota ? $quota->is_enabled : true;

            $aiTokensUsedMonth += $used;
            if ($isEnabled) {
                $aiTokensLimitMonth += $limit;
            }

            $usagePercent = $limit > 0
                ? round(($used / $limit) * 100, 1)
                : ($used > 0 ? 100.0 : 0.0);

            if ($isEnabled && ($usagePercent >= 80.0 || $limit === 0)) {
                $nearLimitTenants[] = [
                    'tenant_id' => $tenantId,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'tokens_used' => $used,
                    'monthly_token_limit' => $limit,
                    'usage_percent' => $usagePercent,
                    'is_enabled' => $isEnabled,
                ];
            }

            if ($isEnabled && ($usagePercent > 85.0 || ($limit === 0 && $used > 0))) {
                $isOverLimit = $usagePercent >= 100.0 || $limit === 0;
                $formattedPercent = number_format($usagePercent, 1, ',', '.').'%';

                $actionableAlerts[] = [
                    'id' => "ai-quota-{$tenantId}",
                    'severity' => $isOverLimit ? 'critical' : 'warning',
                    'category' => 'ai_quota',
                    'category_label' => 'Kuota AI',
                    'title' => $isOverLimit
                        ? 'Kuota token AI bulanan habis'
                        : 'Pemakaian kuota AI melebihi 85%',
                    'description' => sprintf(
                        'Terpakai %s dari batas %s token pada periode %s.',
                        number_format($used, 0, ',', '.'),
                        number_format($limit, 0, ',', '.'),
                        $periodMonth,
                    ),
                    'target_name' => $tenant->name,
                    'metric_value' => $formattedPercent,
                    'action_target' => 'ai_quotas',
                    'detected_at' => $quota instanceof AiQuota && $quota->updated_at !== null
                        ? $quota->updated_at->toIso8601String()
                        : null,
                ];
            }
        }

        usort($nearLimitTenants, static function (array $a, array $b): int {
            if ($a['usage_percent'] !== $b['usage_percent']) {
                return $b['usage_percent'] <=> $a['usage_percent'];
            }

            return $b['tokens_used'] <=> $a['tokens_used'];
        });
        $nearLimitTenants = array_slice($nearLimitTenants, 0, 5);

        $totalUsers = User::query()->count();
        $activeMappedUsers = TenantUser::query()->where('is_active', true)->count();

        $aiRequestsMonth = AiUsageLog::query()
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->count();

        $aiFailedRequestsMonth = AiUsageLog::query()
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->whereIn('status', [AiUsageLog::STATUS_FAILED, AiUsageLog::STATUS_QUOTA_EXCEEDED])
            ->count();

        $centralConnection = (string) config('tenancy.database.central_connection', config('database.default'));
        $pendingJobsCount = Schema::connection($centralConnection)->hasTable('jobs')
            ? DB::connection($centralConnection)->table('jobs')->count()
            : 0;
        $hasFailedJobsTable = Schema::connection($centralConnection)->hasTable('failed_jobs');
        $failedJobsCount = $hasFailedJobsTable
            ? DB::connection($centralConnection)->table('failed_jobs')->count()
            : 0;

        if ($failedJobsCount > 0) {
            $latestFailedRow = DB::connection($centralConnection)
                ->table('failed_jobs')
                ->orderByDesc('failed_at')
                ->first(['queue', 'failed_at']);

            $latestQueue = is_object($latestFailedRow) && isset($latestFailedRow->queue) && is_string($latestFailedRow->queue)
                ? $latestFailedRow->queue
                : 'default';
            $latestFailedAt = is_object($latestFailedRow) && isset($latestFailedRow->failed_at) && is_string($latestFailedRow->failed_at)
                ? CarbonImmutable::parse($latestFailedRow->failed_at)->toIso8601String()
                : null;

            $actionableAlerts[] = [
                'id' => 'failed-jobs-queue',
                'severity' => $failedJobsCount >= 5 ? 'critical' : 'warning',
                'category' => 'failed_jobs',
                'category_label' => 'Antrean Job',
                'title' => 'Terdapat job gagal di antrean Central',
                'description' => "Terdeteksi {$failedJobsCount} job gagal (terbaru pada antrean {$latestQueue}). Periksa stack trace dan lakukan retry bila diperlukan.",
                'target_name' => "Queue: {$latestQueue}",
                'metric_value' => "{$failedJobsCount} gagal",
                'action_target' => 'queue_monitor',
                'detected_at' => $latestFailedAt,
            ];
        }

        usort($actionableAlerts, static function (array $a, array $b): int {
            $severityWeight = ['critical' => 0, 'warning' => 1];
            $categoryWeight = ['failed_jobs' => 0, 'ai_quota' => 1, 'provisioning' => 2];

            $weightDiff = $severityWeight[$a['severity']] <=> $severityWeight[$b['severity']];
            if ($weightDiff !== 0) {
                return $weightDiff;
            }

            $catDiff = $categoryWeight[$a['category']] <=> $categoryWeight[$b['category']];
            if ($catDiff !== 0) {
                return $catDiff;
            }

            return strcmp((string) ($b['detected_at'] ?? ''), (string) ($a['detected_at'] ?? ''));
        });
        $actionableAlerts = array_slice($actionableAlerts, 0, 10);

        $auditTodayCount = CentralAuditTrail::query()
            ->where('created_at', '>=', $now->startOfDay())
            ->count();

        $recentAudits = [];
        if ($user->can('system.audit.view')) {
            $recentAudits = CentralAuditTrail::query()
                ->with('tenant')
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(static function (CentralAuditTrail $entry): array {
                    $tenant = $entry->tenant;

                    return [
                        'id' => $entry->id,
                        'actor_name' => $entry->actor_name ?? 'Sistem',
                        'action' => $entry->action,
                        'action_label' => CentralAuditTrailService::ACTION_LABELS[$entry->action] ?? $entry->action,
                        'tenant_name' => $tenant instanceof Tenant ? $tenant->name : null,
                        'summary' => $entry->summary,
                        'created_at' => $entry->created_at->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        }

        return [
            'has_platform_access' => true,
            'period_month' => $periodMonth,
            'growth_range' => $normalizedGrowthRange,
            'active_driver' => $activeDriver,
            'base_domain' => $baseDomain,
            'metrics' => [
                'total_tenants' => $totalTenants,
                'active_tenants' => $activeTenants,
                'operational_tenants' => $operationalTenants,
                'onboarding_tenants' => $onboardingTenants,
                'suspended_tenants' => $suspendedTenants,
                'total_users' => $totalUsers,
                'active_mapped_users' => $activeMappedUsers,
                'ai_tokens_used_month' => $aiTokensUsedMonth,
                'ai_tokens_limit_month' => $aiTokensLimitMonth,
                'ai_requests_month' => $aiRequestsMonth,
                'ai_failed_requests_month' => $aiFailedRequestsMonth,
                'pending_jobs_count' => $pendingJobsCount,
                'failed_jobs_count' => $failedJobsCount,
                'audit_today_count' => $auditTodayCount,
            ],
            'tenant_growth_series' => $this->buildTenantGrowthSeries($tenantCreatedDates, $normalizedGrowthRange, $now),
            'tenant_status_distribution' => $this->buildStatusDistribution(
                operational: $operationalTenants,
                onboarding: $onboardingTenants,
                suspended: $suspendedTenants,
                total: $totalTenants,
            ),
            'actionable_alerts' => $actionableAlerts,
            'recent_tenants' => $recentTenants,
            'near_limit_tenants' => $nearLimitTenants,
            'recent_audits' => $recentAudits,
        ];
    }

    /**
     * @param  array<int, CarbonImmutable>  $tenantCreatedDates
     * @return array<int, array{
     *     period: string,
     *     label: string,
     *     new_tenants: int,
     *     cumulative_tenants: int,
     * }>
     */
    private function buildTenantGrowthSeries(array $tenantCreatedDates, string $growthRange, CarbonImmutable $now): array
    {
        $buckets = [];

        if ($growthRange === self::GROWTH_RANGE_WEEKLY) {
            $currentWeekStart = $now->startOfWeek();

            for ($i = 7; $i >= 0; $i--) {
                $start = $currentWeekStart->subWeeks($i);
                $end = $start->endOfWeek();
                $monthLabel = self::MONTH_SHORT_ID[$start->month] ?? $start->format('M');

                $buckets[] = [
                    'period' => $start->format('o-\WW'),
                    'label' => $start->format('d').' '.$monthLabel,
                    'start' => $start,
                    'end' => $end,
                ];
            }
        } else {
            $currentMonthStart = $now->startOfMonth();

            for ($i = 5; $i >= 0; $i--) {
                $start = $currentMonthStart->subMonths($i);
                $end = $start->endOfMonth();
                $monthLabel = self::MONTH_SHORT_ID[$start->month] ?? $start->format('M');

                $buckets[] = [
                    'period' => $start->format('Y-m'),
                    'label' => $monthLabel.' '.$start->format('y'),
                    'start' => $start,
                    'end' => $end,
                ];
            }
        }

        $firstBucketStart = $buckets[0]['start'];
        $baselineCount = 0;

        foreach ($tenantCreatedDates as $createdAt) {
            if ($createdAt->lt($firstBucketStart)) {
                $baselineCount++;
            }
        }

        $series = [];
        $runningTotal = $baselineCount;

        foreach ($buckets as $bucket) {
            $newInBucket = 0;

            foreach ($tenantCreatedDates as $createdAt) {
                if ($createdAt->betweenIncluded($bucket['start'], $bucket['end'])) {
                    $newInBucket++;
                }
            }

            $runningTotal += $newInBucket;

            $series[] = [
                'period' => $bucket['period'],
                'label' => $bucket['label'],
                'new_tenants' => $newInBucket,
                'cumulative_tenants' => $runningTotal,
            ];
        }

        return $series;
    }

    /**
     * @return array<int, array{
     *     status: 'active'|'onboarding'|'suspended',
     *     label: string,
     *     count: int,
     *     percentage: float,
     * }>
     */
    private function buildStatusDistribution(int $operational, int $onboarding, int $suspended, int $total): array
    {
        $percent = static fn (int $count): float => $total > 0 ? round(($count / $total) * 100, 1) : 0.0;

        return [
            [
                'status' => 'active',
                'label' => 'Aktif',
                'count' => $operational,
                'percentage' => $percent($operational),
            ],
            [
                'status' => 'onboarding',
                'label' => 'Onboarding',
                'count' => $onboarding,
                'percentage' => $percent($onboarding),
            ],
            [
                'status' => 'suspended',
                'label' => 'Disuspend',
                'count' => $suspended,
                'percentage' => $percent($suspended),
            ],
        ];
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
}
