import { Head, Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    Check,
    CheckCircle2,
    Clock,
    Copy,
    Cpu,
    Eye,
    Layers,
    RotateCcw,
    RotateCw,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import {
    Area,
    AreaChart,
    Bar,
    BarChart,
    CartesianGrid,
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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { dashboard } from '@/routes';
import { systemHealth as systemHealthDashboardRoute } from '@/routes/central/dashboard';
import { index as queueMonitorIndexRoute } from '@/routes/central/queue-monitor';
import {
    destroy as destroyFailedJobRoute,
    retry as retryFailedJobRoute,
    retryAll as retryAllFailedJobsRoute,
} from '@/routes/central/queue-monitor/failed';

type SystemHealthMetrics = {
    pending_jobs_count: number;
    reserved_jobs_count: number;
    failed_jobs_total: number;
    failed_jobs_24h: number;
    queues_count: number;
    ai_jobs_completed_24h: number;
    active_ai_driver: string;
    active_ai_driver_label: string;
    queue_driver: string;
    cache_driver: string;
};

type ThroughputVsFailuresPoint = {
    bucket: string;
    label: string;
    queued_or_processed: number;
    failed: number;
};

type BacklogByJobTypeRow = {
    job_type: string;
    pending_count: number;
    failed_count: number;
    total_count: number;
    queues: string[];
};

type BacklogByQueueRow = {
    queue: string;
    pending_count: number;
    reserved_count: number;
    failed_count: number;
};

type FailedJobRow = {
    id: number;
    uuid: string;
    connection: string;
    queue: string;
    display_name: string;
    short_name: string;
    tenant_id: string | null;
    tenant_name: string | null;
    exception_summary: string;
    exception_full: string;
    failed_at: string;
};

type Props = {
    range: '24h' | '7d';
    metrics: SystemHealthMetrics;
    throughput_vs_failures_series: ThroughputVsFailuresPoint[];
    backlog_by_job_type: BacklogByJobTypeRow[];
    backlog_by_queue: BacklogByQueueRow[];
    failed_jobs: FailedJobRow[];
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const RANGE_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: '24h', label: '24 Jam Terakhir' },
    { value: '7d', label: '7 Hari Terakhir' },
];

const THROUGHPUT_CHART_CONFIG = {
    queued_or_processed: {
        label: 'Antrean / Selesai',
        color: 'var(--chart-2)',
    },
    failed: {
        label: 'Job Gagal',
        color: 'var(--chart-5)',
    },
} satisfies ChartConfig;

const BACKLOG_CHART_CONFIG = {
    pending_count: {
        label: 'Tertunda',
        color: 'var(--chart-1)',
    },
    failed_count: {
        label: 'Gagal',
        color: 'var(--chart-5)',
    },
} satisfies ChartConfig;

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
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

function truncateJobName(value: string, maxLength = 22): string {
    if (value.length <= maxLength) {
        return value;
    }

    return `${value.slice(0, maxLength - 1)}...`;
}

export default function SystemHealthDashboard({
    range,
    metrics,
    throughput_vs_failures_series: throughputVsFailuresSeries,
    backlog_by_job_type: backlogByJobType,
    backlog_by_queue: backlogByQueue,
    failed_jobs: failedJobs,
}: Props) {
    const [isChangingRange, setIsChangingRange] = useState(false);
    const [isRefreshing, setIsRefreshing] = useState(false);
    const [retryingUuid, setRetryingUuid] = useState<string | null>(null);
    const [deletingUuid, setDeletingUuid] = useState<string | null>(null);
    const [retryingAll, setRetryingAll] = useState(false);
    const [inspectingJob, setInspectingJob] = useState<FailedJobRow | null>(
        null,
    );
    const [copiedException, setCopiedException] = useState(false);

    function handleRangeChange(nextRange: string): void {
        if (nextRange === range) {
            return;
        }

        router.get(
            systemHealthDashboardRoute.url({ query: { range: nextRange } }),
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
        router.reload({
            onStart: () => setIsRefreshing(true),
            onFinish: () => setIsRefreshing(false),
        });
    }

    function handleRetryJob(uuid: string): void {
        if (retryingUuid !== null || deletingUuid !== null || retryingAll) {
            return;
        }

        setRetryingUuid(uuid);
        router.post(
            retryFailedJobRoute.url(uuid),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (inspectingJob?.uuid === uuid) {
                        setInspectingJob(null);
                    }
                },
                onFinish: () => setRetryingUuid(null),
            },
        );
    }

    function handleDeleteJob(uuid: string): void {
        if (retryingUuid !== null || deletingUuid !== null || retryingAll) {
            return;
        }

        setDeletingUuid(uuid);
        router.delete(destroyFailedJobRoute.url(uuid), {
            preserveScroll: true,
            onSuccess: () => {
                if (inspectingJob?.uuid === uuid) {
                    setInspectingJob(null);
                }
            },
            onFinish: () => setDeletingUuid(null),
        });
    }

    function handleRetryAll(): void {
        if (retryingAll || failedJobs.length === 0) {
            return;
        }

        setRetryingAll(true);
        router.post(
            retryAllFailedJobsRoute.url(),
            {},
            {
                preserveScroll: true,
                onFinish: () => setRetryingAll(false),
            },
        );
    }

    async function handleCopyException(text: string): Promise<void> {
        if (typeof navigator === 'undefined' || !navigator.clipboard) {
            return;
        }

        try {
            await navigator.clipboard.writeText(text);
            setCopiedException(true);
            window.setTimeout(() => setCopiedException(false), 1800);
        } catch {
            setCopiedException(false);
        }
    }

    const activeRangeLabel =
        RANGE_OPTIONS.find((item) => item.value === range)?.label ??
        '24 Jam Terakhir';

    const hasThroughputActivity = throughputVsFailuresSeries.some(
        (point) => point.queued_or_processed > 0 || point.failed > 0,
    );

    const backlogChartData = backlogByJobType.map((item) => ({
        ...item,
        short_label: truncateJobName(item.job_type),
    }));

    return (
        <>
            <Head title="Kesehatan Sistem & Antrean" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Kesehatan Sistem & Antrean"
                    description="Pantau antrean job asinkron, backlog per tipe job AI, driver sistem aktif, dan pemulihan job gagal."
                    dateRange={range}
                    dateRangeOptions={RANGE_OPTIONS}
                    onDateRangeChange={handleRangeChange}
                    dateRangeLabel="Pilih rentang waktu kesehatan sistem"
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <Button
                            asChild
                            size="sm"
                            className="min-h-11 sm:min-h-9"
                        >
                            <Link href={queueMonitorIndexRoute.url()}>
                                <Clock
                                    className="mr-1.5 size-4"
                                    aria-hidden="true"
                                />
                                Monitor Antrean Penuh
                            </Link>
                        </Button>
                    }
                />

                <section
                    aria-label="Ringkasan Kesehatan Sistem"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Antrean Job Tertunda"
                        value={metrics.pending_jobs_count}
                        icon={Layers}
                        tone={
                            metrics.pending_jobs_count >= 50
                                ? 'warning'
                                : 'default'
                        }
                        description={`${formatNumber(metrics.reserved_jobs_count)} diproses di ${formatNumber(metrics.queues_count)} antrean`}
                    />

                    <KpiCard
                        label="Job Gagal (24 Jam)"
                        value={metrics.failed_jobs_24h}
                        suffix={`/ ${formatNumber(metrics.failed_jobs_total)} total`}
                        icon={AlertTriangle}
                        tone={
                            metrics.failed_jobs_total > 0 ? 'danger' : 'default'
                        }
                        description={
                            metrics.failed_jobs_total > 0
                                ? 'Perlu pemeriksaan stack trace atau retry'
                                : 'Tidak ada job gagal di antrean'
                        }
                    />

                    <KpiCard
                        label="Driver AI Aktif"
                        value={metrics.active_ai_driver_label}
                        icon={Cpu}
                        description={`Queue: ${metrics.queue_driver}, Cache: ${metrics.cache_driver}`}
                    />

                    <KpiCard
                        label="Job AI Selesai (24 Jam)"
                        value={metrics.ai_jobs_completed_24h}
                        icon={Activity}
                        description="OCR Surat dan Fraud Scoring berhasil"
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Bagaimana perbandingan throughput job terhadap kegagalan?"
                        description={`Aktivitas antrean dan job AI selesai dibanding kegagalan pada ${activeRangeLabel.toLowerCase()}.`}
                        isLoading={isChangingRange}
                        loadingMessage="Memuat grafik throughput antrean..."
                        isEmpty={!hasThroughputActivity}
                        emptyTitle="Belum ada aktivitas antrean pada periode ini"
                        emptyDescription="Data throughput akan tampil saat job OCR, Fraud Scoring, atau antrean lain diproses."
                        className="lg:col-span-7"
                    >
                        <ChartContainer
                            config={THROUGHPUT_CHART_CONFIG}
                            className="h-[270px] w-full"
                        >
                            <AreaChart
                                data={throughputVsFailuresSeries}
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
                                    minTickGap={20}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={32}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="dot" />
                                    }
                                />
                                <Area
                                    dataKey="queued_or_processed"
                                    type="monotone"
                                    fill="var(--color-queued_or_processed)"
                                    fillOpacity={0.18}
                                    stroke="var(--color-queued_or_processed)"
                                    strokeWidth={2}
                                />
                                <Area
                                    dataKey="failed"
                                    type="monotone"
                                    fill="var(--color-failed)"
                                    fillOpacity={0.22}
                                    stroke="var(--color-failed)"
                                    strokeWidth={2}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </AreaChart>
                        </ChartContainer>
                    </ChartCard>

                    <ChartCard
                        title="Tipe job apa yang menumpuk di antrean?"
                        description="Distribusi backlog tertunda dan gagal per kelas job."
                        isEmpty={backlogChartData.length === 0}
                        emptyTitle="Tidak ada backlog job saat ini"
                        emptyDescription="Seluruh antrean tertunda dan tabel failed_jobs dalam keadaan bersih."
                        className="lg:col-span-5"
                        footer={
                            backlogByQueue.length > 0 ? (
                                <div className="space-y-1.5 tabular-nums">
                                    <p className="font-medium text-foreground">
                                        Ringkasan per Nama Antrean
                                    </p>
                                    <dl className="space-y-1">
                                        {backlogByQueue.map((queueItem) => (
                                            <div
                                                key={queueItem.queue}
                                                className="flex items-center justify-between gap-2"
                                            >
                                                <dt className="font-mono text-muted-foreground">
                                                    {queueItem.queue}
                                                </dt>
                                                <dd className="text-foreground">
                                                    {formatNumber(
                                                        queueItem.pending_count,
                                                    )}{' '}
                                                    tertunda,{' '}
                                                    <span
                                                        className={
                                                            queueItem.failed_count >
                                                            0
                                                                ? 'font-medium text-rose-700 dark:text-rose-400'
                                                                : 'text-muted-foreground'
                                                        }
                                                    >
                                                        {formatNumber(
                                                            queueItem.failed_count,
                                                        )}{' '}
                                                        gagal
                                                    </span>
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </div>
                            ) : undefined
                        }
                    >
                        <ChartContainer
                            config={BACKLOG_CHART_CONFIG}
                            className="h-[240px] w-full"
                        >
                            <BarChart
                                data={backlogChartData}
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
                                    dataKey="short_label"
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
                                                    'job_type' in first.payload
                                                        ? String(
                                                              first.payload
                                                                  .job_type,
                                                          )
                                                        : '';
                                                return raw;
                                            }}
                                        />
                                    }
                                />
                                <Bar
                                    dataKey="pending_count"
                                    stackId="backlog"
                                    fill="var(--color-pending_count)"
                                    barSize={16}
                                />
                                <Bar
                                    dataKey="failed_count"
                                    stackId="backlog"
                                    fill="var(--color-failed_count)"
                                    radius={[0, 4, 4, 0]}
                                    barSize={16}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>
                </div>

                <section
                    aria-label="Failed Jobs Monitor"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Monitor Job Gagal (Failed Jobs)
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Hingga 25 job gagal terbaru. Setiap aksi Retry
                                dan Hapus dicatat otomatis pada audit sistem
                                Central.
                            </p>
                        </div>

                        {failedJobs.length > 0 ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={retryingAll}
                                onClick={handleRetryAll}
                                className="min-h-10 text-xs sm:min-h-8"
                            >
                                {retryingAll ? (
                                    <Spinner className="mr-1.5 size-3.5" />
                                ) : (
                                    <RotateCw
                                        className="mr-1.5 size-3.5"
                                        aria-hidden="true"
                                    />
                                )}
                                Retry Semua ({formatNumber(failedJobs.length)})
                            </Button>
                        ) : null}
                    </div>

                    {failedJobs.length === 0 ? (
                        <div className="flex items-center gap-2.5 px-4 py-6 text-xs text-muted-foreground">
                            <CheckCircle2
                                className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            <span>
                                Tidak ada job gagal pada antrean Central saat
                                ini.
                            </span>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Job & Antrean
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Instansi
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Ringkasan Exception
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Waktu Gagal
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Tindakan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {failedJobs.map((job) => {
                                            const isRetrying =
                                                retryingUuid === job.uuid;
                                            const isDeleting =
                                                deletingUuid === job.uuid;

                                            return (
                                                <tr
                                                    key={job.uuid}
                                                    className="transition-colors hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <p className="font-medium text-foreground">
                                                            {job.short_name}
                                                        </p>
                                                        <div className="mt-1 flex items-center gap-1.5">
                                                            <Badge
                                                                variant="outline"
                                                                className="font-mono text-[11px]"
                                                            >
                                                                {job.queue}
                                                            </Badge>
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                        {job.tenant_name ??
                                                            'Platform Central'}
                                                    </td>
                                                    <td className="max-w-md px-4 py-3 text-muted-foreground">
                                                        <p className="line-clamp-2 font-mono text-[11px] text-rose-700 dark:text-rose-400">
                                                            {
                                                                job.exception_summary
                                                            }
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                        {formatShortDateTime(
                                                            job.failed_at,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        <div className="inline-flex items-center justify-end gap-1.5">
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="sm"
                                                                className="h-8 text-xs"
                                                                onClick={() =>
                                                                    setInspectingJob(
                                                                        job,
                                                                    )
                                                                }
                                                            >
                                                                <Eye
                                                                    className="mr-1 size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                                Detail
                                                            </Button>

                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                className="h-8 text-xs"
                                                                disabled={
                                                                    isRetrying ||
                                                                    isDeleting ||
                                                                    retryingAll
                                                                }
                                                                onClick={() =>
                                                                    handleRetryJob(
                                                                        job.uuid,
                                                                    )
                                                                }
                                                            >
                                                                {isRetrying ? (
                                                                    <Spinner className="mr-1 size-3.5" />
                                                                ) : (
                                                                    <RotateCcw
                                                                        className="mr-1 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                )}
                                                                Retry
                                                            </Button>

                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                className="h-8 text-xs text-destructive hover:text-destructive"
                                                                disabled={
                                                                    isRetrying ||
                                                                    isDeleting ||
                                                                    retryingAll
                                                                }
                                                                aria-label={`Hapus job gagal ${job.short_name}`}
                                                                onClick={() =>
                                                                    handleDeleteJob(
                                                                        job.uuid,
                                                                    )
                                                                }
                                                            >
                                                                {isDeleting ? (
                                                                    <Spinner className="size-3.5" />
                                                                ) : (
                                                                    <Trash2
                                                                        className="size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                )}
                                                            </Button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {failedJobs.map((job) => {
                                    const isRetrying =
                                        retryingUuid === job.uuid;
                                    const isDeleting =
                                        deletingUuid === job.uuid;

                                    return (
                                        <div
                                            key={job.uuid}
                                            className="space-y-2.5 p-4 text-xs tabular-nums"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="truncate font-medium text-foreground">
                                                        {job.short_name}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {job.tenant_name ??
                                                            'Platform Central'}{' '}
                                                        •{' '}
                                                        {formatShortDateTime(
                                                            job.failed_at,
                                                        )}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant="outline"
                                                    className="font-mono text-[11px]"
                                                >
                                                    {job.queue}
                                                </Badge>
                                            </div>
                                            <p className="line-clamp-2 font-mono text-[11px] text-rose-700 dark:text-rose-400">
                                                {job.exception_summary}
                                            </p>
                                            <div className="flex flex-wrap gap-2">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="min-h-10 flex-1 text-xs"
                                                    onClick={() =>
                                                        setInspectingJob(job)
                                                    }
                                                >
                                                    <Eye
                                                        className="mr-1 size-3.5"
                                                        aria-hidden="true"
                                                    />
                                                    Detail
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="min-h-10 flex-1 text-xs"
                                                    disabled={
                                                        isRetrying ||
                                                        isDeleting ||
                                                        retryingAll
                                                    }
                                                    onClick={() =>
                                                        handleRetryJob(job.uuid)
                                                    }
                                                >
                                                    {isRetrying ? (
                                                        <Spinner className="mr-1 size-3.5" />
                                                    ) : (
                                                        <RotateCcw
                                                            className="mr-1 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                    )}
                                                    Retry
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="min-h-10 text-xs text-destructive"
                                                    disabled={
                                                        isRetrying ||
                                                        isDeleting ||
                                                        retryingAll
                                                    }
                                                    aria-label={`Hapus job gagal ${job.short_name}`}
                                                    onClick={() =>
                                                        handleDeleteJob(
                                                            job.uuid,
                                                        )
                                                    }
                                                >
                                                    {isDeleting ? (
                                                        <Spinner className="size-3.5" />
                                                    ) : (
                                                        <Trash2
                                                            className="size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                    )}
                                                </Button>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <Dialog
                open={inspectingJob !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setInspectingJob(null);
                        setCopiedException(false);
                    }
                }}
            >
                <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-2xl">
                    {inspectingJob ? (
                        <>
                            <DialogHeader>
                                <DialogTitle className="text-base">
                                    {inspectingJob.short_name}
                                </DialogTitle>
                                <DialogDescription className="font-mono text-xs">
                                    UUID: {inspectingJob.uuid} • Queue:{' '}
                                    {inspectingJob.queue} •{' '}
                                    {inspectingJob.tenant_name ??
                                        'Platform Central'}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-2">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-xs font-medium text-foreground">
                                        Stack Trace Exception
                                    </span>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="h-7 text-xs"
                                        onClick={() =>
                                            void handleCopyException(
                                                inspectingJob.exception_full,
                                            )
                                        }
                                    >
                                        {copiedException ? (
                                            <Check
                                                className="mr-1 size-3.5"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <Copy
                                                className="mr-1 size-3.5"
                                                aria-hidden="true"
                                            />
                                        )}
                                        {copiedException
                                            ? 'Tersalin'
                                            : 'Salin Trace'}
                                    </Button>
                                </div>
                                <pre className="max-h-72 overflow-auto rounded-md border border-border bg-muted/40 p-3 font-mono text-[11px] leading-relaxed whitespace-pre-wrap text-foreground">
                                    {inspectingJob.exception_full}
                                </pre>
                            </div>

                            <DialogFooter className="gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setInspectingJob(null)}
                                >
                                    Tutup
                                </Button>
                                <Button
                                    type="button"
                                    disabled={
                                        retryingUuid === inspectingJob.uuid
                                    }
                                    onClick={() =>
                                        handleRetryJob(inspectingJob.uuid)
                                    }
                                >
                                    {retryingUuid === inspectingJob.uuid ? (
                                        <Spinner className="mr-1.5 size-4" />
                                    ) : (
                                        <RotateCcw
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    Retry Job Ini
                                </Button>
                            </DialogFooter>
                        </>
                    ) : null}
                </DialogContent>
            </Dialog>
        </>
    );
}

SystemHealthDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Kesehatan Sistem',
            href: systemHealthDashboardRoute(),
        },
    ],
};
