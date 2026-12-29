import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    CheckCircle2,
    Cpu,
    Gauge,
    SlidersHorizontal,
    Zap,
} from 'lucide-react';
import { useState } from 'react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    Line,
    LineChart,
    XAxis,
    YAxis,
} from 'recharts';
import {
    ChartCard,
    DashboardHeader,
    KpiCard,
    type DashboardDateRangeOption,
} from '@/components/dashboard';
import InputError from '@/components/input-error';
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
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import {
    index as aiQuotasIndexRoute,
    update as updateAiQuotaRoute,
} from '@/routes/central/ai-quotas';
import { aiAnalytics as aiAnalyticsDashboardRoute } from '@/routes/central/dashboard';

type AiAnalyticsMetrics = {
    total_requests: number;
    success_requests: number;
    total_tokens: number;
    prompt_tokens: number;
    completion_tokens: number;
    tenants_over_85_count: number;
    error_and_rate_limit_count: number;
    failed_requests_count: number;
    quota_exceeded_count: number;
    avg_latency_ms: number;
};

type DailyUsagePoint = {
    date: string;
    label: string;
    requests: number;
    tokens: number;
    errors: number;
};

type FeatureBreakdownRow = {
    feature: string;
    label: string;
    requests: number;
    tokens: number;
    share_percent: number;
    avg_latency_ms: number;
    errors: number;
};

type DriverLatencyRow = {
    driver: string;
    label: string;
    requests: number;
    avg_latency_ms: number;
    error_rate_percent: number;
};

type TopConsumingTenantRow = {
    tenant_id: string;
    name: string;
    slug: string;
    period_month: string;
    tokens_used: number;
    monthly_token_limit: number;
    remaining_tokens: number;
    usage_percent: number;
    is_enabled: boolean;
    requests_in_range: number;
    errors_in_range: number;
};

type RecentAiErrorLogRow = {
    id: number;
    tenant_id: string;
    tenant_name: string;
    feature: string;
    feature_label: string;
    model: string;
    status: string;
    latency_ms: number;
    error_message: string | null;
    created_at: string | null;
};

type Props = {
    range: '7d' | '14d' | '30d';
    period_month: string;
    active_driver: string;
    default_monthly_token_limit: number;
    metrics: AiAnalyticsMetrics;
    daily_usage_series: DailyUsagePoint[];
    feature_breakdown: FeatureBreakdownRow[];
    driver_latency: DriverLatencyRow[];
    top_consuming_tenants: TopConsumingTenantRow[];
    recent_error_logs: RecentAiErrorLogRow[];
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const RANGE_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: '7d', label: '7 Hari Terakhir' },
    { value: '14d', label: '14 Hari Terakhir' },
    { value: '30d', label: '30 Hari Terakhir' },
];

const DRIVER_LABELS: Record<string, string> = {
    gemini: 'Google Gemini',
    openai_compatible: 'OpenAI-Compatible',
    mock: 'Mock Deterministik',
};

const TOKEN_PRESETS = [250_000, 500_000, 1_000_000, 2_500_000];

const USAGE_TREND_CHART_CONFIG = {
    requests: {
        label: 'Permintaan',
        color: 'var(--chart-1)',
    },
    tokens: {
        label: 'Total Token',
        color: 'var(--chart-2)',
    },
    errors: {
        label: 'Error / Limit',
        color: 'var(--chart-5)',
    },
} satisfies ChartConfig;

const FEATURE_CHART_CONFIG = {
    requests: {
        label: 'Permintaan',
        color: 'var(--chart-1)',
    },
} satisfies ChartConfig;

const FEATURE_BAR_COLORS = [
    'var(--chart-1)',
    'var(--chart-2)',
    'var(--chart-3)',
    'var(--chart-4)',
];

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
        return '-';
    }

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

export default function AiAnalyticsDashboard({
    range,
    period_month: periodMonth,
    active_driver: activeDriver,
    metrics,
    daily_usage_series: dailyUsageSeries,
    feature_breakdown: featureBreakdown,
    driver_latency: driverLatency,
    top_consuming_tenants: topConsumingTenants,
    recent_error_logs: recentErrorLogs,
}: Props) {
    const { can } = usePermission();
    const canUpdateQuotas = can('tenants.update');
    const canViewQuotas = can('tenants.view');

    const [isChangingRange, setIsChangingRange] = useState(false);
    const [isRefreshing, setIsRefreshing] = useState(false);
    const [adjustingTenant, setAdjustingTenant] =
        useState<TopConsumingTenantRow | null>(null);

    const quotaForm = useForm({
        period_month: periodMonth,
        monthly_token_limit: '500000',
        is_enabled: true,
        reset_usage: false,
    });

    const quotaErrors = quotaForm.errors as Record<string, string | undefined>;

    function handleRangeChange(nextRange: string): void {
        if (nextRange === range) {
            return;
        }

        router.get(
            aiAnalyticsDashboardRoute.url({ query: { range: nextRange } }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsChangingRange(true),
                onFinish: () => setIsChangingRange(false),
            },
        );
    }

    function handleRefresh(): void {
        router.get(
            aiAnalyticsDashboardRoute.url({
                query: { range, refresh: '1' },
            }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setIsRefreshing(true),
                onFinish: () => setIsRefreshing(false),
            },
        );
    }

    function openAdjustQuota(tenant: TopConsumingTenantRow): void {
        quotaForm.clearErrors();
        quotaForm.setData({
            period_month: tenant.period_month,
            monthly_token_limit: String(tenant.monthly_token_limit),
            is_enabled: tenant.is_enabled,
            reset_usage: false,
        });
        setAdjustingTenant(tenant);
    }

    function closeAdjustQuota(): void {
        if (quotaForm.processing) {
            return;
        }
        setAdjustingTenant(null);
    }

    function handleAdjustQuotaSubmit(
        event: React.FormEvent<HTMLFormElement>,
    ): void {
        event.preventDefault();
        if (!adjustingTenant || quotaForm.processing) {
            return;
        }

        quotaForm.transform((data) => ({
            period_month: data.period_month,
            monthly_token_limit: Number(data.monthly_token_limit),
            is_enabled: data.is_enabled,
            reset_usage: data.reset_usage,
        }));

        quotaForm.patch(updateAiQuotaRoute.url(adjustingTenant.tenant_id), {
            preserveScroll: true,
            onSuccess: () => setAdjustingTenant(null),
        });
    }

    const activeRangeLabel =
        RANGE_OPTIONS.find((item) => item.value === range)?.label ??
        '30 Hari Terakhir';

    const hasAnyFeatureTraffic = featureBreakdown.some(
        (item) => item.requests > 0,
    );

    return (
        <>
            <Head title="Analitik & Kuota AI" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Analitik & Kuota AI"
                    description={`Pantau konsumsi token, distribusi fitur AI, latensi driver (${DRIVER_LABELS[activeDriver] ?? activeDriver}), dan batas kuota periode ${formatMonthLabel(periodMonth)}.`}
                    dateRange={range}
                    dateRangeOptions={RANGE_OPTIONS}
                    onDateRangeChange={handleRangeChange}
                    dateRangeLabel="Pilih rentang hari analitik AI"
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        canViewQuotas ? (
                            <Button
                                asChild
                                size="sm"
                                className="min-h-11 sm:min-h-9"
                            >
                                <Link href={aiQuotasIndexRoute.url()}>
                                    <SlidersHorizontal
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Panel Kuota AI
                                </Link>
                            </Button>
                        ) : null
                    }
                />

                <section
                    aria-label="Metrik Utama AI Platform"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label={`Permintaan AI (${activeRangeLabel})`}
                        value={metrics.total_requests}
                        icon={Activity}
                        description={`${formatNumber(metrics.success_requests)} berhasil, rata-rata ${formatNumber(metrics.avg_latency_ms)} ms`}
                    />

                    <KpiCard
                        label={`Total Token (${activeRangeLabel})`}
                        value={metrics.total_tokens}
                        icon={Cpu}
                        description={`Input ${formatNumber(metrics.prompt_tokens)} / Output ${formatNumber(metrics.completion_tokens)}`}
                    />

                    <KpiCard
                        label="Instansi > 85% Kuota"
                        value={metrics.tenants_over_85_count}
                        icon={Gauge}
                        tone={
                            metrics.tenants_over_85_count > 0
                                ? 'warning'
                                : 'default'
                        }
                        description={`Periode kuota ${formatMonthLabel(periodMonth)}`}
                    />

                    <KpiCard
                        label="Error & Rate Limit"
                        value={metrics.error_and_rate_limit_count}
                        icon={Zap}
                        tone={
                            metrics.error_and_rate_limit_count > 0
                                ? 'danger'
                                : 'default'
                        }
                        description={`${formatNumber(metrics.failed_requests_count)} gagal, ${formatNumber(metrics.quota_exceeded_count)} kuota habis`}
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Bagaimana tren permintaan, token, dan error AI harian?"
                        description={`Agregasi harian dari sys_ai_usage_logs pada ${activeRangeLabel.toLowerCase()}.`}
                        dateRange={range}
                        dateRangeOptions={RANGE_OPTIONS}
                        onDateRangeChange={handleRangeChange}
                        dateRangeLabel="Periode grafik penggunaan AI harian"
                        isLoading={isChangingRange}
                        loadingMessage="Memuat tren penggunaan AI..."
                        isEmpty={metrics.total_requests === 0}
                        emptyTitle="Belum ada aktivitas AI pada periode ini"
                        emptyDescription="Pilih rentang hari lebih panjang atau tunggu pemanggilan Command Bar, OCR Surat, atau Fraud Scoring tercatat."
                        className="lg:col-span-8"
                    >
                        <ChartContainer
                            config={USAGE_TREND_CHART_CONFIG}
                            className="h-[290px] w-full"
                        >
                            <LineChart
                                data={dailyUsageSeries}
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
                                    minTickGap={24}
                                />
                                <YAxis
                                    yAxisId="requests"
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={36}
                                />
                                <YAxis
                                    yAxisId="tokens"
                                    orientation="right"
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={52}
                                    tickFormatter={(value: number) =>
                                        value >= 1000
                                            ? `${(value / 1000).toFixed(0)}k`
                                            : String(value)
                                    }
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="line" />
                                    }
                                />
                                <Line
                                    yAxisId="requests"
                                    dataKey="requests"
                                    type="monotone"
                                    stroke="var(--color-requests)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <Line
                                    yAxisId="tokens"
                                    dataKey="tokens"
                                    type="monotone"
                                    stroke="var(--color-tokens)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <Line
                                    yAxisId="requests"
                                    dataKey="errors"
                                    type="monotone"
                                    stroke="var(--color-errors)"
                                    strokeWidth={1.75}
                                    strokeDasharray="4 4"
                                    dot={false}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </LineChart>
                        </ChartContainer>
                    </ChartCard>

                    <ChartCard
                        title="Fitur AI mana yang paling aktif?"
                        description="Volume permintaan per fitur dan rata-rata latensi per driver."
                        isEmpty={!hasAnyFeatureTraffic}
                        emptyTitle="Belum ada pemakaian fitur AI"
                        emptyDescription="Distribusi Command Bar, OCR Surat, Draf Kebijakan, dan Fraud Scoring akan tampil saat log masuk."
                        className="lg:col-span-4"
                        footer={
                            driverLatency.length > 0 ? (
                                <div className="space-y-1.5 tabular-nums">
                                    <p className="font-medium text-foreground">
                                        Rata-Rata Latensi per Driver
                                    </p>
                                    <dl className="space-y-1">
                                        {driverLatency.map((driver) => (
                                            <div
                                                key={driver.driver}
                                                className="flex items-center justify-between gap-2"
                                            >
                                                <dt className="text-muted-foreground">
                                                    {driver.label} (
                                                    {formatNumber(
                                                        driver.requests,
                                                    )}{' '}
                                                    req)
                                                </dt>
                                                <dd className="font-medium text-foreground">
                                                    {formatNumber(
                                                        driver.avg_latency_ms,
                                                    )}{' '}
                                                    ms
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </div>
                            ) : undefined
                        }
                    >
                        <div className="space-y-3">
                            <ChartContainer
                                config={FEATURE_CHART_CONFIG}
                                className="h-[195px] w-full"
                            >
                                <BarChart
                                    data={featureBreakdown}
                                    layout="vertical"
                                    margin={{
                                        left: 4,
                                        right: 12,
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
                                        dataKey="label"
                                        type="category"
                                        width={108}
                                        tickLine={false}
                                        axisLine={false}
                                    />
                                    <ChartTooltip
                                        content={<ChartTooltipContent />}
                                    />
                                    <Bar
                                        dataKey="requests"
                                        radius={[0, 4, 4, 0]}
                                        barSize={18}
                                    >
                                        {featureBreakdown.map((entry, idx) => (
                                            <Cell
                                                key={entry.feature}
                                                fill={
                                                    FEATURE_BAR_COLORS[
                                                        idx %
                                                            FEATURE_BAR_COLORS.length
                                                    ]
                                                }
                                            />
                                        ))}
                                    </Bar>
                                </BarChart>
                            </ChartContainer>

                            <dl className="space-y-1.5 border-t border-border/60 pt-2.5 text-xs tabular-nums">
                                {featureBreakdown.map((item) => (
                                    <div
                                        key={item.feature}
                                        className="flex items-center justify-between gap-2"
                                    >
                                        <dt className="text-muted-foreground">
                                            {item.label}
                                        </dt>
                                        <dd className="font-medium text-foreground">
                                            {formatNumber(item.tokens)} tok{' '}
                                            <span className="font-normal text-muted-foreground">
                                                ({item.avg_latency_ms} ms)
                                            </span>
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </div>
                    </ChartCard>
                </div>

                <section
                    aria-label="Top Consuming Tenants"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Instansi dengan Konsumsi Token Tertinggi
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                10 instansi teratas berdasarkan pemakaian kuota
                                periode {formatMonthLabel(periodMonth)}.
                            </p>
                        </div>
                    </div>

                    {topConsumingTenants.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Belum ada instansi terdaftar untuk dipantau kuota
                            AI-nya.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Instansi
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Pemakaian Kuota Bulan Ini
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Request ({activeRangeLabel})
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Status AI
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Tindakan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {topConsumingTenants.map((tenant) => {
                                            const barWidth = Math.min(
                                                100,
                                                Math.max(
                                                    0,
                                                    tenant.usage_percent,
                                                ),
                                            );
                                            const isCritical =
                                                tenant.usage_percent >= 100 ||
                                                tenant.monthly_token_limit ===
                                                    0;
                                            const isWarning =
                                                !isCritical &&
                                                tenant.usage_percent > 85;

                                            return (
                                                <tr
                                                    key={tenant.tenant_id}
                                                    className="transition-colors hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium text-foreground">
                                                            {tenant.name}
                                                        </p>
                                                        <p className="mt-0.5 font-mono text-[11px] text-muted-foreground">
                                                            {tenant.slug}
                                                        </p>
                                                    </td>
                                                    <td className="min-w-[230px] px-4 py-3">
                                                        <div className="flex items-center justify-between gap-2">
                                                            <span className="font-medium text-foreground">
                                                                {formatNumber(
                                                                    tenant.tokens_used,
                                                                )}{' '}
                                                                /{' '}
                                                                {formatNumber(
                                                                    tenant.monthly_token_limit,
                                                                )}
                                                            </span>
                                                            <span
                                                                className={
                                                                    isCritical
                                                                        ? 'font-medium text-rose-700 dark:text-rose-400'
                                                                        : isWarning
                                                                          ? 'font-medium text-amber-700 dark:text-amber-400'
                                                                          : 'text-muted-foreground'
                                                                }
                                                            >
                                                                {tenant.usage_percent.toFixed(
                                                                    1,
                                                                )}
                                                                %
                                                            </span>
                                                        </div>
                                                        <div className="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                                            <div
                                                                className={`h-full rounded-full ${
                                                                    isCritical
                                                                        ? 'bg-rose-600 dark:bg-rose-500'
                                                                        : isWarning
                                                                          ? 'bg-amber-500'
                                                                          : 'bg-primary'
                                                                }`}
                                                                style={{
                                                                    width: `${barWidth}%`,
                                                                }}
                                                            />
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <span className="font-medium text-foreground">
                                                            {formatNumber(
                                                                tenant.requests_in_range,
                                                            )}
                                                        </span>
                                                        {tenant.errors_in_range >
                                                        0 ? (
                                                            <span className="ml-1.5 text-rose-700 dark:text-rose-400">
                                                                (
                                                                {formatNumber(
                                                                    tenant.errors_in_range,
                                                                )}{' '}
                                                                error)
                                                            </span>
                                                        ) : null}
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <Badge
                                                            variant="outline"
                                                            className={
                                                                tenant.is_enabled
                                                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                                    : 'border-border bg-muted text-muted-foreground'
                                                            }
                                                        >
                                                            {tenant.is_enabled
                                                                ? 'Aktif'
                                                                : 'Nonaktif'}
                                                        </Badge>
                                                    </td>
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        {canUpdateQuotas ? (
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                className="h-8 text-xs"
                                                                onClick={() =>
                                                                    openAdjustQuota(
                                                                        tenant,
                                                                    )
                                                                }
                                                            >
                                                                <SlidersHorizontal
                                                                    className="mr-1 size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                                Adjust Quota
                                                            </Button>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                Baca saja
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
                                {topConsumingTenants.map((tenant) => {
                                    const barWidth = Math.min(
                                        100,
                                        Math.max(0, tenant.usage_percent),
                                    );
                                    const isCritical =
                                        tenant.usage_percent >= 100 ||
                                        tenant.monthly_token_limit === 0;

                                    return (
                                        <div
                                            key={tenant.tenant_id}
                                            className="space-y-2.5 p-4 text-xs tabular-nums"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div>
                                                    <p className="font-medium text-foreground">
                                                        {tenant.name}
                                                    </p>
                                                    <p className="font-mono text-[11px] text-muted-foreground">
                                                        {tenant.slug}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        tenant.is_enabled
                                                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                            : 'border-border bg-muted text-muted-foreground'
                                                    }
                                                >
                                                    {tenant.is_enabled
                                                        ? 'Aktif'
                                                        : 'Nonaktif'}
                                                </Badge>
                                            </div>
                                            <div className="space-y-1">
                                                <div className="flex justify-between">
                                                    <span>
                                                        {formatNumber(
                                                            tenant.tokens_used,
                                                        )}{' '}
                                                        /{' '}
                                                        {formatNumber(
                                                            tenant.monthly_token_limit,
                                                        )}
                                                    </span>
                                                    <span className="font-medium">
                                                        {tenant.usage_percent.toFixed(
                                                            1,
                                                        )}
                                                        %
                                                    </span>
                                                </div>
                                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                                    <div
                                                        className={`h-full rounded-full ${
                                                            isCritical
                                                                ? 'bg-rose-600'
                                                                : 'bg-primary'
                                                        }`}
                                                        style={{
                                                            width: `${barWidth}%`,
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                            {canUpdateQuotas ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="min-h-10 w-full text-xs"
                                                    onClick={() =>
                                                        openAdjustQuota(tenant)
                                                    }
                                                >
                                                    <SlidersHorizontal
                                                        className="mr-1.5 size-3.5"
                                                        aria-hidden="true"
                                                    />
                                                    Adjust Quota
                                                </Button>
                                            ) : null}
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>

                <section
                    aria-label="Recent AI Error Logs"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div className="flex items-start gap-2">
                            <AlertTriangle
                                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <div>
                                <h2 className="text-sm font-semibold text-foreground">
                                    Log Error & Rate-Limit AI Terbaru
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Hingga 20 kegagalan pemanggilan atau kuota
                                    habis terbaru dalam{' '}
                                    {activeRangeLabel.toLowerCase()}.
                                </p>
                            </div>
                        </div>
                    </div>

                    {recentErrorLogs.length === 0 ? (
                        <div className="flex items-center gap-2.5 px-4 py-6 text-xs text-muted-foreground">
                            <CheckCircle2
                                className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            <span>
                                Tidak ada error atau batas kuota AI terlampaui
                                pada {activeRangeLabel.toLowerCase()}.
                            </span>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Waktu
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Instansi
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Fitur & Model
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Status
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Latensi
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Pesan Error
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {recentErrorLogs.map((log) => (
                                            <tr
                                                key={log.id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                    {formatShortDateTime(
                                                        log.created_at,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 font-medium whitespace-nowrap text-foreground">
                                                    {log.tenant_name}
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <p className="font-medium text-foreground">
                                                        {log.feature_label}
                                                    </p>
                                                    <p className="font-mono text-[11px] text-muted-foreground">
                                                        {log.model}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            log.status ===
                                                            'quota_exceeded'
                                                                ? 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                                : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                                        }
                                                    >
                                                        {log.status ===
                                                        'quota_exceeded'
                                                            ? 'Kuota Habis'
                                                            : 'Gagal'}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                    {formatNumber(
                                                        log.latency_ms,
                                                    )}{' '}
                                                    ms
                                                </td>
                                                <td className="max-w-sm px-4 py-3 text-muted-foreground">
                                                    <p className="line-clamp-2">
                                                        {log.error_message ??
                                                            'Tanpa detail pesan error'}
                                                    </p>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {recentErrorLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="space-y-1.5 p-4 text-xs tabular-nums"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-medium text-foreground">
                                                {log.tenant_name}
                                            </span>
                                            <Badge
                                                variant="outline"
                                                className={
                                                    log.status ===
                                                    'quota_exceeded'
                                                        ? 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                        : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                                }
                                            >
                                                {log.status === 'quota_exceeded'
                                                    ? 'Kuota Habis'
                                                    : 'Gagal'}
                                            </Badge>
                                        </div>
                                        <p className="text-muted-foreground">
                                            {log.feature_label} ({log.model}) •{' '}
                                            {formatNumber(log.latency_ms)} ms •{' '}
                                            {formatShortDateTime(
                                                log.created_at,
                                            )}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {log.error_message ??
                                                'Tanpa detail pesan error'}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <Dialog
                open={adjustingTenant !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        closeAdjustQuota();
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    {adjustingTenant ? (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    Atur Kuota AI: {adjustingTenant.name}
                                </DialogTitle>
                                <DialogDescription className="text-xs">
                                    Periode{' '}
                                    {formatMonthLabel(
                                        adjustingTenant.period_month,
                                    )}
                                    . Pemakaian saat ini{' '}
                                    {formatNumber(adjustingTenant.tokens_used)}{' '}
                                    token.
                                </DialogDescription>
                            </DialogHeader>

                            <form
                                onSubmit={handleAdjustQuotaSubmit}
                                className="space-y-4"
                            >
                                <div className="space-y-2">
                                    <Label htmlFor="adjust-quota-limit">
                                        Batas Token Bulanan
                                    </Label>
                                    <Input
                                        id="adjust-quota-limit"
                                        type="number"
                                        min={0}
                                        step={1000}
                                        value={
                                            quotaForm.data.monthly_token_limit
                                        }
                                        onChange={(event) =>
                                            quotaForm.setData(
                                                'monthly_token_limit',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <div className="flex flex-wrap gap-1.5">
                                        {TOKEN_PRESETS.map((preset) => (
                                            <Button
                                                key={preset}
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="h-7 text-[11px] tabular-nums"
                                                onClick={() =>
                                                    quotaForm.setData(
                                                        'monthly_token_limit',
                                                        String(preset),
                                                    )
                                                }
                                            >
                                                {formatNumber(preset)}
                                            </Button>
                                        ))}
                                    </div>
                                    <InputError
                                        message={
                                            quotaErrors.monthly_token_limit
                                        }
                                    />
                                </div>

                                <div className="space-y-2.5">
                                    <label className="flex items-center gap-2.5 text-xs">
                                        <Checkbox
                                            checked={quotaForm.data.is_enabled}
                                            onCheckedChange={(checked) =>
                                                quotaForm.setData(
                                                    'is_enabled',
                                                    checked === true,
                                                )
                                            }
                                        />
                                        <span>
                                            Aktifkan layanan AI untuk instansi
                                            ini
                                        </span>
                                    </label>

                                    <label className="flex items-center gap-2.5 text-xs">
                                        <Checkbox
                                            checked={quotaForm.data.reset_usage}
                                            onCheckedChange={(checked) =>
                                                quotaForm.setData(
                                                    'reset_usage',
                                                    checked === true,
                                                )
                                            }
                                        />
                                        <span>
                                            Reset pemakaian token bulan ini ke 0
                                        </span>
                                    </label>
                                </div>

                                <DialogFooter className="gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={closeAdjustQuota}
                                        disabled={quotaForm.processing}
                                    >
                                        Batal
                                    </Button>
                                    <Button
                                        type="submit"
                                        disabled={quotaForm.processing}
                                    >
                                        {quotaForm.processing ? (
                                            <Spinner className="mr-1.5 size-4" />
                                        ) : null}
                                        Simpan Kuota
                                    </Button>
                                </DialogFooter>
                            </form>
                        </>
                    ) : null}
                </DialogContent>
            </Dialog>
        </>
    );
}

AiAnalyticsDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Analitik & Kuota AI',
            href: aiAnalyticsDashboardRoute(),
        },
    ],
};
