import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    ArrowRight,
    Building2,
    CheckCircle2,
    Clock,
    Layers,
    ShieldAlert,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import {
    Area,
    AreaChart,
    CartesianGrid,
    Cell,
    Pie,
    PieChart,
    XAxis,
    YAxis,
} from 'recharts';
import {
    ChartCard,
    DashboardHeader,
    KpiCard,
    type DashboardDateRangeOption,
} from '@/components/dashboard';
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
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import { index as aiQuotasIndexRoute } from '@/routes/central/ai-quotas';
import { index as queueMonitorIndexRoute } from '@/routes/central/queue-monitor';
import { index as centralUsersIndexRoute } from '@/routes/central/rbac/users';
import { index as systemAuditIndexRoute } from '@/routes/central/system-audit';
import { index as tenantsIndexRoute } from '@/routes/central/tenants';
import { picker as workspacePickerRoute } from '@/routes/workspace';
import type { Auth } from '@/types';

type CentralDashboardMetrics = {
    total_tenants: number;
    active_tenants: number;
    operational_tenants: number;
    onboarding_tenants: number;
    suspended_tenants: number;
    total_users: number;
    active_mapped_users: number;
    ai_tokens_used_month: number;
    ai_tokens_limit_month: number;
    ai_requests_month: number;
    ai_failed_requests_month: number;
    pending_jobs_count: number;
    failed_jobs_count: number;
    audit_today_count: number;
};

type TenantGrowthPoint = {
    period: string;
    label: string;
    new_tenants: number;
    cumulative_tenants: number;
};

type TenantStatusSlice = {
    status: 'active' | 'onboarding' | 'suspended';
    label: string;
    count: number;
    percentage: number;
};

type ActionableAlertRow = {
    id: string;
    severity: 'critical' | 'warning';
    category: 'ai_quota' | 'failed_jobs' | 'provisioning';
    category_label: string;
    title: string;
    description: string;
    target_name: string;
    metric_value: string;
    action_target: 'ai_quotas' | 'queue_monitor' | 'tenants';
    detected_at: string | null;
};

type RecentTenantRow = {
    id: string;
    name: string;
    slug: string;
    primary_domain: string;
    is_active: boolean;
    users_count: number;
    created_at: string;
};

type NearLimitTenantRow = {
    tenant_id: string;
    name: string;
    slug: string;
    tokens_used: number;
    monthly_token_limit: number;
    usage_percent: number;
    is_enabled: boolean;
};

type RecentAuditRow = {
    id: number;
    actor_name: string;
    action: string;
    action_label: string;
    tenant_name: string | null;
    summary: string | null;
    created_at: string;
};

type Props = {
    has_platform_access: boolean;
    period_month: string;
    growth_range: 'monthly' | 'weekly';
    active_driver: string;
    base_domain: string;
    metrics: CentralDashboardMetrics | null;
    tenant_growth_series: TenantGrowthPoint[];
    tenant_status_distribution: TenantStatusSlice[];
    actionable_alerts: ActionableAlertRow[];
    recent_tenants: RecentTenantRow[];
    near_limit_tenants: NearLimitTenantRow[];
    recent_audits: RecentAuditRow[];
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const DRIVER_LABELS: Record<string, string> = {
    gemini: 'Google Gemini',
    openai_compatible: 'OpenAI-Compatible',
    mock: 'Mock Deterministik',
};

const GROWTH_RANGE_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: 'monthly', label: '6 Bulan Terakhir' },
    { value: 'weekly', label: '8 Minggu Terakhir' },
];

const TENANT_GROWTH_CHART_CONFIG = {
    cumulative_tenants: {
        label: 'Total Instansi',
        color: 'var(--chart-1)',
    },
    new_tenants: {
        label: 'Instansi Baru',
        color: 'var(--chart-2)',
    },
} satisfies ChartConfig;

const TENANT_STATUS_CHART_CONFIG = {
    active: {
        label: 'Aktif',
        color: 'var(--chart-2)',
    },
    onboarding: {
        label: 'Onboarding',
        color: 'var(--chart-4)',
    },
    suspended: {
        label: 'Disuspend',
        color: 'var(--chart-5)',
    },
} satisfies ChartConfig;

const STATUS_FILL_MAP: Record<TenantStatusSlice['status'], string> = {
    active: 'var(--color-active)',
    onboarding: 'var(--color-onboarding)',
    suspended: 'var(--color-suspended)',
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

function formatShortDate(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(parsed);
}

function formatShortDateTime(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    }).format(parsed);
}

export default function CentralDashboard({
    has_platform_access: hasPlatformAccess,
    period_month: periodMonth,
    growth_range: growthRange,
    active_driver: activeDriver,
    base_domain: baseDomain,
    metrics,
    tenant_growth_series: tenantGrowthSeries,
    tenant_status_distribution: tenantStatusDistribution,
    actionable_alerts: actionableAlerts,
    recent_tenants: recentTenants,
    near_limit_tenants: nearLimitTenants,
    recent_audits: recentAudits,
}: Props) {
    const { auth } = usePage<{ auth?: Auth }>().props;
    const { can } = usePermission();

    const [isChangingGrowthRange, setIsChangingGrowthRange] = useState(false);
    const [isRefreshing, setIsRefreshing] = useState(false);

    const canViewTenants = can('tenants.view');
    const canViewAudit = can('system.audit.view');
    const canViewUsers = can('users.view');

    function handleGrowthRangeChange(nextRange: string): void {
        if (nextRange === growthRange) {
            return;
        }

        router.get(
            dashboard.url({ query: { growth_range: nextRange } }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                only: ['growth_range', 'tenant_growth_series'],
                onStart: () => setIsChangingGrowthRange(true),
                onFinish: () => setIsChangingGrowthRange(false),
            },
        );
    }

    function handleRefresh(): void {
        router.reload({
            onStart: () => setIsRefreshing(true),
            onFinish: () => setIsRefreshing(false),
        });
    }

    function resolveAlertAction(
        alert: ActionableAlertRow,
    ): { href: string; label: string } | null {
        if (alert.action_target === 'ai_quotas' && canViewTenants) {
            return { href: aiQuotasIndexRoute.url(), label: 'Atur Kuota' };
        }

        if (alert.action_target === 'queue_monitor' && canViewAudit) {
            return {
                href: queueMonitorIndexRoute.url(),
                label: 'Buka Antrean',
            };
        }

        if (alert.action_target === 'tenants' && canViewTenants) {
            return { href: tenantsIndexRoute.url(), label: 'Kelola Tenant' };
        }

        return null;
    }

    if (!hasPlatformAccess || !metrics) {
        return (
            <>
                <Head title="Dashboard Central" />

                <div className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-4 py-10 sm:px-6">
                    <div className="rounded-lg border border-border bg-card p-6">
                        <h1 className="text-xl font-semibold tracking-tight text-foreground">
                            Halo, {auth?.user?.name ?? 'Pengguna'}
                        </h1>
                        <p className="mt-2 text-sm text-muted-foreground">
                            Akun Anda saat ini tidak memiliki peran pengelola
                            platform Central. Jika akun Anda terdaftar pada
                            salah satu instansi, buka halaman Pilih Instansi
                            untuk masuk ke workspace tenant Anda.
                        </p>
                        <div className="mt-5">
                            <Button asChild size="sm">
                                <Link href={workspacePickerRoute.url()}>
                                    Buka Pilih Instansi
                                    <ArrowRight
                                        className="ml-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </Button>
                        </div>
                    </div>
                </div>
            </>
        );
    }

    const aiUsageRatio =
        metrics.ai_tokens_limit_month > 0
            ? Math.min(
                  100,
                  Math.round(
                      (metrics.ai_tokens_used_month /
                          metrics.ai_tokens_limit_month) *
                          1000,
                  ) / 10,
              )
            : 0;

    const aiTone =
        aiUsageRatio >= 100
            ? 'danger'
            : aiUsageRatio > 85
              ? 'warning'
              : 'default';

    const criticalAlertsCount = actionableAlerts.filter(
        (item) => item.severity === 'critical',
    ).length;

    const nonZeroStatusSlices = tenantStatusDistribution.filter(
        (slice) => slice.count > 0,
    );

    return (
        <>
            <Head title="Ringkasan Eksekutif Central" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Ringkasan Eksekutif Platform"
                    description={`Pemantauan pertumbuhan instansi, pemakaian kuota AI periode ${formatMonthLabel(periodMonth)}, dan peringatan operasional Central.`}
                    dateRange={growthRange}
                    dateRangeOptions={GROWTH_RANGE_OPTIONS}
                    onDateRangeChange={handleGrowthRangeChange}
                    dateRangeLabel="Pilih rentang grafik pertumbuhan tenant"
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <>
                            {canViewTenants ? (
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
                                        Kelola Instansi
                                    </Link>
                                </Button>
                            ) : null}
                            {canViewTenants ? (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <Link href={aiQuotasIndexRoute.url()}>
                                        <Activity
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Kuota AI
                                    </Link>
                                </Button>
                            ) : null}
                        </>
                    }
                />

                <section
                    aria-label="Metrik Utama Platform"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Instansi Aktif / Total"
                        value={metrics.active_tenants}
                        suffix={`/ ${formatNumber(metrics.total_tenants)}`}
                        icon={Building2}
                        href={
                            canViewTenants ? tenantsIndexRoute.url() : undefined
                        }
                        description={
                            metrics.onboarding_tenants > 0 ||
                            metrics.suspended_tenants > 0
                                ? `${formatNumber(metrics.onboarding_tenants)} onboarding, ${formatNumber(metrics.suspended_tenants)} disuspend`
                                : 'Seluruh instansi operasional'
                        }
                    />

                    <KpiCard
                        label="Pengguna Global"
                        value={metrics.total_users}
                        icon={Users}
                        href={
                            canViewUsers
                                ? centralUsersIndexRoute.url()
                                : undefined
                        }
                        description={`${formatNumber(metrics.active_mapped_users)} pemetaan aktif ke instansi`}
                    />

                    <KpiCard
                        label="Token AI Bulan Ini"
                        value={metrics.ai_tokens_used_month}
                        icon={Activity}
                        tone={aiTone}
                        href={
                            canViewTenants
                                ? aiQuotasIndexRoute.url()
                                : undefined
                        }
                        description={`${aiUsageRatio.toFixed(1)}% dari batas ${formatNumber(metrics.ai_tokens_limit_month)}`}
                    />

                    <KpiCard
                        label="Antrean & Job Gagal"
                        value={metrics.failed_jobs_count}
                        suffix="gagal"
                        icon={Clock}
                        tone={
                            metrics.failed_jobs_count > 0 ? 'danger' : 'default'
                        }
                        href={
                            canViewAudit
                                ? queueMonitorIndexRoute.url()
                                : undefined
                        }
                        description={`${formatNumber(metrics.pending_jobs_count)} job menunggu di antrean`}
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Bagaimana tren pertumbuhan instansi terdaftar?"
                        description={
                            growthRange === 'weekly'
                                ? 'Jumlah instansi baru dan akumulasi total dalam 8 minggu terakhir.'
                                : 'Jumlah instansi baru dan akumulasi total dalam 6 bulan terakhir.'
                        }
                        dateRange={growthRange}
                        dateRangeOptions={GROWTH_RANGE_OPTIONS}
                        onDateRangeChange={handleGrowthRangeChange}
                        dateRangeLabel="Periode tren pertumbuhan tenant"
                        isLoading={isChangingGrowthRange}
                        loadingMessage="Memuat tren pertumbuhan instansi..."
                        isEmpty={metrics.total_tenants === 0}
                        emptyTitle="Belum ada data pertumbuhan instansi"
                        emptyDescription="Daftarkan instansi pertama di Manajemen Tenant untuk mulai memantau tren pertumbuhan."
                        emptyAction={
                            canViewTenants ? (
                                <Button asChild size="sm" variant="outline">
                                    <Link href={tenantsIndexRoute.url()}>
                                        Tambah Instansi
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                        className="lg:col-span-8"
                    >
                        <ChartContainer
                            config={TENANT_GROWTH_CHART_CONFIG}
                            className="h-[270px] w-full"
                        >
                            <AreaChart
                                data={tenantGrowthSeries}
                                margin={{
                                    left: 4,
                                    right: 12,
                                    top: 10,
                                    bottom: 0,
                                }}
                            >
                                <CartesianGrid
                                    vertical={false}
                                    strokeDasharray="3 3"
                                />
                                <XAxis
                                    dataKey="label"
                                    tickLine={false}
                                    axisLine={false}
                                    tickMargin={8}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={36}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="dot" />
                                    }
                                />
                                <Area
                                    dataKey="cumulative_tenants"
                                    type="monotone"
                                    fill="var(--color-cumulative_tenants)"
                                    fillOpacity={0.14}
                                    stroke="var(--color-cumulative_tenants)"
                                    strokeWidth={2}
                                />
                                <Area
                                    dataKey="new_tenants"
                                    type="monotone"
                                    fill="var(--color-new_tenants)"
                                    fillOpacity={0.22}
                                    stroke="var(--color-new_tenants)"
                                    strokeWidth={2}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </AreaChart>
                        </ChartContainer>
                    </ChartCard>

                    <ChartCard
                        title="Bagaimana komposisi status instansi?"
                        description="Pecahan instansi operasional aktif, onboarding, dan disuspend."
                        isEmpty={metrics.total_tenants === 0}
                        emptyTitle="Belum ada instansi terdaftar"
                        emptyDescription="Distribusi status akan tampil otomatis setelah instansi pertama dibuat."
                        className="lg:col-span-4"
                    >
                        <div className="flex flex-col gap-4">
                            <div className="relative">
                                <ChartContainer
                                    config={TENANT_STATUS_CHART_CONFIG}
                                    className="mx-auto h-[200px] w-full max-w-[220px]"
                                >
                                    <PieChart>
                                        <ChartTooltip
                                            content={
                                                <ChartTooltipContent
                                                    hideLabel
                                                    nameKey="status"
                                                />
                                            }
                                        />
                                        <Pie
                                            data={nonZeroStatusSlices}
                                            dataKey="count"
                                            nameKey="status"
                                            innerRadius={56}
                                            outerRadius={82}
                                            paddingAngle={2}
                                            strokeWidth={1}
                                        >
                                            {nonZeroStatusSlices.map(
                                                (slice) => (
                                                    <Cell
                                                        key={slice.status}
                                                        fill={
                                                            STATUS_FILL_MAP[
                                                                slice.status
                                                            ]
                                                        }
                                                    />
                                                ),
                                            )}
                                        </Pie>
                                    </PieChart>
                                </ChartContainer>
                                <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center tabular-nums">
                                    <span className="text-2xl font-semibold tracking-tight text-foreground">
                                        {formatNumber(metrics.total_tenants)}
                                    </span>
                                    <span className="text-[11px] text-muted-foreground">
                                        Total Instansi
                                    </span>
                                </div>
                            </div>

                            <dl className="space-y-2 border-t border-border/60 pt-3 text-xs tabular-nums">
                                {tenantStatusDistribution.map((slice) => (
                                    <div
                                        key={slice.status}
                                        className="flex items-center justify-between gap-2"
                                    >
                                        <dt className="flex items-center gap-2 text-muted-foreground">
                                            <span
                                                className="size-2.5 shrink-0 rounded-[2px]"
                                                style={{
                                                    backgroundColor:
                                                        TENANT_STATUS_CHART_CONFIG[
                                                            slice.status
                                                        ].color,
                                                }}
                                                aria-hidden="true"
                                            />
                                            <span>{slice.label}</span>
                                        </dt>
                                        <dd className="font-medium text-foreground">
                                            {formatNumber(slice.count)}{' '}
                                            <span className="font-normal text-muted-foreground">
                                                ({slice.percentage.toFixed(1)}%)
                                            </span>
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </div>
                    </ChartCard>
                </div>

                <section
                    aria-label="Actionable Alerts Platform"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div className="flex items-start gap-2.5">
                            <ShieldAlert
                                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <div>
                                <h2 className="text-sm font-semibold text-foreground">
                                    Peringatan Operasional (Actionable Alerts)
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Prioritas tindak lanjut untuk kuota AI di
                                    atas 85%, job gagal di antrean, dan kendala
                                    provisioning instansi.
                                </p>
                            </div>
                        </div>

                        {actionableAlerts.length > 0 ? (
                            <div className="flex items-center gap-2 text-xs tabular-nums">
                                <Badge
                                    variant="outline"
                                    className={
                                        criticalAlertsCount > 0
                                            ? 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                            : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                    }
                                >
                                    {formatNumber(actionableAlerts.length)}{' '}
                                    peringatan aktif
                                </Badge>
                            </div>
                        ) : null}
                    </div>

                    {actionableAlerts.length === 0 ? (
                        <div className="flex items-center gap-2.5 px-4 py-6 text-xs text-muted-foreground">
                            <CheckCircle2
                                className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            <span>
                                Semua layanan dalam kondisi normal. Tidak ada
                                instansi di atas 85% kuota AI, job gagal, maupun
                                kendala provisioning.
                            </span>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Tingkat
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Kategori
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Masalah & Target
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Metrik
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Tindakan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {actionableAlerts.map((alert) => {
                                            const action =
                                                resolveAlertAction(alert);

                                            return (
                                                <tr
                                                    key={alert.id}
                                                    className="transition-colors hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <Badge
                                                            variant="outline"
                                                            className={
                                                                alert.severity ===
                                                                'critical'
                                                                    ? 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                                                    : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                            }
                                                        >
                                                            {alert.severity ===
                                                            'critical'
                                                                ? 'Kritis'
                                                                : 'Peringatan'}
                                                        </Badge>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                        {alert.category_label}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium text-foreground">
                                                            {alert.title}{' '}
                                                            <span className="font-normal text-muted-foreground">
                                                                (
                                                                {
                                                                    alert.target_name
                                                                }
                                                                )
                                                            </span>
                                                        </p>
                                                        <p className="mt-0.5 text-muted-foreground">
                                                            {alert.description}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3 font-medium whitespace-nowrap text-foreground">
                                                        {alert.metric_value}
                                                    </td>
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        {action ? (
                                                            <Button
                                                                asChild
                                                                variant="outline"
                                                                size="sm"
                                                                className="h-8 text-xs"
                                                            >
                                                                <Link
                                                                    href={
                                                                        action.href
                                                                    }
                                                                >
                                                                    {
                                                                        action.label
                                                                    }
                                                                    <ArrowRight
                                                                        className="ml-1 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Link>
                                                            </Button>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                Akses terbatas
                                                            </span>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {actionableAlerts.map((alert) => {
                                    const action = resolveAlertAction(alert);

                                    return (
                                        <div
                                            key={alert.id}
                                            className="space-y-2 p-4 text-xs tabular-nums"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex items-center gap-2">
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            alert.severity ===
                                                            'critical'
                                                                ? 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                                                : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                        }
                                                    >
                                                        {alert.severity ===
                                                        'critical'
                                                            ? 'Kritis'
                                                            : 'Peringatan'}
                                                    </Badge>
                                                    <span className="text-muted-foreground">
                                                        {alert.category_label}
                                                    </span>
                                                </div>
                                                <span className="font-medium text-foreground">
                                                    {alert.metric_value}
                                                </span>
                                            </div>
                                            <div>
                                                <p className="font-medium text-foreground">
                                                    {alert.title} (
                                                    {alert.target_name})
                                                </p>
                                                <p className="mt-0.5 text-muted-foreground">
                                                    {alert.description}
                                                </p>
                                            </div>
                                            {action ? (
                                                <Button
                                                    asChild
                                                    variant="outline"
                                                    size="sm"
                                                    className="min-h-10 w-full text-xs"
                                                >
                                                    <Link href={action.href}>
                                                        {action.label}
                                                        <ArrowRight
                                                            className="ml-1 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                    </Link>
                                                </Button>
                                            ) : null}
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <div className="space-y-6 lg:col-span-7">
                        <section className="rounded-lg border border-border bg-card">
                            <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                                <div>
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Instansi Terbaru
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        5 instansi terakhir yang terdaftar di
                                        Central DB.
                                    </p>
                                </div>
                                {canViewTenants ? (
                                    <Button
                                        asChild
                                        variant="ghost"
                                        size="sm"
                                        className="h-8 text-xs"
                                    >
                                        <Link href={tenantsIndexRoute.url()}>
                                            Lihat Semua
                                            <ArrowRight
                                                className="ml-1 size-3.5"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>

                            {recentTenants.length === 0 ? (
                                <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                                    Belum ada instansi terdaftar. Buat instansi
                                    pertama melalui halaman Manajemen Tenant.
                                </div>
                            ) : (
                                <div className="divide-y divide-border tabular-nums">
                                    {recentTenants.map((tenant) => (
                                        <div
                                            key={tenant.id}
                                            className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-xs"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-foreground">
                                                    {tenant.name}
                                                </p>
                                                <p className="mt-0.5 truncate font-mono text-[11px] text-muted-foreground">
                                                    {tenant.primary_domain}.
                                                    {baseDomain}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <span className="text-muted-foreground">
                                                    {formatNumber(
                                                        tenant.users_count,
                                                    )}{' '}
                                                    akun
                                                </span>
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        tenant.is_active
                                                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                            : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                                    }
                                                >
                                                    {tenant.is_active
                                                        ? 'Aktif'
                                                        : 'Disuspend'}
                                                </Badge>
                                                <span className="hidden text-muted-foreground sm:inline">
                                                    {formatShortDate(
                                                        tenant.created_at,
                                                    )}
                                                </span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>

                        <section className="rounded-lg border border-border bg-card">
                            <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                                <div>
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Instansi Mendekati Batas Kuota AI
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        Instansi dengan pemakaian token 80% ke
                                        atas pada{' '}
                                        {formatMonthLabel(periodMonth)}.
                                    </p>
                                </div>
                                {canViewTenants ? (
                                    <Button
                                        asChild
                                        variant="ghost"
                                        size="sm"
                                        className="h-8 text-xs"
                                    >
                                        <Link href={aiQuotasIndexRoute.url()}>
                                            Atur Kuota
                                            <ArrowRight
                                                className="ml-1 size-3.5"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>

                            {nearLimitTenants.length === 0 ? (
                                <div className="flex items-center gap-2.5 px-4 py-6 text-xs text-muted-foreground">
                                    <CheckCircle2
                                        className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                        aria-hidden="true"
                                    />
                                    <span>
                                        Seluruh instansi aktif berada di bawah
                                        80% batas kuota token AI bulan ini.
                                    </span>
                                </div>
                            ) : (
                                <div className="divide-y divide-border tabular-nums">
                                    {nearLimitTenants.map((item) => {
                                        const barWidth = Math.min(
                                            100,
                                            Math.max(0, item.usage_percent),
                                        );
                                        const overLimit =
                                            item.usage_percent >= 100 ||
                                            item.monthly_token_limit === 0;

                                        return (
                                            <div
                                                key={item.tenant_id}
                                                className="space-y-1.5 px-4 py-3 text-xs"
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <div className="flex items-center gap-1.5 font-medium text-foreground">
                                                        <AlertTriangle
                                                            className={`size-3.5 shrink-0 ${
                                                                overLimit
                                                                    ? 'text-rose-600 dark:text-rose-400'
                                                                    : 'text-amber-600 dark:text-amber-400'
                                                            }`}
                                                            aria-hidden="true"
                                                        />
                                                        <span>{item.name}</span>
                                                    </div>
                                                    <span className="font-medium text-foreground">
                                                        {formatNumber(
                                                            item.tokens_used,
                                                        )}{' '}
                                                        /{' '}
                                                        {formatNumber(
                                                            item.monthly_token_limit,
                                                        )}{' '}
                                                        (
                                                        {item.usage_percent.toFixed(
                                                            1,
                                                        )}
                                                        %)
                                                    </span>
                                                </div>
                                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                                    <div
                                                        className={`h-full rounded-full ${
                                                            overLimit
                                                                ? 'bg-rose-600 dark:bg-rose-500'
                                                                : 'bg-amber-500'
                                                        }`}
                                                        style={{
                                                            width: `${barWidth}%`,
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </section>
                    </div>

                    <div className="space-y-6 lg:col-span-5">
                        <section className="rounded-lg border border-border bg-card p-4">
                            <div className="flex items-center gap-2">
                                <Layers
                                    className="size-4 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <h2 className="text-sm font-semibold text-foreground">
                                    Kesehatan Layanan & AI Gateway
                                </h2>
                            </div>
                            <dl className="mt-3 space-y-2.5 text-xs tabular-nums">
                                <div className="flex items-center justify-between border-b border-border/60 pb-2">
                                    <dt className="text-muted-foreground">
                                        Driver AI Aktif
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {DRIVER_LABELS[activeDriver] ??
                                            activeDriver}
                                    </dd>
                                </div>
                                <div className="flex items-center justify-between border-b border-border/60 pb-2">
                                    <dt className="text-muted-foreground">
                                        Permintaan AI Bulan Ini
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {formatNumber(
                                            metrics.ai_requests_month,
                                        )}{' '}
                                        req (
                                        {formatNumber(
                                            metrics.ai_failed_requests_month,
                                        )}{' '}
                                        gagal/habis)
                                    </dd>
                                </div>
                                <div className="flex items-center justify-between border-b border-border/60 pb-2">
                                    <dt className="text-muted-foreground">
                                        Antrean Job Tertunda
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {formatNumber(
                                            metrics.pending_jobs_count,
                                        )}
                                    </dd>
                                </div>
                                <div className="flex items-center justify-between">
                                    <dt className="text-muted-foreground">
                                        Event Audit Hari Ini
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {formatNumber(
                                            metrics.audit_today_count,
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        </section>

                        {canViewAudit ? (
                            <section className="rounded-lg border border-border bg-card">
                                <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-3">
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Audit Terbaru
                                    </h2>
                                    <Button
                                        asChild
                                        variant="ghost"
                                        size="sm"
                                        className="h-7 text-xs"
                                    >
                                        <Link
                                            href={systemAuditIndexRoute.url()}
                                        >
                                            Semua Log
                                        </Link>
                                    </Button>
                                </div>

                                {recentAudits.length === 0 ? (
                                    <div className="px-4 py-6 text-center text-xs text-muted-foreground">
                                        Belum ada aktivitas audit yang tercatat.
                                    </div>
                                ) : (
                                    <div className="divide-y divide-border text-xs tabular-nums">
                                        {recentAudits.map((audit) => (
                                            <div
                                                key={audit.id}
                                                className="space-y-1 px-4 py-2.5"
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="font-medium text-foreground">
                                                        {audit.action_label}
                                                    </span>
                                                    <span className="text-[11px] text-muted-foreground">
                                                        {formatShortDateTime(
                                                            audit.created_at,
                                                        )}
                                                    </span>
                                                </div>
                                                <p className="line-clamp-2 text-muted-foreground">
                                                    {audit.summary ??
                                                        audit.tenant_name ??
                                                        audit.actor_name}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </section>
                        ) : null}
                    </div>
                </div>
            </div>
        </>
    );
}

CentralDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Ringkasan Eksekutif',
            href: dashboard(),
        },
    ],
};
