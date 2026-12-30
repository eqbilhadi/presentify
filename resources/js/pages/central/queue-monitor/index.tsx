import { Head, router } from '@inertiajs/react';
import {
    AlertCircle,
    Check,
    CheckCircle2,
    Clock,
    Copy,
    Eye,
    RefreshCw,
    RotateCcw,
    RotateCw,
    Search,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { dashboard } from '@/routes';
import { index as queueMonitorIndexRoute } from '@/routes/central/queue-monitor';
import {
    destroy as destroyFailedJobRoute,
    flush as flushFailedJobsRoute,
    retry as retryFailedJobRoute,
    retryAll as retryAllFailedJobsRoute,
} from '@/routes/central/queue-monitor/failed';
import type {
    FailedJobItem,
    PendingJobItem,
    QueueMonitorFilters,
    QueueMonitorSummary,
} from '@/types';

type Props = {
    summary: QueueMonitorSummary;
    failed_jobs: FailedJobItem[];
    pending_jobs: PendingJobItem[];
    queue_options: string[];
    filters: QueueMonitorFilters;
};

type ActiveTab = 'failed' | 'pending';

type ConfirmAction =
    | { type: 'delete-single'; job: FailedJobItem }
    | { type: 'retry-all'; count: number; queue: string }
    | { type: 'flush-all'; count: number; queue: string };

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatDateTime(iso: string | null): string {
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
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    }).format(parsed);
}

function formatJsonBlock(payload: Record<string, unknown>): string {
    try {
        return JSON.stringify(payload, null, 2);
    } catch {
        return 'Metadata payload tidak dapat diformat.';
    }
}

export default function CentralQueueMonitorIndex({
    summary,
    failed_jobs: failedJobs,
    pending_jobs: pendingJobs,
    queue_options: queueOptions,
    filters,
}: Props) {
    const [activeTab, setActiveTab] = useState<ActiveTab>('failed');
    const [search, setSearch] = useState(filters.search);
    const [isFiltering, setIsFiltering] = useState(false);
    const [isRefreshing, setIsRefreshing] = useState(false);
    const [actionError, setActionError] = useState<string | null>(null);
    const [actionSuccess, setActionSuccess] = useState<string | null>(null);

    const [retryingUuid, setRetryingUuid] = useState<string | null>(null);
    const [isConfirmingAction, setIsConfirmingAction] = useState(false);
    const [confirmAction, setConfirmAction] = useState<ConfirmAction | null>(
        null,
    );
    const [selectedFailedJob, setSelectedFailedJob] =
        useState<FailedJobItem | null>(null);
    const [copiedException, setCopiedException] = useState(false);

    const hasActiveFilter =
        filters.queue !== '' || filters.search.trim() !== '';

    function navigateWithFilters(patch: Partial<QueueMonitorFilters>) {
        const next: QueueMonitorFilters = {
            queue: patch.queue ?? filters.queue,
            search: patch.search ?? search,
        };

        const query: Record<string, string> = {};
        if (next.queue !== '' && next.queue !== 'all') {
            query.queue = next.queue;
        }
        if (next.search.trim() !== '') {
            query.search = next.search.trim();
        }

        setIsFiltering(true);
        setActionError(null);

        router.get(
            queueMonitorIndexRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onError: () =>
                    setActionError(
                        'Gagal memuat daftar antrean. Silakan coba lagi.',
                    ),
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleFilterSubmit(event: React.FormEvent) {
        event.preventDefault();
        navigateWithFilters({ search });
    }

    function handleResetFilters() {
        setSearch('');
        navigateWithFilters({ queue: '', search: '' });
    }

    function handleRefresh() {
        setIsRefreshing(true);
        setActionError(null);

        router.reload({
            only: ['summary', 'failed_jobs', 'pending_jobs', 'queue_options'],
            onError: () =>
                setActionError(
                    'Gagal menyegarkan data antrean dari Central DB.',
                ),
            onFinish: () => setIsRefreshing(false),
        });
    }

    function handleRetrySingle(job: FailedJobItem) {
        setRetryingUuid(job.uuid);
        setActionError(null);
        setActionSuccess(null);

        router.post(
            retryFailedJobRoute.url({ uuid: job.uuid }),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setActionSuccess(
                        `Job ${job.short_name} berhasil dijadwalkan ulang ke antrean ${job.queue}.`,
                    );
                    if (selectedFailedJob?.uuid === job.uuid) {
                        setSelectedFailedJob(null);
                    }
                },
                onError: () =>
                    setActionError(
                        `Gagal menjadwalkan ulang job ${job.short_name}. Periksa apakah catatan masih tersedia.`,
                    ),
                onFinish: () => setRetryingUuid(null),
            },
        );
    }

    function handleExecuteConfirmAction() {
        if (!confirmAction) {
            return;
        }

        setIsConfirmingAction(true);
        setActionError(null);
        setActionSuccess(null);

        if (confirmAction.type === 'delete-single') {
            const target = confirmAction.job;
            router.delete(destroyFailedJobRoute.url({ uuid: target.uuid }), {
                preserveScroll: true,
                onSuccess: () => {
                    setActionSuccess(
                        `Catatan job gagal ${target.short_name} telah dihapus permanen.`,
                    );
                    if (selectedFailedJob?.uuid === target.uuid) {
                        setSelectedFailedJob(null);
                    }
                    setConfirmAction(null);
                },
                onError: () =>
                    setActionError(
                        `Gagal menghapus catatan job ${target.short_name}.`,
                    ),
                onFinish: () => setIsConfirmingAction(false),
            });

            return;
        }

        if (confirmAction.type === 'retry-all') {
            const scopeLabel =
                confirmAction.queue !== ''
                    ? `antrean ${confirmAction.queue}`
                    : 'semua antrean';
            router.post(
                retryAllFailedJobsRoute.url(),
                {
                    queue:
                        confirmAction.queue !== '' ? confirmAction.queue : null,
                },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setActionSuccess(
                            `${formatNumber(confirmAction.count)} job gagal pada ${scopeLabel} berhasil dijadwalkan ulang.`,
                        );
                        setConfirmAction(null);
                    },
                    onError: () =>
                        setActionError(
                            `Gagal menjadwalkan ulang job pada ${scopeLabel}.`,
                        ),
                    onFinish: () => setIsConfirmingAction(false),
                },
            );

            return;
        }

        const scopeLabel =
            confirmAction.queue !== ''
                ? `antrean ${confirmAction.queue}`
                : 'semua antrean';
        router.delete(flushFailedJobsRoute.url(), {
            data: {
                queue: confirmAction.queue !== '' ? confirmAction.queue : null,
            },
            preserveScroll: true,
            onSuccess: () => {
                setActionSuccess(
                    `${formatNumber(confirmAction.count)} catatan job gagal pada ${scopeLabel} berhasil dikosongkan.`,
                );
                setSelectedFailedJob(null);
                setConfirmAction(null);
            },
            onError: () =>
                setActionError(
                    `Gagal mengosongkan catatan job gagal pada ${scopeLabel}.`,
                ),
            onFinish: () => setIsConfirmingAction(false),
        });
    }

    async function handleCopyException() {
        if (!selectedFailedJob || typeof navigator === 'undefined') {
            return;
        }

        try {
            await navigator.clipboard.writeText(
                selectedFailedJob.exception_full,
            );
            setCopiedException(true);
            window.setTimeout(() => setCopiedException(false), 2000);
        } catch {
            // Clipboard permission denied in non-secure context.
        }
    }

    return (
        <>
            <Head title="Monitor Antrean Central" />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Monitor Antrean & Job Gagal
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Pantau antrean asinkron Central DB, periksa stack
                            trace kegagalan, dan jadwalkan ulang job tanpa akses
                            SSH. Driver aktif:{' '}
                            <span className="font-mono text-foreground">
                                {summary.queue_driver}
                            </span>
                            .
                        </p>
                    </div>

                    <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-nowrap lg:justify-end">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={handleRefresh}
                            disabled={isRefreshing || isFiltering}
                            className="min-h-10 whitespace-nowrap sm:min-h-9"
                        >
                            {isRefreshing ? (
                                <Spinner className="mr-1.5 size-3.5" />
                            ) : (
                                <RefreshCw
                                    className="mr-1.5 size-3.5"
                                    aria-hidden="true"
                                />
                            )}
                            Muat Ulang
                        </Button>

                        {failedJobs.length > 0 && (
                            <>
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() =>
                                        setConfirmAction({
                                            type: 'retry-all',
                                            count: failedJobs.length,
                                            queue: filters.queue,
                                        })
                                    }
                                    disabled={isConfirmingAction}
                                    className="min-h-10 whitespace-nowrap sm:min-h-9"
                                >
                                    <RotateCw
                                        className="mr-1.5 size-3.5"
                                        aria-hidden="true"
                                    />
                                    Retry Semua
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        setConfirmAction({
                                            type: 'flush-all',
                                            count: failedJobs.length,
                                            queue: filters.queue,
                                        })
                                    }
                                    disabled={isConfirmingAction}
                                    className="min-h-10 border-rose-200 whitespace-nowrap text-rose-700 hover:bg-rose-50 hover:text-rose-800 sm:min-h-9 dark:border-rose-900 dark:text-rose-400 dark:hover:bg-rose-950/50"
                                >
                                    <Trash2
                                        className="mr-1.5 size-3.5"
                                        aria-hidden="true"
                                    />
                                    Kosongkan
                                </Button>
                            </>
                        )}
                    </div>
                </header>

                {actionError && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>{actionError}</AlertDescription>
                    </Alert>
                )}

                {actionSuccess && (
                    <Alert className="border-emerald-200 bg-emerald-50/70 text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">
                        <CheckCircle2
                            className="size-4 text-emerald-600 dark:text-emerald-400"
                            aria-hidden="true"
                        />
                        <AlertDescription>{actionSuccess}</AlertDescription>
                    </Alert>
                )}

                <section
                    aria-label="Ringkasan Antrean"
                    className="grid grid-cols-1 gap-3 tabular-nums sm:grid-cols-3"
                >
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Job Gagal (failed_jobs)
                        </p>
                        <p
                            className={`mt-1.5 text-2xl font-semibold tracking-tight ${
                                summary.failed_count > 0
                                    ? 'text-rose-700 dark:text-rose-400'
                                    : 'text-foreground'
                            }`}
                        >
                            {formatNumber(summary.failed_count)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {summary.failed_count > 0
                                ? 'Memerlukan tinjauan atau penjadwalan ulang'
                                : 'Tidak ada kegagalan antrean aktif'}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Antrean Tertunda (jobs)
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.pending_count)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {formatNumber(summary.reserved_count)} sedang
                            diproses oleh worker
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Antrean Terdeteksi
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.queues_count)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            Driver konfigurasi: {summary.queue_driver}
                        </p>
                    </div>
                </section>

                <form
                    onSubmit={handleFilterSubmit}
                    className="grid grid-cols-1 gap-3 rounded-lg border border-border bg-card p-4 sm:grid-cols-12"
                >
                    <div className="space-y-1 sm:col-span-6">
                        <Label
                            htmlFor="queue-monitor-search"
                            className="text-xs text-muted-foreground"
                        >
                            Pencarian Job / Error
                        </Label>
                        <div className="relative">
                            <Search
                                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Input
                                id="queue-monitor-search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Cari nama kelas job, UUID, antrean, atau pesan exception..."
                                className="pl-9"
                            />
                        </div>
                    </div>

                    <div className="space-y-1 sm:col-span-3">
                        <Label
                            htmlFor="queue-monitor-queue"
                            className="text-xs text-muted-foreground"
                        >
                            Nama Antrean
                        </Label>
                        <Select
                            value={filters.queue || 'all'}
                            onValueChange={(value) =>
                                navigateWithFilters({
                                    queue: value === 'all' ? '' : value,
                                })
                            }
                            disabled={isFiltering}
                        >
                            <SelectTrigger
                                id="queue-monitor-queue"
                                className="h-9 w-full"
                            >
                                <SelectValue placeholder="Semua antrean" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Antrean
                                </SelectItem>
                                {queueOptions.map((name) => (
                                    <SelectItem key={name} value={name}>
                                        {name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="flex items-end gap-2 sm:col-span-3">
                        <Button
                            type="submit"
                            size="sm"
                            variant="secondary"
                            disabled={isFiltering}
                            className="min-h-10 flex-1 sm:min-h-9"
                        >
                            {isFiltering ? (
                                <Spinner className="mr-1.5 size-3.5" />
                            ) : null}
                            Terapkan
                        </Button>
                        {hasActiveFilter && (
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={handleResetFilters}
                                disabled={isFiltering}
                                className="min-h-10 sm:min-h-9"
                            >
                                <RotateCcw
                                    className="mr-1.5 size-3.5"
                                    aria-hidden="true"
                                />
                                Reset
                            </Button>
                        )}
                    </div>
                </form>

                <div className="space-y-4">
                    <div
                        role="tablist"
                        aria-label="Kategori Antrean"
                        className="inline-flex w-full rounded-lg border border-border bg-muted/40 p-1 sm:w-auto"
                    >
                        <button
                            type="button"
                            role="tab"
                            aria-selected={activeTab === 'failed'}
                            onClick={() => setActiveTab('failed')}
                            className={`flex min-h-10 flex-1 items-center justify-center gap-2 rounded-md px-3.5 text-xs font-medium transition-colors sm:min-h-8 sm:flex-initial ${
                                activeTab === 'failed'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            <span>Job Gagal</span>
                            <Badge
                                variant="outline"
                                className={`tabular-nums ${
                                    failedJobs.length > 0
                                        ? 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                        : 'border-border bg-muted text-muted-foreground'
                                }`}
                            >
                                {formatNumber(failedJobs.length)}
                            </Badge>
                        </button>

                        <button
                            type="button"
                            role="tab"
                            aria-selected={activeTab === 'pending'}
                            onClick={() => setActiveTab('pending')}
                            className={`flex min-h-10 flex-1 items-center justify-center gap-2 rounded-md px-3.5 text-xs font-medium transition-colors sm:min-h-8 sm:flex-initial ${
                                activeTab === 'pending'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            <span>Antrean Tertunda</span>
                            <Badge
                                variant="outline"
                                className="border-border bg-muted text-muted-foreground tabular-nums"
                            >
                                {formatNumber(pendingJobs.length)}
                            </Badge>
                        </button>
                    </div>

                    {activeTab === 'failed' ? (
                        failedJobs.length === 0 ? (
                            <div className="rounded-lg border border-dashed border-border bg-muted/20 px-6 py-10 text-center">
                                <CheckCircle2
                                    className="mx-auto size-8 text-emerald-600 dark:text-emerald-400"
                                    aria-hidden="true"
                                />
                                <p className="mt-3 text-sm font-medium text-foreground">
                                    {hasActiveFilter
                                        ? 'Tidak ada job gagal yang cocok dengan filter'
                                        : 'Tidak ada job gagal saat ini'}
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {hasActiveFilter
                                        ? 'Bersihkan kata kunci pencarian atau pilih semua antrean untuk melihat catatan lainnya.'
                                        : 'Seluruh job asinkron pada Central DB berjalan tanpa kegagalan yang tercatat.'}
                                </p>
                                {hasActiveFilter && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={handleResetFilters}
                                        className="mt-4"
                                    >
                                        Reset Filter
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <>
                                <div className="hidden overflow-x-auto rounded-lg border border-border bg-card md:block">
                                    <table className="w-full border-collapse text-left text-xs">
                                        <thead className="border-b border-border bg-muted/40 text-muted-foreground">
                                            <tr>
                                                <th className="px-4 py-3 font-medium">
                                                    Job & Antrean
                                                </th>
                                                <th className="px-4 py-3 font-medium">
                                                    Ringkasan Exception
                                                </th>
                                                <th className="px-4 py-3 font-medium">
                                                    Waktu Gagal
                                                </th>
                                                <th className="px-4 py-3 text-right font-medium">
                                                    Aksi
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border tabular-nums">
                                            {failedJobs.map((job) => {
                                                const isRetrying =
                                                    retryingUuid === job.uuid;

                                                return (
                                                    <tr
                                                        key={job.uuid}
                                                        className="hover:bg-muted/20"
                                                    >
                                                        <td className="px-4 py-3 align-top">
                                                            <div className="font-medium text-foreground">
                                                                {job.short_name}
                                                            </div>
                                                            <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                                                <Badge
                                                                    variant="outline"
                                                                    className="font-mono text-[11px]"
                                                                >
                                                                    {job.queue}
                                                                </Badge>
                                                                {job.tenant_name && (
                                                                    <span className="text-[11px] text-muted-foreground">
                                                                        {
                                                                            job.tenant_name
                                                                        }
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <div className="mt-1 font-mono text-[11px] text-muted-foreground">
                                                                {job.uuid.slice(
                                                                    0,
                                                                    13,
                                                                )}
                                                            </div>
                                                        </td>
                                                        <td className="max-w-md px-4 py-3 align-top">
                                                            <p className="line-clamp-2 font-mono text-[11px] leading-relaxed text-rose-800 dark:text-rose-300">
                                                                {
                                                                    job.exception_summary
                                                                }
                                                            </p>
                                                        </td>
                                                        <td className="px-4 py-3 align-top whitespace-nowrap text-muted-foreground">
                                                            {formatDateTime(
                                                                job.failed_at,
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-3 text-right align-top whitespace-nowrap">
                                                            <div className="inline-flex items-center gap-1.5">
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() => {
                                                                        setCopiedException(
                                                                            false,
                                                                        );
                                                                        setSelectedFailedJob(
                                                                            job,
                                                                        );
                                                                    }}
                                                                >
                                                                    <Eye
                                                                        className="mr-1.5 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Trace
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    variant="secondary"
                                                                    size="sm"
                                                                    disabled={
                                                                        isRetrying
                                                                    }
                                                                    onClick={() =>
                                                                        handleRetrySingle(
                                                                            job,
                                                                        )
                                                                    }
                                                                >
                                                                    {isRetrying ? (
                                                                        <Spinner className="mr-1.5 size-3.5" />
                                                                    ) : (
                                                                        <RotateCw
                                                                            className="mr-1.5 size-3.5"
                                                                            aria-hidden="true"
                                                                        />
                                                                    )}
                                                                    Retry
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    aria-label={`Hapus job gagal ${job.short_name}`}
                                                                    onClick={() =>
                                                                        setConfirmAction(
                                                                            {
                                                                                type: 'delete-single',
                                                                                job,
                                                                            },
                                                                        )
                                                                    }
                                                                    className="size-8 text-muted-foreground hover:text-rose-700 dark:hover:text-rose-400"
                                                                >
                                                                    <Trash2
                                                                        className="size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Button>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="space-y-3 tabular-nums md:hidden">
                                    {failedJobs.map((job) => {
                                        const isRetrying =
                                            retryingUuid === job.uuid;

                                        return (
                                            <div
                                                key={job.uuid}
                                                className="space-y-2.5 rounded-lg border border-border bg-card p-4 text-xs"
                                            >
                                                <div className="flex flex-wrap items-start justify-between gap-2">
                                                    <div>
                                                        <p className="text-sm font-medium text-foreground">
                                                            {job.short_name}
                                                        </p>
                                                        <p className="mt-0.5 font-mono text-[11px] text-muted-foreground">
                                                            {job.queue}
                                                            {job.tenant_name
                                                                ? ` (${job.tenant_name})`
                                                                : ''}
                                                        </p>
                                                    </div>
                                                    <span className="text-muted-foreground">
                                                        {formatDateTime(
                                                            job.failed_at,
                                                        )}
                                                    </span>
                                                </div>

                                                <p className="line-clamp-3 rounded-md border border-rose-200/70 bg-rose-50/60 p-2.5 font-mono text-[11px] text-rose-800 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300">
                                                    {job.exception_summary}
                                                </p>

                                                <div className="grid grid-cols-3 gap-2 pt-1">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            setCopiedException(
                                                                false,
                                                            );
                                                            setSelectedFailedJob(
                                                                job,
                                                            );
                                                        }}
                                                        className="min-h-11"
                                                    >
                                                        Trace
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                        size="sm"
                                                        disabled={isRetrying}
                                                        onClick={() =>
                                                            handleRetrySingle(
                                                                job,
                                                            )
                                                        }
                                                        className="min-h-11"
                                                    >
                                                        {isRetrying ? (
                                                            <Spinner className="mr-1.5 size-3.5" />
                                                        ) : null}
                                                        Retry
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setConfirmAction({
                                                                type: 'delete-single',
                                                                job,
                                                            })
                                                        }
                                                        className="min-h-11 text-rose-700 dark:text-rose-400"
                                                    >
                                                        Hapus
                                                    </Button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </>
                        )
                    ) : pendingJobs.length === 0 ? (
                        <div className="rounded-lg border border-dashed border-border bg-muted/20 px-6 py-10 text-center">
                            <Clock
                                className="mx-auto size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <p className="mt-3 text-sm font-medium text-foreground">
                                {hasActiveFilter
                                    ? 'Tidak ada antrean tertunda yang cocok dengan filter'
                                    : 'Antrean tertunda sedang kosong'}
                            </p>
                            <p className="mt-1 text-xs text-muted-foreground">
                                {hasActiveFilter
                                    ? 'Ubah kata kunci pencarian atau pilih semua antrean.'
                                    : 'Seluruh job asinkron telah selesai diproses worker atau belum ada tugas baru yang masuk ke tabel jobs.'}
                            </p>
                            {hasActiveFilter && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={handleResetFilters}
                                    className="mt-4"
                                >
                                    Reset Filter
                                </Button>
                            )}
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto rounded-lg border border-border bg-card md:block">
                                <table className="w-full border-collapse text-left text-xs">
                                    <thead className="border-b border-border bg-muted/40 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-3 font-medium">
                                                Job & Antrean
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Konteks Instansi
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Status & Percobaan
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Tersedia / Dibuat
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border tabular-nums">
                                        {pendingJobs.map((job) => (
                                            <tr
                                                key={job.id}
                                                className="hover:bg-muted/20"
                                            >
                                                <td className="px-4 py-3 align-top">
                                                    <div className="font-medium text-foreground">
                                                        {job.short_name}
                                                    </div>
                                                    <div className="mt-1 flex items-center gap-1.5">
                                                        <Badge
                                                            variant="outline"
                                                            className="font-mono text-[11px]"
                                                        >
                                                            {job.queue}
                                                        </Badge>
                                                        <span className="font-mono text-[11px] text-muted-foreground">
                                                            #{job.id}
                                                        </span>
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top text-muted-foreground">
                                                    {job.tenant_name ??
                                                        (job.tenant_id
                                                            ? `Tenant ${job.tenant_id.slice(0, 8)}`
                                                            : 'Platform Central')}
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            job.is_reserved
                                                                ? 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                                : 'border-border bg-muted/60 text-foreground'
                                                        }
                                                    >
                                                        {job.is_reserved
                                                            ? 'Diproses'
                                                            : 'Menunggu'}
                                                    </Badge>
                                                    <div className="mt-1 text-[11px] text-muted-foreground">
                                                        Percobaan:{' '}
                                                        {job.attempts}x
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top whitespace-nowrap text-muted-foreground">
                                                    <div>
                                                        Tersedia:{' '}
                                                        {formatDateTime(
                                                            job.available_at,
                                                        )}
                                                    </div>
                                                    <div className="mt-0.5 text-[11px]">
                                                        Masuk:{' '}
                                                        {formatDateTime(
                                                            job.created_at,
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="space-y-3 tabular-nums md:hidden">
                                {pendingJobs.map((job) => (
                                    <div
                                        key={job.id}
                                        className="space-y-2 rounded-lg border border-border bg-card p-4 text-xs"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <p className="text-sm font-medium text-foreground">
                                                    {job.short_name}
                                                </p>
                                                <p className="mt-0.5 font-mono text-[11px] text-muted-foreground">
                                                    {job.queue} (#{job.id})
                                                </p>
                                            </div>
                                            <Badge
                                                variant="outline"
                                                className={
                                                    job.is_reserved
                                                        ? 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                        : 'border-border bg-muted/60 text-foreground'
                                                }
                                            >
                                                {job.is_reserved
                                                    ? 'Diproses'
                                                    : 'Menunggu'}
                                            </Badge>
                                        </div>
                                        <div className="flex items-center justify-between text-muted-foreground">
                                            <span>
                                                {job.tenant_name ??
                                                    'Platform Central'}
                                            </span>
                                            <span>
                                                Percobaan: {job.attempts}x
                                            </span>
                                        </div>
                                        <p className="text-[11px] text-muted-foreground">
                                            Tersedia:{' '}
                                            {formatDateTime(job.available_at)}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </div>
            </div>

            <Dialog
                open={selectedFailedJob !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelectedFailedJob(null);
                    }
                }}
            >
                <DialogContent className="max-h-[88vh] overflow-y-auto sm:max-w-3xl">
                    {selectedFailedJob && (
                        <>
                            <DialogHeader>
                                <div className="flex flex-wrap items-center gap-2 pr-6">
                                    <DialogTitle className="text-base">
                                        Stack Trace:{' '}
                                        {selectedFailedJob.short_name}
                                    </DialogTitle>
                                    <Badge
                                        variant="outline"
                                        className="font-mono text-[11px]"
                                    >
                                        {selectedFailedJob.queue}
                                    </Badge>
                                </div>
                                <DialogDescription className="font-mono text-xs break-all">
                                    {selectedFailedJob.display_name}
                                </DialogDescription>
                            </DialogHeader>

                            <dl className="grid grid-cols-1 gap-2.5 rounded-md border border-border bg-muted/20 p-3.5 text-xs tabular-nums sm:grid-cols-2">
                                <div>
                                    <dt className="text-muted-foreground">
                                        UUID Job
                                    </dt>
                                    <dd className="mt-0.5 font-mono text-[11px] break-all text-foreground">
                                        {selectedFailedJob.uuid}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Waktu Gagal
                                    </dt>
                                    <dd className="mt-0.5 font-medium text-foreground">
                                        {formatDateTime(
                                            selectedFailedJob.failed_at,
                                        )}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Koneksi & Antrean
                                    </dt>
                                    <dd className="mt-0.5 font-mono text-foreground">
                                        {selectedFailedJob.connection} /{' '}
                                        {selectedFailedJob.queue}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Konteks Instansi
                                    </dt>
                                    <dd className="mt-0.5 font-medium text-foreground">
                                        {selectedFailedJob.tenant_name ??
                                            (selectedFailedJob.tenant_id
                                                ? `Tenant ${selectedFailedJob.tenant_id}`
                                                : 'Platform Central')}
                                    </dd>
                                </div>
                            </dl>

                            {Object.keys(selectedFailedJob.payload_meta)
                                .length > 0 && (
                                <div className="space-y-1.5">
                                    <p className="text-xs font-medium text-foreground">
                                        Metadata Payload (Tersanitasi)
                                    </p>
                                    <pre className="max-h-36 overflow-auto rounded-md border border-border bg-muted/40 p-3 font-mono text-[11px] leading-relaxed text-foreground">
                                        {formatJsonBlock(
                                            selectedFailedJob.payload_meta,
                                        )}
                                    </pre>
                                </div>
                            )}

                            <div className="space-y-1.5">
                                <p className="text-xs font-medium text-foreground">
                                    Exception & Stack Trace
                                </p>
                                <pre className="max-h-72 overflow-auto rounded-md border border-rose-200 bg-rose-50/40 p-3 font-mono text-[11px] leading-relaxed break-all whitespace-pre-wrap text-foreground dark:border-rose-900 dark:bg-rose-950/30">
                                    {selectedFailedJob.exception_full}
                                </pre>
                            </div>

                            <DialogFooter className="gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => void handleCopyException()}
                                >
                                    {copiedException ? (
                                        <>
                                            <Check
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                            Tersalin
                                        </>
                                    ) : (
                                        <>
                                            <Copy
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                            Salin Stack Trace
                                        </>
                                    )}
                                </Button>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled={
                                        retryingUuid === selectedFailedJob.uuid
                                    }
                                    onClick={() =>
                                        handleRetrySingle(selectedFailedJob)
                                    }
                                >
                                    {retryingUuid === selectedFailedJob.uuid ? (
                                        <Spinner className="mr-1.5 size-3.5" />
                                    ) : (
                                        <RotateCw
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                    )}
                                    Retry Job Ini
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() => setSelectedFailedJob(null)}
                                >
                                    Tutup
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={confirmAction !== null}
                onOpenChange={(open) => {
                    if (!open && !isConfirmingAction) {
                        setConfirmAction(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    {confirmAction && (
                        <>
                            <DialogHeader>
                                <DialogTitle className="text-base">
                                    {confirmAction.type === 'retry-all'
                                        ? 'Jadwalkan Ulang Semua Job Gagal?'
                                        : confirmAction.type === 'flush-all'
                                          ? 'Kosongkan Catatan Job Gagal?'
                                          : 'Hapus Catatan Job Gagal?'}
                                </DialogTitle>
                                <DialogDescription className="text-xs leading-relaxed">
                                    {confirmAction.type === 'retry-all'
                                        ? `Sebanyak ${formatNumber(confirmAction.count)} job gagal pada ${confirmAction.queue !== '' ? `antrean ${confirmAction.queue}` : 'semua antrean'} akan dimasukkan kembali ke antrean aktif dan tercatat di Audit Sistem.`
                                        : confirmAction.type === 'flush-all'
                                          ? `Sebanyak ${formatNumber(confirmAction.count)} catatan job gagal pada ${confirmAction.queue !== '' ? `antrean ${confirmAction.queue}` : 'semua antrean'} akan dihapus permanen dari tabel failed_jobs dan tercatat di Audit Sistem.`
                                          : `Catatan job gagal ${confirmAction.job.short_name} (UUID ${confirmAction.job.uuid.slice(0, 13)}) akan dihapus permanen dan tidak dapat dijadwalkan ulang.`}
                                </DialogDescription>
                            </DialogHeader>

                            <DialogFooter className="gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={isConfirmingAction}
                                    onClick={() => setConfirmAction(null)}
                                >
                                    Batal
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        confirmAction.type === 'retry-all'
                                            ? 'default'
                                            : 'destructive'
                                    }
                                    disabled={isConfirmingAction}
                                    onClick={handleExecuteConfirmAction}
                                >
                                    {isConfirmingAction ? (
                                        <Spinner className="mr-1.5 size-3.5" />
                                    ) : null}
                                    {confirmAction.type === 'retry-all'
                                        ? 'Ya, Retry Semua'
                                        : confirmAction.type === 'flush-all'
                                          ? 'Ya, Kosongkan'
                                          : 'Ya, Hapus'}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

CentralQueueMonitorIndex.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard Central',
            href: dashboard(),
        },
        {
            title: 'Monitor Antrean',
            href: queueMonitorIndexRoute(),
        },
    ],
};
