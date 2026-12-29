import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    FileText,
    MapPinOff,
    ShieldAlert,
    Smartphone,
    Wrench,
} from 'lucide-react';
import { useState } from 'react';
import {
    CartesianGrid,
    Cell,
    Line,
    LineChart,
    Pie,
    PieChart,
    XAxis,
    YAxis,
} from 'recharts';
import {
    FRAUD_REVIEW_STATUS_META,
    FRAUD_RISK_LEVEL_META,
    FraudAssessmentDialog,
} from '@/components/attendance/fraud-assessment-dialog';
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
import { index as reportsIndexRoute } from '@/routes/tenant/attendance/reports';
import { index as auditLogsIndexRoute } from '@/routes/tenant/audit-logs';
import { integrityFraud as integrityFraudRoute } from '@/routes/tenant/dashboard';
import type {
    AttendanceReportRecord,
    FraudReviewStatus,
    FraudRiskLevel,
    TenancyState,
} from '@/types';

type IntegrityMetrics = {
    pending_review_count: number;
    high_critical_pending_count: number;
    total_assessed_in_range: number;
    high_critical_in_range_count: number;
    confirmed_fraud_in_range_count: number;
    location_anomalies_in_range_count: number;
    unresolved_anomalies_count: number;
    device_resets_in_range_count: number;
    manual_overrides_in_range_count: number;
};

type RiskDistributionSlice = {
    risk_level: FraudRiskLevel;
    label: string;
    count: number;
    percentage: number;
};

type AnomalyTrendPoint = {
    date: string;
    label: string;
    outside_geofence: number;
    invalid_ip: number;
    impossible_travel: number;
    mock_location: number;
    total: number;
};

type ReviewQueueRecord = AttendanceReportRecord & {
    triggered_signals: string[];
};

type RepeatOffenderRow = {
    member_id: number;
    member_name: string;
    member_nip: string | null;
    unit_name: string;
    max_risk_score: number;
    high_critical_count: number;
    confirmed_fraud_count: number;
    anomaly_count: number;
    device_reset_count: number;
    total_incidents: number;
    last_incident_at: string | null;
};

type Props = {
    range: '7d' | '14d' | '30d';
    risk_level: 'all' | FraudRiskLevel;
    review_status: 'all' | FraudReviewStatus;
    timezone: string;
    metrics: IntegrityMetrics;
    risk_distribution: RiskDistributionSlice[];
    anomaly_trend_series: AnomalyTrendPoint[];
    review_queue: ReviewQueueRecord[];
    review_queue_total: number;
    top_repeat_offenders: RepeatOffenderRow[];
    generated_at: string;
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const RANGE_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: '7d', label: '7 Hari Terakhir' },
    { value: '14d', label: '14 Hari Terakhir' },
    { value: '30d', label: '30 Hari Terakhir' },
];

const REVIEW_STATUS_FILTERS: ReadonlyArray<{
    value: Props['review_status'];
    label: string;
}> = [
    { value: 'pending', label: 'Menunggu' },
    { value: 'all', label: 'Semua' },
    { value: 'confirmed_fraud', label: 'Pelanggaran' },
    { value: 'false_positive', label: 'False Positive' },
];

const RISK_LEVEL_FILTERS: ReadonlyArray<{
    value: Props['risk_level'];
    label: string;
}> = [
    { value: 'all', label: 'Semua Risiko' },
    { value: 'critical', label: 'Kritis' },
    { value: 'high', label: 'Tinggi' },
    { value: 'medium', label: 'Sedang' },
    { value: 'low', label: 'Rendah' },
];

const RISK_CHART_CONFIG = {
    low: {
        label: 'Rendah',
        color: 'var(--chart-2)',
    },
    medium: {
        label: 'Sedang',
        color: 'var(--chart-4)',
    },
    high: {
        label: 'Tinggi',
        color: 'var(--chart-1)',
    },
    critical: {
        label: 'Kritis',
        color: 'var(--chart-5)',
    },
} satisfies ChartConfig;

const RISK_FILL_MAP: Record<FraudRiskLevel, string> = {
    low: 'var(--color-low)',
    medium: 'var(--color-medium)',
    high: 'var(--color-high)',
    critical: 'var(--color-critical)',
};

const ANOMALY_CHART_CONFIG = {
    outside_geofence: {
        label: 'Luar Geofence',
        color: 'var(--chart-1)',
    },
    mock_location: {
        label: 'Fake GPS',
        color: 'var(--chart-5)',
    },
    impossible_travel: {
        label: 'Impossible Travel',
        color: 'var(--chart-4)',
    },
    invalid_ip: {
        label: 'IP Tidak Valid',
        color: 'var(--chart-3)',
    },
} satisfies ChartConfig;

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatDateTime(iso: string | null, timezone: string): string {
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
        timeZone: timezone,
    }).format(parsed);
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

export default function IntegrityFraudDashboard({
    range,
    risk_level: riskLevel,
    review_status: reviewStatus,
    timezone,
    metrics,
    risk_distribution: riskDistribution,
    anomaly_trend_series: anomalyTrendSeries,
    review_queue: reviewQueue,
    review_queue_total: reviewQueueTotal,
    top_repeat_offenders: topRepeatOffenders,
    generated_at: generatedAt,
}: Props) {
    const { tenancy } = usePage<{ tenancy?: TenancyState }>().props;
    const { can } = usePermission();

    const [isRefreshing, setIsRefreshing] = useState(false);
    const [isFiltering, setIsFiltering] = useState(false);
    const [selectedRecord, setSelectedRecord] =
        useState<AttendanceReportRecord | null>(null);

    const terms = tenancy?.terminology ?? {};
    const employeeLabel = terms.employee || 'Pegawai';
    const unitLabel = terms.unit || 'Unit Kerja';
    const nipLabel = terms.nip || 'NIP';

    const canReviewFraud = can('attendance.override');
    const canViewReports = can('attendance_reports.view');
    const canViewAudit = can('audit.view');

    function navigateWithQuery(nextQuery: {
        range?: string;
        risk_level?: string;
        review_status?: string;
    }): void {
        router.get(
            integrityFraudRoute.url({
                query: {
                    range: nextQuery.range ?? range,
                    risk_level: nextQuery.risk_level ?? riskLevel,
                    review_status: nextQuery.review_status ?? reviewStatus,
                },
            }),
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
        router.get(
            integrityFraudRoute.url({
                query: {
                    range,
                    risk_level: riskLevel,
                    review_status: reviewStatus,
                    refresh: '1',
                },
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

    const nonZeroRiskSlices = riskDistribution.filter(
        (slice) => slice.count > 0,
    );
    const totalAnomaliesInSeries = anomalyTrendSeries.reduce(
        (sum, item) => sum + item.total,
        0,
    );

    return (
        <>
            <Head title="Dashboard Integritas & Fraud" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Dashboard Integritas & Fraud"
                    description="Pemantauan skor risiko kecurangan presensi, anomali lokasi, reset perangkat, koreksi manual, dan antrean tinjauan auditor."
                    meta={`Diperbarui ${formatClockTime(generatedAt, timezone)} (${timezone})`}
                    dateRange={range}
                    dateRangeOptions={RANGE_OPTIONS}
                    onDateRangeChange={(nextRange) =>
                        navigateWithQuery({ range: nextRange })
                    }
                    dateRangeLabel="Pilih rentang waktu analisis integritas"
                    showAskAi={true}
                    askAiPrompt="Siapa saja pegawai dengan anomali lokasi atau skor risiko fraud tertinggi bulan ini?"
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <>
                            {canViewReports ? (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <Link href={reportsIndexRoute.url()}>
                                        <FileText
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Laporan Presensi
                                    </Link>
                                </Button>
                            ) : null}
                            {canViewAudit ? (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <Link href={auditLogsIndexRoute.url()}>
                                        <ShieldAlert
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Log Audit
                                    </Link>
                                </Button>
                            ) : null}
                        </>
                    }
                />

                <section
                    aria-label="Metrik Utama Integritas dan Fraud"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Antrean Review Fraud"
                        value={metrics.pending_review_count}
                        icon={ShieldAlert}
                        tone={
                            metrics.high_critical_pending_count > 0
                                ? 'danger'
                                : metrics.pending_review_count > 0
                                  ? 'warning'
                                  : 'default'
                        }
                        description={
                            metrics.high_critical_pending_count > 0
                                ? `${formatNumber(metrics.high_critical_pending_count)} berisiko tinggi atau kritis`
                                : `${formatNumber(metrics.confirmed_fraud_in_range_count)} pelanggaran terkonfirmasi periode ini`
                        }
                    />

                    <KpiCard
                        label="Anomali Lokasi"
                        value={metrics.location_anomalies_in_range_count}
                        icon={MapPinOff}
                        tone={
                            metrics.unresolved_anomalies_count > 0
                                ? 'warning'
                                : 'default'
                        }
                        description={`${formatNumber(metrics.unresolved_anomalies_count)} anomali belum diselesaikan`}
                    />

                    <KpiCard
                        label="Reset Perangkat"
                        value={metrics.device_resets_in_range_count}
                        icon={Smartphone}
                        description="Perangkat dicabut pada periode terpilih"
                    />

                    <KpiCard
                        label="Koreksi Manual (Override)"
                        value={metrics.manual_overrides_in_range_count}
                        icon={Wrench}
                        tone={
                            metrics.manual_overrides_in_range_count > 0
                                ? 'warning'
                                : 'default'
                        }
                        description="Tercatat pada audit trail presensi"
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Bagaimana distribusi tingkat risiko fraud?"
                        description="Pecahan seluruh hasil penilaian fraud pada periode terpilih berdasarkan kategori risiko."
                        isLoading={isFiltering}
                        loadingMessage="Memuat distribusi risiko fraud..."
                        isEmpty={metrics.total_assessed_in_range === 0}
                        emptyTitle="Belum ada hasil analisis fraud"
                        emptyDescription="Distribusi skor risiko akan tampil otomatis setelah job analisis fraud memproses presensi."
                        className="lg:col-span-4"
                    >
                        <div className="flex flex-col gap-4">
                            <div className="relative">
                                <ChartContainer
                                    config={RISK_CHART_CONFIG}
                                    className="mx-auto h-[200px] w-full max-w-[220px]"
                                >
                                    <PieChart>
                                        <ChartTooltip
                                            content={
                                                <ChartTooltipContent
                                                    hideLabel
                                                    nameKey="risk_level"
                                                />
                                            }
                                        />
                                        <Pie
                                            data={nonZeroRiskSlices}
                                            dataKey="count"
                                            nameKey="risk_level"
                                            innerRadius={56}
                                            outerRadius={82}
                                            paddingAngle={2}
                                            strokeWidth={1}
                                        >
                                            {nonZeroRiskSlices.map((slice) => (
                                                <Cell
                                                    key={slice.risk_level}
                                                    fill={
                                                        RISK_FILL_MAP[
                                                            slice.risk_level
                                                        ]
                                                    }
                                                />
                                            ))}
                                        </Pie>
                                    </PieChart>
                                </ChartContainer>
                                <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center tabular-nums">
                                    <span className="text-2xl font-semibold tracking-tight text-foreground">
                                        {formatNumber(
                                            metrics.total_assessed_in_range,
                                        )}
                                    </span>
                                    <span className="text-[11px] text-muted-foreground">
                                        Total Analisis
                                    </span>
                                </div>
                            </div>

                            <dl className="space-y-2 border-t border-border/60 pt-3 text-xs tabular-nums">
                                {riskDistribution.map((slice) => (
                                    <div
                                        key={slice.risk_level}
                                        className="flex items-center justify-between gap-2"
                                    >
                                        <dt className="flex items-center gap-2 text-muted-foreground">
                                            <span
                                                className="size-2.5 shrink-0 rounded-[2px]"
                                                style={{
                                                    backgroundColor:
                                                        RISK_CHART_CONFIG[
                                                            slice.risk_level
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

                    <ChartCard
                        title="Bagaimana tren harian anomali lokasi dan integritas?"
                        description="Jumlah kejadian luar geofence, fake GPS, impossible travel, dan IP tidak valid per hari."
                        isLoading={isFiltering}
                        loadingMessage="Memuat tren anomali lokasi..."
                        isEmpty={totalAnomaliesInSeries === 0}
                        emptyTitle="Tidak ada anomali lokasi tercatat"
                        emptyDescription="Seluruh check-in pada periode terpilih berada dalam batas geofence dan kebijakan jaringan."
                        className="lg:col-span-8"
                    >
                        <ChartContainer
                            config={ANOMALY_CHART_CONFIG}
                            className="h-[260px] w-full"
                        >
                            <LineChart
                                data={anomalyTrendSeries}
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
                                    width={34}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="line" />
                                    }
                                />
                                <Line
                                    dataKey="outside_geofence"
                                    type="monotone"
                                    stroke="var(--color-outside_geofence)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <Line
                                    dataKey="mock_location"
                                    type="monotone"
                                    stroke="var(--color-mock_location)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <Line
                                    dataKey="impossible_travel"
                                    type="monotone"
                                    stroke="var(--color-impossible_travel)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <Line
                                    dataKey="invalid_ip"
                                    type="monotone"
                                    stroke="var(--color-invalid_ip)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </LineChart>
                        </ChartContainer>
                    </ChartCard>
                </div>

                <section
                    aria-label="Antrean Tinjauan Fraud Assessment"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-col gap-3 border-b border-border px-4 py-3.5">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h2 className="text-sm font-semibold text-foreground">
                                    Antrean Tinjauan Risiko Fraud
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Diurutkan dari skor risiko tertinggi untuk
                                    mempercepat konfirmasi pelanggaran atau
                                    false positive.
                                </p>
                            </div>
                            <Badge
                                variant="outline"
                                className="w-fit tabular-nums"
                            >
                                {formatNumber(reviewQueueTotal)} temuan
                            </Badge>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div
                                role="group"
                                aria-label="Filter status tinjauan"
                                className="flex flex-wrap items-center gap-1.5"
                            >
                                {REVIEW_STATUS_FILTERS.map((item) => (
                                    <Button
                                        key={item.value}
                                        type="button"
                                        size="sm"
                                        variant={
                                            reviewStatus === item.value
                                                ? 'default'
                                                : 'outline'
                                        }
                                        onClick={() =>
                                            navigateWithQuery({
                                                review_status: item.value,
                                            })
                                        }
                                        className="min-h-9 text-xs"
                                    >
                                        {item.label}
                                    </Button>
                                ))}
                            </div>

                            <div
                                role="group"
                                aria-label="Filter tingkat risiko"
                                className="flex flex-wrap items-center gap-1.5"
                            >
                                {RISK_LEVEL_FILTERS.map((item) => (
                                    <Button
                                        key={item.value}
                                        type="button"
                                        size="sm"
                                        variant={
                                            riskLevel === item.value
                                                ? 'secondary'
                                                : 'outline'
                                        }
                                        onClick={() =>
                                            navigateWithQuery({
                                                risk_level: item.value,
                                            })
                                        }
                                        className="min-h-9 text-xs"
                                    >
                                        {item.label}
                                    </Button>
                                ))}
                            </div>
                        </div>
                    </div>

                    {reviewQueue.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Tidak ada temuan fraud pada kombinasi filter ini.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                {employeeLabel} & {unitLabel}
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Tanggal & Metode
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Skor & Risiko
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Sinyal Terpicu
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Status Tinjauan
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Aksi
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {reviewQueue.map((record) => {
                                            const assessment =
                                                record.fraud_assessment;
                                            if (!assessment) {
                                                return null;
                                            }
                                            const riskMeta =
                                                FRAUD_RISK_LEVEL_META[
                                                    assessment.risk_level
                                                ];
                                            const reviewMeta =
                                                FRAUD_REVIEW_STATUS_META[
                                                    assessment.review_status
                                                ];

                                            return (
                                                <tr
                                                    key={assessment.id}
                                                    className="transition-colors hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium text-foreground">
                                                            {record.member_name}
                                                        </p>
                                                        <p className="text-[11px] text-muted-foreground">
                                                            {record.unit_name}
                                                            {record.member_nip
                                                                ? ` | ${nipLabel}: ${record.member_nip}`
                                                                : ''}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <p className="font-medium text-foreground">
                                                            {
                                                                record.attendance_date
                                                            }
                                                        </p>
                                                        <p className="text-[11px] text-muted-foreground">
                                                            {
                                                                record.check_in_method_label
                                                            }
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <div className="flex items-center gap-2">
                                                            <span className="font-semibold text-foreground">
                                                                {assessment.risk_score.toFixed(
                                                                    1,
                                                                )}
                                                            </span>
                                                            <Badge
                                                                variant="outline"
                                                                className={
                                                                    riskMeta.className
                                                                }
                                                            >
                                                                {riskMeta.label}
                                                            </Badge>
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        {record
                                                            .triggered_signals
                                                            .length > 0 ? (
                                                            <div className="flex flex-wrap gap-1">
                                                                {record.triggered_signals.map(
                                                                    (
                                                                        signal,
                                                                    ) => (
                                                                        <Badge
                                                                            key={
                                                                                signal
                                                                            }
                                                                            variant="outline"
                                                                            className="text-[10px]"
                                                                        >
                                                                            {
                                                                                signal
                                                                            }
                                                                        </Badge>
                                                                    ),
                                                                )}
                                                            </div>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                Skor heuristik
                                                                rendah
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <Badge
                                                            variant="outline"
                                                            className={
                                                                reviewMeta.className
                                                            }
                                                        >
                                                            {
                                                                reviewMeta.shortLabel
                                                            }
                                                        </Badge>
                                                    </td>
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                setSelectedRecord(
                                                                    record,
                                                                )
                                                            }
                                                            className="h-8 text-xs"
                                                        >
                                                            Tinjau Risiko
                                                        </Button>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {reviewQueue.map((record) => {
                                    const assessment = record.fraud_assessment;
                                    if (!assessment) {
                                        return null;
                                    }
                                    const riskMeta =
                                        FRAUD_RISK_LEVEL_META[
                                            assessment.risk_level
                                        ];
                                    const reviewMeta =
                                        FRAUD_REVIEW_STATUS_META[
                                            assessment.review_status
                                        ];

                                    return (
                                        <div
                                            key={assessment.id}
                                            className="flex flex-col gap-2.5 px-4 py-3.5 text-xs tabular-nums"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-medium text-foreground">
                                                        {record.member_name}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {record.unit_name} |{' '}
                                                        {record.attendance_date}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        riskMeta.className
                                                    }
                                                >
                                                    {assessment.risk_score.toFixed(
                                                        1,
                                                    )}{' '}
                                                    ({riskMeta.label})
                                                </Badge>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        reviewMeta.className
                                                    }
                                                >
                                                    {reviewMeta.shortLabel}
                                                </Badge>
                                                {record.triggered_signals.map(
                                                    (signal) => (
                                                        <Badge
                                                            key={signal}
                                                            variant="outline"
                                                            className="text-[10px]"
                                                        >
                                                            {signal}
                                                        </Badge>
                                                    ),
                                                )}
                                            </div>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    setSelectedRecord(record)
                                                }
                                                className="min-h-10 w-full text-xs"
                                            >
                                                Tinjau Risiko
                                            </Button>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>

                <section
                    aria-label="Top Repeat Offenders"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex items-start gap-2.5 border-b border-border px-4 py-3.5">
                        <AlertTriangle
                            className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                {employeeLabel} dengan Insiden Integritas
                                Berulang
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                10 {employeeLabel.toLowerCase()} teratas
                                berdasarkan akumulasi pelanggaran terkonfirmasi,
                                skor tinggi/kritis, anomali lokasi, dan reset
                                perangkat.
                            </p>
                        </div>
                    </div>

                    {topRepeatOffenders.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Tidak ada insiden integritas berulang pada periode
                            ini.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                {employeeLabel} & {unitLabel}
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Skor Maks
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Pelanggaran
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Anomali Lokasi
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Reset Perangkat
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Insiden Terakhir
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {topRepeatOffenders.map((row) => (
                                            <tr
                                                key={row.member_id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3">
                                                    <p className="font-medium text-foreground">
                                                        {row.member_name}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {row.unit_name}
                                                        {row.member_nip
                                                            ? ` | ${nipLabel}: ${row.member_nip}`
                                                            : ''}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3 text-right font-semibold text-foreground">
                                                    {row.max_risk_score > 0
                                                        ? row.max_risk_score.toFixed(
                                                              1,
                                                          )
                                                        : '-'}
                                                </td>
                                                <td className="px-4 py-3 text-right text-foreground">
                                                    {formatNumber(
                                                        row.confirmed_fraud_count,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right text-foreground">
                                                    {formatNumber(
                                                        row.anomaly_count,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right text-foreground">
                                                    {formatNumber(
                                                        row.device_reset_count,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap text-muted-foreground">
                                                    {formatDateTime(
                                                        row.last_incident_at,
                                                        timezone,
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {topRepeatOffenders.map((row) => (
                                    <div
                                        key={row.member_id}
                                        className="flex flex-col gap-1.5 px-4 py-3.5 text-xs tabular-nums"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-medium text-foreground">
                                                {row.member_name}
                                            </span>
                                            <span className="font-semibold text-foreground">
                                                Skor maks{' '}
                                                {row.max_risk_score > 0
                                                    ? row.max_risk_score.toFixed(
                                                          1,
                                                      )
                                                    : '-'}
                                            </span>
                                        </div>
                                        <p className="text-[11px] text-muted-foreground">
                                            {row.unit_name} | Pelanggaran:{' '}
                                            {formatNumber(
                                                row.confirmed_fraud_count,
                                            )}{' '}
                                            | Anomali:{' '}
                                            {formatNumber(row.anomaly_count)} |
                                            Reset:{' '}
                                            {formatNumber(
                                                row.device_reset_count,
                                            )}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <FraudAssessmentDialog
                record={selectedRecord}
                open={selectedRecord !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelectedRecord(null);
                    }
                }}
                canReview={canReviewFraud}
            />
        </>
    );
}

IntegrityFraudDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Integritas & Fraud',
            href: integrityFraudRoute(),
        },
    ],
};
