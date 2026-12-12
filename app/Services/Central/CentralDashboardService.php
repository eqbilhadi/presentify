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
    /**
     * Checks whether a Central user holds at least one platform administration permission.
     */
    public function hasPlatformAccess(User $user): bool
    {
        return $user->can('tenants.view')
            || $user->can('system.audit.view')
            || $user->can('users.view')
            || $user->can('roles.view');
    }

    /**
     * Builds real-time executive platform metrics strictly from Central DB.
     *
     * @return array{
     *     has_platform_access: bool,
     *     period_month: string,
     *     active_driver: string,
     *     base_domain: string,
     *     metrics: array{
     *         total_tenants: int,
     *         active_tenants: int,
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
    public function getExecutiveData(User $user): array
    {
        $periodMonth = now()->format('Y-m');
        $activeDriver = strtolower(trim((string) config('ai.default', 'mock')));
        $baseDomain = $this->resolveBaseDomain();

        if (! $this->hasPlatformAccess($user)) {
            return [
                'has_platform_access' => false,
                'period_month' => $periodMonth,
                'active_driver' => $activeDriver,
                'base_domain' => $baseDomain,
                'metrics' => null,
                'recent_tenants' => [],
                'near_limit_tenants' => [],
                'recent_audits' => [],
            ];
        }

        $defaultLimit = max(0, (int) config('ai.default_monthly_token_limit', 500000));
        $monthStart = CarbonImmutable::now()->startOfMonth();
        $monthEnd = CarbonImmutable::now()->endOfMonth();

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
        $suspendedTenants = 0;
        $aiTokensUsedMonth = 0;
        $aiTokensLimitMonth = 0;
        $recentTenants = [];
        $nearLimitTenants = [];

        foreach ($allTenants as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenantId = (string) $tenant->getTenantKey();
            $totalTenants++;

            if ($tenant->is_active) {
                $activeTenants++;
            } else {
                $suspendedTenants++;
            }

            $primaryDomain = $tenant->slug;
            foreach ($tenant->domains as $domain) {
                if ($domain instanceof Domain) {
                    $primaryDomain = $domain->domain;
                    break;
                }
            }

            if (count($recentTenants) < 5) {
                $activeUsersCount = $tenant->getAttribute('active_users_count');
                $recentTenants[] = [
                    'id' => $tenantId,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'primary_domain' => $primaryDomain,
                    'is_active' => $tenant->is_active,
                    'users_count' => is_numeric($activeUsersCount) ? (int) $activeUsersCount : 0,
                    'created_at' => $tenant->created_at->toIso8601String(),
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
        $failedJobsCount = Schema::connection($centralConnection)->hasTable('failed_jobs')
            ? DB::connection($centralConnection)->table('failed_jobs')->count()
            : 0;

        $auditTodayCount = CentralAuditTrail::query()
            ->where('created_at', '>=', CarbonImmutable::now()->startOfDay())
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
            'active_driver' => $activeDriver,
            'base_domain' => $baseDomain,
            'metrics' => [
                'total_tenants' => $totalTenants,
                'active_tenants' => $activeTenants,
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
            'recent_tenants' => $recentTenants,
            'near_limit_tenants' => $nearLimitTenants,
            'recent_audits' => $recentAudits,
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
