import { Head, Link, router } from '@inertiajs/react';
import {
    Building2,
    Globe,
    LogIn,
    Power,
    Search,
    ShieldCheck,
    UserPlus,
    Users,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import {
    ImpersonateTenantDialog,
    ManageTenantDialog,
} from '@/components/central/tenant-dialogs';
import { ChartCard, DashboardHeader, KpiCard } from '@/components/dashboard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    type ChartConfig,
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import { tenants as tenantOperationsDashboardRoute } from '@/routes/central/dashboard';
import {
    index as tenantsIndexRoute,
    toggleStatus as toggleTenantStatusRoute,
} from '@/routes/central/tenants';
import type { CentralGlobalUserOption, CentralTenantItem } from '@/types';

type LifecycleStatus =
    | 'operational'
    | 'onboarding'
    | 'missing_domain'
    | 'suspended';

type TenantOperationsMetrics = {
    total_tenants: number;
    new_tenants_this_month: number;
    new_tenants_prev_month: number;
    new_tenants_trend_percent: number | null;
    total_domains: number;
    operational_tenants: number;
    onboarding_tenants: number;
    missing_domain_tenants: number;
    suspended_tenants: number;
    total_mapped_users: number;
    avg_users_per_tenant: number;
};

type TopTenantUserRow = {
    tenant_id: string;
    name: string;
    slug: string;
    active_users_count: number;
    total_users_count: number;
    is_active: boolean;
};

type ProvisioningBreakdownRow = {
    status: LifecycleStatus;
    label: string;
    count: number;
    percentage: number;
};

type TenantLifecycleRow = CentralTenantItem & {
    domains_count: number;
    lifecycle_status: LifecycleStatus;
    lifecycle_label: string;
    last_accessed_at: string | null;
};

type Props = {
    period_month: string;
    base_domain: string;
    filters: {
        search: string;
        status: 'all' | 'operational' | 'onboarding' | 'suspended';
    };
    metrics: TenantOperationsMetrics;
    top_tenants_by_users: TopTenantUserRow[];
    provisioning_breakdown: ProvisioningBreakdownRow[];
    tenants: TenantLifecycleRow[];
    available_users: CentralGlobalUserOption[];
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');
const DECIMAL_FORMAT = new Intl.NumberFormat('id-ID', {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
});

const USER_DISTRIBUTION_CHART_CONFIG = {
    active_users_count: {
        label: 'Pengguna Aktif',
        color: 'var(--chart-1)',
    },
    total_users_count: {
        label: 'Total Terpetakan',
        color: 'var(--chart-2)',
    },
} satisfies ChartConfig;

const PROVISIONING_BAR_COLOR: Record<LifecycleStatus, string> = {
    operational: 'var(--chart-2)',
    onboarding: 'var(--chart-4)',
    missing_domain: 'var(--chart-5)',
    suspended: 'var(--muted-foreground)',
};

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatMonthLabel(periodMonth: string): string {
    const [year, month] = periodMonth.split('-').map(Number);
    if (!year || !month) {
        return periodMonth;
    }

    return new Intl.DateTimeFormat('id-ID', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, 1)));
}

function formatShortDateTime(iso: string | null): string {
    if (!iso) {
        return 'Belum pernah akses';
    }

    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(parsed);
}

function truncateLabel(value: string, maxLength = 20): string {
    if (value.length <= maxLength) {
        return value;
    }

    return `${value.slice(0, maxLength - 1)}...`;
}

function getLifecycleBadgeClass(status: LifecycleStatus): string {
    switch (status) {
        case 'operational':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'onboarding':
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'missing_domain':
        case 'suspended':
            return 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
    }
}

export default function TenantOperationsDashboard({
    period_month: periodMonth,
    base_domain: baseDomain,
    filters,
    metrics,
    top_tenants_by_users: topTenantsByUsers,
    provisioning_breakdown: provisioningBreakdown,
    tenants,
    available_users: availableUsers,
}: Props) {
    const { can } = usePermission();
    const canUpdateTenants = can('tenants.update');
    const canManageTenants = can('tenants.manage');

    const [searchInput, setSearchInput] = useState(filters.search);
    const [isRefreshing, setIsRefreshing] = useState(false);
    const [togglingTenantId, setTogglingTenantId] = useState<string | null>(
        null,
    );
    const [impersonatingTenant, setImpersonatingTenant] =
        useState<CentralTenantItem | null>(null);
    const [attachingTenant, setAttachingTenant] =
        useState<CentralTenantItem | null>(null);

    const hasActiveFilters =
        filters.search.trim() !== '' || filters.status !== 'all';

    function applyFilters(
        nextSearch: string,
        nextStatus: 'all' | 'operational' | 'onboarding' | 'suspended',
    ): void {
        const query: Record<string, string> = {};
        if (nextSearch.trim() !== '') {
            query.search = nextSearch.trim();
        }
        if (nextStatus !== 'all') {
            query.status = nextStatus;
        }

        router.get(
            tenantOperationsDashboardRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }

    function handleSearchSubmit(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();
        applyFilters(searchInput, filters.status);
    }

    function handleResetFilters(): void {
        setSearchInput('');
        applyFilters('', 'all');
    }

    function handleRefresh(): void {
        router.reload({
            onStart: () => setIsRefreshing(true),
            onFinish: () => setIsRefreshing(false),
        });
    }

    function handleQuickToggleStatus(tenant: TenantLifecycleRow): void {
        if (!canUpdateTenants || togglingTenantId !== null) {
            return;
        }

        setTogglingTenantId(tenant.id);
        router.patch(
            toggleTenantStatusRoute.url(tenant.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => setTogglingTenantId(null),
            },
        );
    }

    const chartData = topTenantsByUsers.map((item) => ({
        ...item,
        short_name: truncateLabel(item.name),
    }));

    const provisioningAttentionCount =
        metrics.onboarding_tenants + metrics.missing_domain_tenants;

    return (
        <>
            <Head title="Dashboard Operasional Tenant" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Operasional Tenant"
                    description={`Pantau pertumbuhan instansi periode ${formatMonthLabel(periodMonth)}, pemetaan domain, sebaran pengguna aktif, dan siklus hidup tenant.`}
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <Button
                            asChild
                            size="sm"
                            className="min-h-11 sm:min-h-9"
                        >
                            <Link href={tenantsIndexRoute.url()}>
                                <Building2
                                    className="mr-1.5 size-4"
                                    aria-hidden="true"
                                />
                                Manajemen Tenant
                            </Link>
                        </Button>
                    }
                />

                <section
                    aria-label="Ringkasan Operasional Tenant"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Tenant Baru Bulan Ini"
                        value={metrics.new_tenants_this_month}
                        icon={Building2}
                        trend={
                            metrics.new_tenants_trend_percent !== null
                                ? {
                                      value: metrics.new_tenants_trend_percent,
                                      label: 'vs bulan lalu',
                                  }
                                : null
                        }
                        description={`Total ${formatNumber(metrics.total_tenants)} instansi terdaftar`}
                    />

                    <KpiCard
                        label="Total Domain Terpetakan"
                        value={metrics.total_domains}
                        icon={Globe}
                        tone={
                            metrics.missing_domain_tenants > 0
                                ? 'danger'
                                : 'default'
                        }
                        description={
                            metrics.missing_domain_tenants > 0
                                ? `${formatNumber(metrics.missing_domain_tenants)} instansi tanpa domain`
                                : 'Seluruh instansi memiliki subdomain'
                        }
                    />

                    <KpiCard
                        label="Rata-Rata Pengguna / Tenant"
                        value={DECIMAL_FORMAT.format(
                            metrics.avg_users_per_tenant,
                        )}
                        icon={Users}
                        description={`${formatNumber(metrics.total_mapped_users)} pemetaan akun aktif`}
                    />

                    <KpiCard
                        label="Instansi Operasional"
                        value={metrics.operational_tenants}
                        suffix={`/ ${formatNumber(metrics.total_tenants)}`}
                        icon={ShieldCheck}
                        tone={
                            provisioningAttentionCount > 0
                                ? 'warning'
                                : 'default'
                        }
                        description={`${formatNumber(provisioningAttentionCount)} onboarding, ${formatNumber(metrics.suspended_tenants)} disuspend`}
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="10 instansi mana yang memiliki pengguna aktif terbanyak?"
                        description="Perbandingan akun aktif dan total akun terpetakan di sys_tenant_user."
                        isEmpty={chartData.length === 0}
                        emptyTitle="Belum ada distribusi pengguna tenant"
                        emptyDescription="Buat instansi dan hubungkan pengguna di Manajemen Tenant untuk melihat grafik distribusi."
                        emptyAction={
                            <Button asChild size="sm" variant="outline">
                                <Link href={tenantsIndexRoute.url()}>
                                    Buka Manajemen Tenant
                                </Link>
                            </Button>
                        }
                        className="lg:col-span-8"
                    >
                        <ChartContainer
                            config={USER_DISTRIBUTION_CHART_CONFIG}
                            className="h-[300px] w-full"
                        >
                            <BarChart
                                data={chartData}
                                layout="vertical"
                                margin={{
                                    left: 8,
                                    right: 16,
                                    top: 4,
                                    bottom: 0,
                                }}
                            >
                                <CartesianGrid
                                    horizontal={false}
                                    strokeDasharray="3 3"
                                />
                                <XAxis
                                    type="number"
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                />
                                <YAxis
                                    dataKey="short_name"
                                    type="category"
                                    width={136}
                                    tickLine={false}
                                    axisLine={false}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent
                                            labelFormatter={(_, payload) => {
                                                const first = payload?.[0];
                                                const raw =
                                                    first &&
                                                    typeof first.payload ===
                                                        'object' &&
                                                    first.payload !== null &&
                                                    'name' in first.payload
                                                        ? String(
                                                              first.payload
                                                                  .name,
                                                          )
                                                        : '';
                                                return raw;
                                            }}
                                        />
                                    }
                                />
                                <Bar
                                    dataKey="active_users_count"
                                    fill="var(--color-active_users_count)"
                                    radius={[0, 4, 4, 0]}
                                    barSize={14}
                                />
                                <Bar
                                    dataKey="total_users_count"
                                    fill="var(--color-total_users_count)"
                                    radius={[0, 4, 4, 0]}
                                    barSize={14}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>

                    <section className="flex flex-col rounded-lg border border-border bg-card lg:col-span-4">
                        <div className="border-b border-border px-4 py-3.5">
                            <h2 className="text-sm font-semibold text-foreground">
                                Status Provisioning & Siklus Hidup
                            </h2>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                Kesiapan domain, akun aktif, dan status aktivasi
                                seluruh instansi.
                            </p>
                        </div>

                        <div className="flex flex-1 flex-col justify-between gap-4 p-4 tabular-nums">
                            <div className="space-y-4">
                                {provisioningBreakdown.map((row) => (
                                    <div
                                        key={row.status}
                                        className="space-y-1.5"
                                    >
                                        <div className="flex items-center justify-between gap-2 text-xs">
                                            <span className="font-medium text-foreground">
                                                {row.label}
                                            </span>
                                            <span className="text-muted-foreground">
                                                <strong className="font-semibold text-foreground">
                                                    {formatNumber(row.count)}
                                                </strong>{' '}
                                                ({row.percentage.toFixed(1)}%)
                                            </span>
                                        </div>
                                        <div className="h-2 w-full overflow-hidden rounded-full bg-muted">
                                            <div
                                                className="h-full rounded-full transition-all"
                                                style={{
                                                    width: `${Math.min(100, Math.max(0, row.percentage))}%`,
                                                    backgroundColor:
                                                        PROVISIONING_BAR_COLOR[
                                                            row.status
                                                        ],
                                                }}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>

                            <div className="rounded-md border border-border/70 bg-muted/30 p-3 text-xs text-muted-foreground">
                                Instansi operasional memiliki status aktif,
                                minimal 1 subdomain di{' '}
                                <span className="font-mono">sys_domains</span>,
                                serta minimal 1 akun aktif di{' '}
                                <span className="font-mono">
                                    sys_tenant_user
                                </span>
                                .
                            </div>
                        </div>
                    </section>
                </div>

                <section
                    aria-label="Tabel Kesehatan dan Siklus Hidup Tenant"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-col gap-3 border-b border-border px-4 py-3.5 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Kesehatan & Siklus Hidup Tenant
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Menampilkan {formatNumber(tenants.length)} dari{' '}
                                {formatNumber(metrics.total_tenants)} instansi
                                dengan aksi cepat operasional.
                            </p>
                        </div>

                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <form
                                onSubmit={handleSearchSubmit}
                                className="flex items-center gap-2"
                            >
                                <div className="relative flex-1 sm:w-56">
                                    <Search
                                        className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <Input
                                        type="search"
                                        value={searchInput}
                                        onChange={(event) =>
                                            setSearchInput(event.target.value)
                                        }
                                        placeholder="Cari nama, slug, domain..."
                                        aria-label="Cari instansi"
                                        className="h-10 pl-8 text-xs sm:h-9"
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="sm"
                                    className="min-h-10 sm:min-h-9"
                                >
                                    Cari
                                </Button>
                            </form>

                            <Select
                                value={filters.status}
                                onValueChange={(value) =>
                                    applyFilters(
                                        searchInput,
                                        value as Props['filters']['status'],
                                    )
                                }
                            >
                                <SelectTrigger
                                    aria-label="Filter status siklus hidup tenant"
                                    className="min-h-10 w-full text-xs sm:min-h-9 sm:w-40"
                                >
                                    <SelectValue placeholder="Semua Status" />
                                </SelectTrigger>
                                <SelectContent align="end">
                                    <SelectItem value="all" className="text-xs">
                                        Semua Status
                                    </SelectItem>
                                    <SelectItem
                                        value="operational"
                                        className="text-xs"
                                    >
                                        Operasional
                                    </SelectItem>
                                    <SelectItem
                                        value="onboarding"
                                        className="text-xs"
                                    >
                                        Onboarding
                                    </SelectItem>
                                    <SelectItem
                                        value="suspended"
                                        className="text-xs"
                                    >
                                        Disuspend
                                    </SelectItem>
                                </SelectContent>
                            </Select>

                            {hasActiveFilters ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={handleResetFilters}
                                    className="min-h-10 text-xs sm:min-h-9"
                                >
                                    <X
                                        className="mr-1 size-3.5"
                                        aria-hidden="true"
                                    />
                                    Reset
                                </Button>
                            ) : null}
                        </div>
                    </div>

                    {tenants.length === 0 ? (
                        <div className="flex flex-col items-center justify-center gap-2 px-4 py-10 text-center">
                            <p className="text-sm font-medium text-foreground">
                                {hasActiveFilters
                                    ? 'Tidak ada instansi yang sesuai dengan filter'
                                    : 'Belum ada instansi terdaftar'}
                            </p>
                            <p className="max-w-md text-xs text-muted-foreground">
                                {hasActiveFilters
                                    ? 'Ubah kata kunci pencarian atau pilih status lain untuk melihat daftar instansi.'
                                    : 'Tambahkan instansi pertama melalui halaman Manajemen Tenant untuk memulai provisioning.'}
                            </p>
                            <div className="mt-1">
                                {hasActiveFilters ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={handleResetFilters}
                                    >
                                        Reset Filter
                                    </Button>
                                ) : (
                                    <Button asChild size="sm" variant="outline">
                                        <Link href={tenantsIndexRoute.url()}>
                                            Buka Manajemen Tenant
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Instansi & Subdomain
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Status Lifecycle
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Pengguna Aktif
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Akses Terakhir
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Tindakan Cepat
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {tenants.map((tenant) => {
                                            const isToggling =
                                                togglingTenantId === tenant.id;
                                            const canImpersonateRow =
                                                canManageTenants &&
                                                tenant.is_active &&
                                                tenant.active_users_count > 0;

                                            return (
                                                <tr
                                                    key={tenant.id}
                                                    className="transition-colors hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium text-foreground">
                                                            {tenant.name}
                                                        </p>
                                                        <p className="mt-0.5 font-mono text-[11px] text-muted-foreground">
                                                            {tenant.domains_count >
                                                            0
                                                                ? `${tenant.primary_domain}.${baseDomain}`
                                                                : 'Belum ada domain'}
                                                            {tenant.domains_count >
                                                            1
                                                                ? ` (+${tenant.domains_count - 1})`
                                                                : ''}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <Badge
                                                            variant="outline"
                                                            className={getLifecycleBadgeClass(
                                                                tenant.lifecycle_status,
                                                            )}
                                                        >
                                                            {
                                                                tenant.lifecycle_label
                                                            }
                                                        </Badge>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <span className="font-medium text-foreground">
                                                            {formatNumber(
                                                                tenant.active_users_count,
                                                            )}
                                                        </span>
                                                        <span className="text-muted-foreground">
                                                            {' '}
                                                            /{' '}
                                                            {formatNumber(
                                                                tenant.users_count,
                                                            )}{' '}
                                                            akun
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                        {formatShortDateTime(
                                                            tenant.last_accessed_at,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        <div className="inline-flex items-center justify-end gap-1.5">
                                                            {canImpersonateRow ? (
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    className="h-8 text-xs"
                                                                    onClick={() =>
                                                                        setImpersonatingTenant(
                                                                            tenant,
                                                                        )
                                                                    }
                                                                >
                                                                    <LogIn
                                                                        className="mr-1 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Impersonate
                                                                </Button>
                                                            ) : null}

                                                            {canUpdateTenants ? (
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    className="h-8 text-xs"
                                                                    onClick={() =>
                                                                        setAttachingTenant(
                                                                            tenant,
                                                                        )
                                                                    }
                                                                >
                                                                    <UserPlus
                                                                        className="mr-1 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Attach User
                                                                </Button>
                                                            ) : null}

                                                            {canUpdateTenants ? (
                                                                <Button
                                                                    type="button"
                                                                    variant={
                                                                        tenant.is_active
                                                                            ? 'outline'
                                                                            : 'secondary'
                                                                    }
                                                                    size="sm"
                                                                    className="h-8 text-xs"
                                                                    disabled={
                                                                        isToggling
                                                                    }
                                                                    onClick={() =>
                                                                        handleQuickToggleStatus(
                                                                            tenant,
                                                                        )
                                                                    }
                                                                >
                                                                    {isToggling ? (
                                                                        <Spinner className="mr-1 size-3.5" />
                                                                    ) : (
                                                                        <Power
                                                                            className="mr-1 size-3.5"
                                                                            aria-hidden="true"
                                                                        />
                                                                    )}
                                                                    {tenant.is_active
                                                                        ? 'Suspend'
                                                                        : 'Aktifkan'}
                                                                </Button>
                                                            ) : null}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {tenants.map((tenant) => {
                                    const isToggling =
                                        togglingTenantId === tenant.id;
                                    const canImpersonateRow =
                                        canManageTenants &&
                                        tenant.is_active &&
                                        tenant.active_users_count > 0;

                                    return (
                                        <div
                                            key={tenant.id}
                                            className="space-y-3 p-4 text-xs tabular-nums"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="truncate font-medium text-foreground">
                                                        {tenant.name}
                                                    </p>
                                                    <p className="mt-0.5 truncate font-mono text-[11px] text-muted-foreground">
                                                        {tenant.domains_count >
                                                        0
                                                            ? `${tenant.primary_domain}.${baseDomain}`
                                                            : 'Belum ada domain'}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant="outline"
                                                    className={getLifecycleBadgeClass(
                                                        tenant.lifecycle_status,
                                                    )}
                                                >
                                                    {tenant.lifecycle_label}
                                                </Badge>
                                            </div>

                                            <div className="flex flex-wrap items-center justify-between gap-2 text-muted-foreground">
                                                <span>
                                                    {formatNumber(
                                                        tenant.active_users_count,
                                                    )}{' '}
                                                    /{' '}
                                                    {formatNumber(
                                                        tenant.users_count,
                                                    )}{' '}
                                                    akun aktif
                                                </span>
                                                <span>
                                                    {formatShortDateTime(
                                                        tenant.last_accessed_at,
                                                    )}
                                                </span>
                                            </div>

                                            <div className="flex flex-wrap gap-2">
                                                {canImpersonateRow ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="min-h-10 flex-1 text-xs"
                                                        onClick={() =>
                                                            setImpersonatingTenant(
                                                                tenant,
                                                            )
                                                        }
                                                    >
                                                        <LogIn
                                                            className="mr-1 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Impersonate
                                                    </Button>
                                                ) : null}

                                                {canUpdateTenants ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="min-h-10 flex-1 text-xs"
                                                        onClick={() =>
                                                            setAttachingTenant(
                                                                tenant,
                                                            )
                                                        }
                                                    >
                                                        <UserPlus
                                                            className="mr-1 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Attach User
                                                    </Button>
                                                ) : null}

                                                {canUpdateTenants ? (
                                                    <Button
                                                        type="button"
                                                        variant={
                                                            tenant.is_active
                                                                ? 'outline'
                                                                : 'secondary'
                                                        }
                                                        size="sm"
                                                        className="min-h-10 flex-1 text-xs"
                                                        disabled={isToggling}
                                                        onClick={() =>
                                                            handleQuickToggleStatus(
                                                                tenant,
                                                            )
                                                        }
                                                    >
                                                        {isToggling ? (
                                                            <Spinner className="mr-1 size-3.5" />
                                                        ) : (
                                                            <Power
                                                                className="mr-1 size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                        )}
                                                        {tenant.is_active
                                                            ? 'Suspend'
                                                            : 'Aktifkan'}
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <ImpersonateTenantDialog
                tenant={impersonatingTenant}
                baseDomain={baseDomain}
                onClose={() => setImpersonatingTenant(null)}
            />

            <ManageTenantDialog
                tenant={attachingTenant}
                baseDomain={baseDomain}
                availableUsers={availableUsers}
                initialTab="users"
                onClose={() => setAttachingTenant(null)}
            />
        </>
    );
}

TenantOperationsDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Operasional Tenant',
            href: tenantOperationsDashboardRoute(),
        },
    ],
};
