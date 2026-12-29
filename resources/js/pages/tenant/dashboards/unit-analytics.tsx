import { Head, router, usePage } from '@inertiajs/react';
import {
    BarChart3,
    Building2,
    Clock,
    Download,
    FileSpreadsheet,
    ShieldCheck,
    Timer,
} from 'lucide-react';
import { useState } from 'react';
import {
    Bar,
    BarChart,
    CartesianGrid,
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
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import { exportMethod as reportsExportRoute } from '@/routes/tenant/attendance/reports';
import { unitAnalytics as unitAnalyticsRoute } from '@/routes/tenant/dashboard';
import { index as policiesIndexRoute } from '@/routes/tenant/policies';
import type { TenancyState } from '@/types';

type UnitAnalyticsMetrics = {
    attendance_rate: number;
    punctuality_rate: number;
    avg_late_minutes: number;
    approved_overtime_hours: number;
    approved_overtime_requests_count: number;
    active_policies_count: number;
    scoped_units_count: number;
    total_records_in_month: number;
};

type MonthlyTrendPoint = {
    period: string;
    label: string;
    attendance_rate: number;
    punctuality_rate: number;
    total_records: number;
};

type UnitDisciplineRow = {
    unit_id: number;
    unit_name: string;
    on_time: number;
    late: number;
    leave_or_absent: number;
    attendance_rate: number;
    punctuality_rate: number;
};

type UnitOvertimeRow = {
    unit_id: number;
    unit_name: string;
    overtime_hours: number;
    requests_count: number;
};

type PolicyCoverageSummary = {
    total_active: number;
    has_default_policy: boolean;
    default_policy_name: string | null;
    by_pattern: Array<{
        pattern: string;
        label: string;
        count: number;
    }>;
};

type UnitSummaryTableRow = {
    unit_id: number;
    unit_name: string;
    unit_code: string | null;
    depth: number;
    active_members_count: number;
    total_records: number;
    on_time_count: number;
    late_count: number;
    leave_count: number;
    absent_count: number;
    attendance_rate: number;
    punctuality_rate: number;
    total_late_minutes: number;
    approved_overtime_hours: number;
    policy_name: string;
};

type UnitOption = {
    id: number;
    name: string;
    code: string | null;
    depth: number;
};

type Props = {
    scope: 'all' | 'unit';
    scope_label: string;
    selected_month: string;
    date_from: string;
    date_to: string;
    months_window: 3 | 6 | 12;
    selected_unit_id: number | null;
    timezone: string;
    metrics: UnitAnalyticsMetrics;
    monthly_trend_series: MonthlyTrendPoint[];
    unit_discipline_comparison: UnitDisciplineRow[];
    unit_overtime_series: UnitOvertimeRow[];
    policy_coverage: PolicyCoverageSummary;
    unit_summary_table: UnitSummaryTableRow[];
    unit_options: UnitOption[];
    generated_at: string;
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const MONTHS_WINDOW_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: '3', label: 'Tren 3 Bulan' },
    { value: '6', label: 'Tren 6 Bulan' },
    { value: '12', label: 'Tren 12 Bulan' },
];

const TREND_CHART_CONFIG = {
    attendance_rate: {
        label: 'Kehadiran (%)',
        color: 'var(--chart-1)',
    },
    punctuality_rate: {
        label: 'Ketepatan Waktu (%)',
        color: 'var(--chart-2)',
    },
} satisfies ChartConfig;

const DISCIPLINE_CHART_CONFIG = {
    on_time: {
        label: 'Tepat Waktu',
        color: 'var(--chart-2)',
    },
    late: {
        label: 'Terlambat',
        color: 'var(--chart-4)',
    },
    leave_or_absent: {
        label: 'Izin / Absen',
        color: 'var(--chart-5)',
    },
} satisfies ChartConfig;

const OVERTIME_CHART_CONFIG = {
    overtime_hours: {
        label: 'Jam Lembur Disetujui',
        color: 'var(--chart-3)',
    },
} satisfies ChartConfig;

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatMonthReadable(periodMonth: string): string {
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

function formatClockTime(iso: string, timezone: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return '-';
    }

    return new Intl.DateTimeFormat('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timezone,
    }).format(parsed);
}

export default function UnitAnalyticsDashboard({
    scope_label: scopeLabel,
    selected_month: selectedMonth,
    date_from: dateFrom,
    date_to: dateTo,
    months_window: monthsWindow,
    selected_unit_id: selectedUnitId,
    timezone,
    metrics,
    monthly_trend_series: monthlyTrendSeries,
    unit_discipline_comparison: unitDisciplineComparison,
    unit_overtime_series: unitOvertimeSeries,
    policy_coverage: policyCoverage,
    unit_summary_table: unitSummaryTable,
    unit_options: unitOptions,
    generated_at: generatedAt,
}: Props) {
    const { tenancy } = usePage<{ tenancy?: TenancyState }>().props;
    const { can } = usePermission();

    const [isRefreshing, setIsRefreshing] = useState(false);
    const [isFiltering, setIsFiltering] = useState(false);

    const terms = tenancy?.terminology ?? {};
    const unitLabel = terms.unit || 'Unit Kerja';
    const canExportReports = can('attendance_reports.export');
    const canViewPolicies = can('policies.view');

    function navigateWithQuery(nextQuery: {
        month?: string;
        months?: string;
        unit_id?: string | null;
    }): void {
        const resolvedUnitId =
            nextQuery.unit_id !== undefined
                ? nextQuery.unit_id
                : selectedUnitId !== null
                  ? String(selectedUnitId)
                  : null;

        const query: Record<string, string> = {
            month: nextQuery.month ?? selectedMonth,
            months: nextQuery.months ?? String(monthsWindow),
        };

        if (resolvedUnitId && resolvedUnitId !== 'all') {
            query.unit_id = resolvedUnitId;
        }

        router.get(
            unitAnalyticsRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsFiltering(true),
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleRefresh(): void {
        const query: Record<string, string> = {
            month: selectedMonth,
            months: String(monthsWindow),
            refresh: '1',
        };

        if (selectedUnitId !== null) {
            query.unit_id = String(selectedUnitId);
        }

        router.get(
            unitAnalyticsRoute.url({ query }),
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

    function buildExportUrl(
        format: 'csv' | 'pdf',
        unitIdOverride?: number,
    ): string {
        const query: Record<string, string> = {
            format,
            date_from: dateFrom,
            date_to: dateTo,
        };

        const targetUnitId = unitIdOverride ?? selectedUnitId;
        if (targetUnitId !== null) {
            query.unit_id = String(targetUnitId);
        }

        return reportsExportRoute.url({ query });
    }

    const hasTrendData = monthlyTrendSeries.some(
        (point) => point.total_records > 0,
    );

    return (
        <>
            <Head title="Dashboard Analitik Unit & Disiplin" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Dashboard Analitik Unit & Disiplin"
                    description={`Perbandingan kehadiran, ketepatan waktu, jam lembur disetujui, dan cakupan kebijakan periode ${formatMonthReadable(selectedMonth)}.`}
                    meta={`Cakupan: ${scopeLabel} | Diperbarui ${formatClockTime(generatedAt, timezone)} (${timezone})`}
                    dateRange={String(monthsWindow)}
                    dateRangeOptions={MONTHS_WINDOW_OPTIONS}
                    onDateRangeChange={(nextWindow) =>
                        navigateWithQuery({ months: nextWindow })
                    }
                    dateRangeLabel="Pilih rentang bulan untuk tren"
                    showAskAi={true}
                    askAiPrompt={`Bandingkan tingkat kedisiplinan dan jam lembur per ${unitLabel.toLowerCase()} pada bulan ${selectedMonth}`}
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <label
                                htmlFor="unit-analytics-month"
                                className="sr-only"
                            >
                                Pilih bulan periode analitik
                            </label>
                            <Input
                                id="unit-analytics-month"
                                type="month"
                                value={selectedMonth}
                                onChange={(event) => {
                                    if (event.target.value) {
                                        navigateWithQuery({
                                            month: event.target.value,
                                        });
                                    }
                                }}
                                disabled={isFiltering}
                                className="min-h-11 w-[10rem] text-xs tabular-nums sm:min-h-9"
                            />

                            {unitOptions.length > 1 ? (
                                <Select
                                    value={
                                        selectedUnitId !== null
                                            ? String(selectedUnitId)
                                            : 'all'
                                    }
                                    onValueChange={(value) =>
                                        navigateWithQuery({
                                            unit_id:
                                                value === 'all' ? null : value,
                                        })
                                    }
                                >
                                    <SelectTrigger
                                        aria-label={`Filter ${unitLabel.toLowerCase()}`}
                                        className="min-h-11 w-[11.5rem] text-xs sm:min-h-9"
                                    >
                                        <SelectValue
                                            placeholder={`Semua ${unitLabel}`}
                                        />
                                    </SelectTrigger>
                                    <SelectContent align="end">
                                        <SelectItem
                                            value="all"
                                            className="text-xs"
                                        >
                                            Semua {unitLabel}
                                        </SelectItem>
                                        {unitOptions.map((unit) => (
                                            <SelectItem
                                                key={unit.id}
                                                value={String(unit.id)}
                                                className="text-xs"
                                            >
                                                {'- '.repeat(unit.depth)}
                                                {unit.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            ) : null}

                            {canExportReports ? (
                                <>
                                    <Button
                                        asChild
                                        variant="outline"
                                        size="sm"
                                        className="min-h-11 sm:min-h-9"
                                    >
                                        <a href={buildExportUrl('csv')}>
                                            <FileSpreadsheet
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                            CSV
                                        </a>
                                    </Button>
                                    <Button
                                        asChild
                                        size="sm"
                                        className="min-h-11 sm:min-h-9"
                                    >
                                        <a href={buildExportUrl('pdf')}>
                                            <Download
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                            PDF
                                        </a>
                                    </Button>
                                </>
                            ) : null}
                        </div>
                    }
                />

                <section
                    aria-label="Metrik Utama Analitik Unit"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Tingkat Kehadiran"
                        value={`${metrics.attendance_rate.toFixed(1)}%`}
                        icon={BarChart3}
                        tone={
                            metrics.total_records_in_month === 0
                                ? 'default'
                                : metrics.attendance_rate >= 90
                                  ? 'success'
                                  : metrics.attendance_rate < 75
                                    ? 'warning'
                                    : 'default'
                        }
                        description={`${formatNumber(metrics.total_records_in_month)} catatan presensi di bulan ini`}
                    />

                    <KpiCard
                        label="Ketepatan Waktu"
                        value={`${metrics.punctuality_rate.toFixed(1)}%`}
                        icon={Clock}
                        tone={
                            metrics.total_records_in_month === 0
                                ? 'default'
                                : metrics.punctuality_rate >= 85
                                  ? 'success'
                                  : 'warning'
                        }
                        description={
                            metrics.avg_late_minutes > 0
                                ? `Rata-rata telat ${formatNumber(metrics.avg_late_minutes)} menit`
                                : 'Tidak ada keterlambatan tercatat'
                        }
                    />

                    <KpiCard
                        label="Lembur Disetujui"
                        value={metrics.approved_overtime_hours.toFixed(1)}
                        suffix="jam"
                        icon={Timer}
                        description={`${formatNumber(metrics.approved_overtime_requests_count)} pengajuan lembur disetujui`}
                    />

                    <KpiCard
                        label="Cakupan Kebijakan Aktif"
                        value={metrics.active_policies_count}
                        suffix="aturan"
                        icon={ShieldCheck}
                        href={
                            canViewPolicies
                                ? policiesIndexRoute.url()
                                : undefined
                        }
                        description={`Mencakup ${formatNumber(metrics.scoped_units_count)} ${unitLabel.toLowerCase()} aktif`}
                    />
                </section>

                <ChartCard
                    title="Bagaimana tren kehadiran dan ketepatan waktu multi-bulan?"
                    description={`Perbandingan persentase kehadiran dan ketepatan waktu selama ${monthsWindow} bulan hingga ${formatMonthReadable(selectedMonth)}.`}
                    isLoading={isFiltering}
                    loadingMessage="Memuat tren kehadiran multi-bulan..."
                    isEmpty={!hasTrendData}
                    emptyTitle="Belum ada histori presensi pada rentang bulan ini"
                    emptyDescription="Pilih bulan lain atau tunggu pencatatan presensi pada unit dalam cakupan Anda."
                >
                    <ChartContainer
                        config={TREND_CHART_CONFIG}
                        className="h-[260px] w-full"
                    >
                        <LineChart
                            data={monthlyTrendSeries}
                            margin={{
                                left: 4,
                                right: 16,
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
                                domain={[0, 100]}
                                tickLine={false}
                                axisLine={false}
                                width={38}
                            />
                            <ChartTooltip
                                content={
                                    <ChartTooltipContent indicator="line" />
                                }
                            />
                            <Line
                                dataKey="attendance_rate"
                                type="monotone"
                                stroke="var(--color-attendance_rate)"
                                strokeWidth={2}
                                dot={{ r: 3 }}
                                activeDot={{ r: 5 }}
                            />
                            <Line
                                dataKey="punctuality_rate"
                                type="monotone"
                                stroke="var(--color-punctuality_rate)"
                                strokeWidth={2}
                                dot={{ r: 3 }}
                                activeDot={{ r: 5 }}
                            />
                            <ChartLegend content={<ChartLegendContent />} />
                        </LineChart>
                    </ChartContainer>
                </ChartCard>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title={`Bagaimana perbandingan disiplin antar ${unitLabel.toLowerCase()}?`}
                        description="Jumlah catatan tepat waktu, terlambat, dan izin/absen per unit (maksimal 10 unit teratas)."
                        isLoading={isFiltering}
                        loadingMessage="Memuat perbandingan disiplin unit..."
                        isEmpty={unitDisciplineComparison.length === 0}
                        emptyTitle="Belum ada catatan disiplin pada bulan ini"
                        emptyDescription="Grafik perbandingan akan terisi setelah presensi unit tercatat pada periode terpilih."
                        className="lg:col-span-7"
                    >
                        <ChartContainer
                            config={DISCIPLINE_CHART_CONFIG}
                            className="h-[260px] w-full"
                        >
                            <BarChart
                                data={unitDisciplineComparison}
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
                                    dataKey="unit_name"
                                    tickLine={false}
                                    axisLine={false}
                                    tickMargin={8}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={34}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="dot" />
                                    }
                                />
                                <Bar
                                    dataKey="on_time"
                                    fill="var(--color-on_time)"
                                    radius={[3, 3, 0, 0]}
                                />
                                <Bar
                                    dataKey="late"
                                    fill="var(--color-late)"
                                    radius={[3, 3, 0, 0]}
                                />
                                <Bar
                                    dataKey="leave_or_absent"
                                    fill="var(--color-leave_or_absent)"
                                    radius={[3, 3, 0, 0]}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>

                    <ChartCard
                        title={`${unitLabel} mana yang mencatat jam lembur tertinggi?`}
                        description="Akumulasi jam lembur yang telah berstatus disetujui pada bulan terpilih."
                        isLoading={isFiltering}
                        loadingMessage="Memuat distribusi jam lembur..."
                        isEmpty={unitOvertimeSeries.length === 0}
                        emptyTitle="Belum ada lembur disetujui bulan ini"
                        emptyDescription="Jam lembur yang disetujui pada setiap unit akan muncul di sini."
                        className="lg:col-span-5"
                    >
                        <ChartContainer
                            config={OVERTIME_CHART_CONFIG}
                            className="h-[260px] w-full"
                        >
                            <BarChart
                                data={unitOvertimeSeries}
                                layout="vertical"
                                margin={{
                                    left: 8,
                                    right: 16,
                                    top: 8,
                                    bottom: 8,
                                }}
                            >
                                <CartesianGrid
                                    horizontal={false}
                                    strokeDasharray="3 3"
                                />
                                <XAxis
                                    type="number"
                                    tickLine={false}
                                    axisLine={false}
                                />
                                <YAxis
                                    type="category"
                                    dataKey="unit_name"
                                    tickLine={false}
                                    axisLine={false}
                                    width={116}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="dot" />
                                    }
                                />
                                <Bar
                                    dataKey="overtime_hours"
                                    fill="var(--color-overtime_hours)"
                                    radius={[0, 4, 4, 0]}
                                    maxBarSize={24}
                                />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>
                </div>

                <section
                    aria-label="Ringkasan Cakupan Kebijakan Presensi"
                    className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-card px-4 py-3 text-xs tabular-nums"
                >
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-semibold text-foreground">
                            Kebijakan Aktif:
                        </span>
                        {policyCoverage.by_pattern.map((item) => (
                            <Badge key={item.pattern} variant="outline">
                                {item.label}: {formatNumber(item.count)}
                            </Badge>
                        ))}
                    </div>
                    <span className="text-muted-foreground">
                        Kebijakan default:{' '}
                        <strong className="font-medium text-foreground">
                            {policyCoverage.default_policy_name ??
                                'Belum ditetapkan'}
                        </strong>
                    </span>
                </section>

                <section
                    aria-label={`Ringkasan Performa ${unitLabel}`}
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div className="flex items-start gap-2.5">
                            <Building2
                                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <div>
                                <h2 className="text-sm font-semibold text-foreground">
                                    Ringkasan Performa {unitLabel}
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Rincian kehadiran, ketepatan waktu, total
                                    menit telat, lembur disetujui, dan kebijakan
                                    berlaku per unit.
                                </p>
                            </div>
                        </div>
                        <Badge variant="outline" className="tabular-nums">
                            {formatNumber(unitSummaryTable.length)}{' '}
                            {unitLabel.toLowerCase()}
                        </Badge>
                    </div>

                    {unitSummaryTable.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Tidak ada {unitLabel.toLowerCase()} aktif dalam
                            cakupan akses Anda.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                {unitLabel}
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Anggota
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Kehadiran
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Tepat Waktu
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Total Telat
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Lembur
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Kebijakan
                                            </th>
                                            {canExportReports ? (
                                                <th className="px-4 py-2.5 text-right font-medium">
                                                    Ekspor
                                                </th>
                                            ) : null}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {unitSummaryTable.map((row) => (
                                            <tr
                                                key={row.unit_id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3">
                                                    <p className="font-medium text-foreground">
                                                        {row.depth > 0 ? (
                                                            <span className="mr-1 text-muted-foreground">
                                                                {'- '.repeat(
                                                                    row.depth,
                                                                )}
                                                            </span>
                                                        ) : null}
                                                        {row.unit_name}
                                                    </p>
                                                    {row.unit_code ? (
                                                        <p className="text-[11px] text-muted-foreground">
                                                            Kode:{' '}
                                                            {row.unit_code}
                                                        </p>
                                                    ) : null}
                                                </td>
                                                <td className="px-4 py-3 text-right text-foreground">
                                                    {formatNumber(
                                                        row.active_members_count,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right font-medium text-foreground">
                                                    {row.total_records > 0
                                                        ? `${row.attendance_rate.toFixed(1)}%`
                                                        : '-'}
                                                </td>
                                                <td className="px-4 py-3 text-right text-foreground">
                                                    {row.total_records > 0
                                                        ? `${row.punctuality_rate.toFixed(1)}%`
                                                        : '-'}
                                                </td>
                                                <td className="px-4 py-3 text-right text-muted-foreground">
                                                    {row.total_late_minutes > 0
                                                        ? `${formatNumber(row.total_late_minutes)} mnt`
                                                        : '-'}
                                                </td>
                                                <td className="px-4 py-3 text-right text-foreground">
                                                    {row.approved_overtime_hours >
                                                    0
                                                        ? `${row.approved_overtime_hours.toFixed(1)} jam`
                                                        : '-'}
                                                </td>
                                                <td className="px-4 py-3 text-muted-foreground">
                                                    {row.policy_name}
                                                </td>
                                                {canExportReports ? (
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        <Button
                                                            asChild
                                                            variant="outline"
                                                            size="sm"
                                                            className="h-7 text-[11px]"
                                                        >
                                                            <a
                                                                href={buildExportUrl(
                                                                    'csv',
                                                                    row.unit_id,
                                                                )}
                                                            >
                                                                CSV
                                                            </a>
                                                        </Button>
                                                    </td>
                                                ) : null}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {unitSummaryTable.map((row) => (
                                    <div
                                        key={row.unit_id}
                                        className="flex flex-col gap-1.5 px-4 py-3.5 text-xs tabular-nums"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <p className="font-medium text-foreground">
                                                    {row.unit_name}
                                                </p>
                                                <p className="text-[11px] text-muted-foreground">
                                                    {row.policy_name}
                                                </p>
                                            </div>
                                            <span className="font-semibold text-foreground">
                                                {row.total_records > 0
                                                    ? `${row.attendance_rate.toFixed(1)}%`
                                                    : '-'}
                                            </span>
                                        </div>
                                        <p className="text-[11px] text-muted-foreground">
                                            Tepat waktu:{' '}
                                            {row.total_records > 0
                                                ? `${row.punctuality_rate.toFixed(1)}%`
                                                : '-'}{' '}
                                            | Telat:{' '}
                                            {formatNumber(
                                                row.total_late_minutes,
                                            )}{' '}
                                            mnt | Lembur:{' '}
                                            {row.approved_overtime_hours.toFixed(
                                                1,
                                            )}{' '}
                                            jam
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>
        </>
    );
}

UnitAnalyticsDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Analitik Unit & Disiplin',
            href: unitAnalyticsRoute(),
        },
    ],
};
