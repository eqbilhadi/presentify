<?php

declare(strict_types=1);

namespace App\Services\Central\Dashboard;

use App\Models\Domain;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Carbon\CarbonImmutable;

class TenantOperationsDashboardService
{
    /** @var array<int, string> */
    private const ALLOWED_STATUS_FILTERS = [
        'all',
        'operational',
        'onboarding',
        'suspended',
    ];

    /**
     * Aggregates Central tenant lifecycle, domain provisioning, and user distribution strictly from Central DB.
     *
     * @return array{
     *     period_month: string,
     *     base_domain: string,
     *     filters: array{
     *         search: string,
     *         status: 'all'|'operational'|'onboarding'|'suspended',
     *     },
     *     metrics: array{
     *         total_tenants: int,
     *         new_tenants_this_month: int,
     *         new_tenants_prev_month: int,
     *         new_tenants_trend_percent: float|null,
     *         total_domains: int,
     *         operational_tenants: int,
     *         onboarding_tenants: int,
     *         missing_domain_tenants: int,
     *         suspended_tenants: int,
     *         total_mapped_users: int,
     *         avg_users_per_tenant: float,
     *     },
     *     top_tenants_by_users: array<int, array{
     *         tenant_id: string,
     *         name: string,
     *         slug: string,
     *         active_users_count: int,
     *         total_users_count: int,
     *         is_active: bool,
     *     }>,
     *     provisioning_breakdown: array<int, array{
     *         status: 'operational'|'onboarding'|'missing_domain'|'suspended',
     *         label: string,
     *         count: int,
     *         percentage: float,
     *     }>,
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
     *         domains_count: int,
     *         users_count: int,
     *         active_users_count: int,
     *         users: array<int, array{
     *             user_id: int,
     *             name: string,
     *             email: string,
     *             is_active: bool,
     *             last_accessed_at: string|null,
     *         }>,
     *         lifecycle_status: 'operational'|'onboarding'|'missing_domain'|'suspended',
     *         lifecycle_label: string,
     *         last_accessed_at: string|null,
     *         created_at: string|null,
     *     }>,
     *     available_users: array<int, array{id: int, name: string, email: string}>,
     * }
     */
    public function getDashboardData(?string $search = null, ?string $status = null): array
    {
        $now = CarbonImmutable::now();
        $periodMonth = $now->format('Y-m');
        $monthStart = $now->startOfMonth();
        $monthEnd = $now->endOfMonth();
        $prevMonthStart = $monthStart->subMonth()->startOfMonth();
        $prevMonthEnd = $monthStart->subMonth()->endOfMonth();

        $trimmedSearch = is_string($search) ? trim($search) : '';
        /** @var 'all'|'operational'|'onboarding'|'suspended' $normalizedStatus */
        $normalizedStatus = is_string($status) && in_array($status, self::ALLOWED_STATUS_FILTERS, true)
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
        $newTenantsThisMonth = 0;
        $newTenantsPrevMonth = 0;
        $totalDomains = 0;
        $operationalTenants = 0;
        $onboardingTenants = 0;
        $missingDomainTenants = 0;
        $suspendedTenants = 0;
        $totalMappedUsers = 0;

        $topCandidateRows = [];
        $tenantRows = [];

        foreach ($allTenants as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenantId = (string) $tenant->getTenantKey();
            $totalTenants++;

            $createdAt = $tenant->created_at->toImmutable();
            if ($createdAt->betweenIncluded($monthStart, $monthEnd)) {
                $newTenantsThisMonth++;
            } elseif ($createdAt->betweenIncluded($prevMonthStart, $prevMonthEnd)) {
                $newTenantsPrevMonth++;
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
            $domainsCount = count($domains);
            $totalDomains += $domainsCount;
            $primaryDomain = $domains[0]['domain'] ?? $tenant->slug;

            $mappedUsers = [];
            $activeUsersCount = 0;
            $latestAccessedAt = null;

            foreach ($tenant->tenantUsers as $mapping) {
                $user = $mapping->user;
                if (! $user instanceof User) {
                    continue;
                }

                if ($mapping->is_active) {
                    $activeUsersCount++;
                }

                $accessedIso = $mapping->last_accessed_at?->toIso8601String();
                if ($accessedIso !== null && ($latestAccessedAt === null || $accessedIso > $latestAccessedAt)) {
                    $latestAccessedAt = $accessedIso;
                }

                $mappedUsers[] = [
                    'user_id' => (int) $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_active' => $mapping->is_active,
                    'last_accessed_at' => $accessedIso,
                ];
            }

            $totalMappedUsers += $activeUsersCount;
            $totalUsersCount = count($mappedUsers);

            if (! $tenant->is_active) {
                $suspendedTenants++;
                $lifecycleStatus = 'suspended';
                $lifecycleLabel = 'Disuspend';
            } elseif ($domainsCount === 0) {
                $missingDomainTenants++;
                $lifecycleStatus = 'missing_domain';
                $lifecycleLabel = 'Domain Kosong';
            } elseif ($activeUsersCount === 0) {
                $onboardingTenants++;
                $lifecycleStatus = 'onboarding';
                $lifecycleLabel = 'Onboarding';
            } else {
                $operationalTenants++;
                $lifecycleStatus = 'operational';
                $lifecycleLabel = 'Operasional';
            }

            $topCandidateRows[] = [
                'tenant_id' => $tenantId,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'active_users_count' => $activeUsersCount,
                'total_users_count' => $totalUsersCount,
                'is_active' => $tenant->is_active,
            ];

            if (! $this->matchesStatusFilter($lifecycleStatus, $normalizedStatus)) {
                continue;
            }

            if ($trimmedSearch !== '' && ! $this->matchesSearch($tenant, $primaryDomain, $trimmedSearch)) {
                continue;
            }

            $tenantRows[] = [
                'id' => $tenantId,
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
                'domains_count' => $domainsCount,
                'users_count' => $totalUsersCount,
                'active_users_count' => $activeUsersCount,
                'users' => $mappedUsers,
                'lifecycle_status' => $lifecycleStatus,
                'lifecycle_label' => $lifecycleLabel,
                'last_accessed_at' => $latestAccessedAt,
                'created_at' => $createdAt->toIso8601String(),
            ];
        }

        usort($topCandidateRows, static function (array $a, array $b): int {
            if ($a['active_users_count'] !== $b['active_users_count']) {
                return $b['active_users_count'] <=> $a['active_users_count'];
            }

            if ($a['total_users_count'] !== $b['total_users_count']) {
                return $b['total_users_count'] <=> $a['total_users_count'];
            }

            return strcasecmp($a['name'], $b['name']);
        });
        $topTenantsByUsers = array_slice($topCandidateRows, 0, 10);

        $avgUsersPerTenant = $totalTenants > 0
            ? round($totalMappedUsers / $totalTenants, 1)
            : 0.0;

        $newTenantsTrendPercent = $newTenantsPrevMonth > 0
            ? round((($newTenantsThisMonth - $newTenantsPrevMonth) / $newTenantsPrevMonth) * 100, 1)
            : null;

        $percent = static fn (int $count): float => $totalTenants > 0
            ? round(($count / $totalTenants) * 100, 1)
            : 0.0;

        $availableUsers = User::query()
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->values()
            ->all();

        return [
            'period_month' => $periodMonth,
            'base_domain' => $this->resolveBaseDomain(),
            'filters' => [
                'search' => $trimmedSearch,
                'status' => $normalizedStatus,
            ],
            'metrics' => [
                'total_tenants' => $totalTenants,
                'new_tenants_this_month' => $newTenantsThisMonth,
                'new_tenants_prev_month' => $newTenantsPrevMonth,
                'new_tenants_trend_percent' => $newTenantsTrendPercent,
                'total_domains' => $totalDomains,
                'operational_tenants' => $operationalTenants,
                'onboarding_tenants' => $onboardingTenants,
                'missing_domain_tenants' => $missingDomainTenants,
                'suspended_tenants' => $suspendedTenants,
                'total_mapped_users' => $totalMappedUsers,
                'avg_users_per_tenant' => $avgUsersPerTenant,
            ],
            'top_tenants_by_users' => $topTenantsByUsers,
            'provisioning_breakdown' => [
                [
                    'status' => 'operational',
                    'label' => 'Operasional',
                    'count' => $operationalTenants,
                    'percentage' => $percent($operationalTenants),
                ],
                [
                    'status' => 'onboarding',
                    'label' => 'Onboarding (0 Akun)',
                    'count' => $onboardingTenants,
                    'percentage' => $percent($onboardingTenants),
                ],
                [
                    'status' => 'missing_domain',
                    'label' => 'Domain Kosong',
                    'count' => $missingDomainTenants,
                    'percentage' => $percent($missingDomainTenants),
                ],
                [
                    'status' => 'suspended',
                    'label' => 'Disuspend',
                    'count' => $suspendedTenants,
                    'percentage' => $percent($suspendedTenants),
                ],
            ],
            'tenants' => $tenantRows,
            'available_users' => $availableUsers,
        ];
    }

    /**
     * @param  'operational'|'onboarding'|'missing_domain'|'suspended'  $lifecycleStatus
     * @param  'all'|'operational'|'onboarding'|'suspended'  $filter
     */
    private function matchesStatusFilter(string $lifecycleStatus, string $filter): bool
    {
        return match ($filter) {
            'operational' => $lifecycleStatus === 'operational',
            'onboarding' => $lifecycleStatus === 'onboarding' || $lifecycleStatus === 'missing_domain',
            'suspended' => $lifecycleStatus === 'suspended',
            default => true,
        };
    }

    private function matchesSearch(Tenant $tenant, string $primaryDomain, string $keyword): bool
    {
        $needle = mb_strtolower($keyword);

        return str_contains(mb_strtolower($tenant->name), $needle)
            || str_contains(mb_strtolower($tenant->slug), $needle)
            || str_contains(mb_strtolower($primaryDomain), $needle);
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
