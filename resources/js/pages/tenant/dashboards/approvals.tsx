import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    Check,
    CheckSquare,
    Clock,
    FileScan,
    Inbox,
    Users,
    X,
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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import {
    decide as approvalDecideRoute,
    index as approvalInboxRoute,
} from '@/routes/tenant/approvals';
import { approvals as approvalsDashboardRoute } from '@/routes/tenant/dashboard';
import { index as delegationsIndexRoute } from '@/routes/tenant/organization/delegations';
import type { TenancyState } from '@/types';

type ApprovalsMetrics = {
    pending_count: number;
    actionable_by_me_count: number;
    overdue_24h_count: number;
    decided_in_range_count: number;
    avg_sla_hours: number;
    ocr_flagged_count: number;
    ocr_completed_in_range_count: number;
    active_delegations_count: number;
    delegated_pending_count: number;
};

type RequestVolumePoint = {
    date: string;
    label: string;
    leave: number;
    overtime: number;
    correction: number;
    total: number;
};

type SlaTrendPoint = {
    date: string;
    label: string;
    avg_hours: number;
    decided_count: number;
};

type PriorityInboxRow = {
    approval_id: number;
    approvable_id: number;
    category: 'leave' | 'overtime' | 'correction';
    category_label: string;
    sub_type_label: string;
    requester_name: string;
    requester_nip: string | null;
    unit_name: string | null;
    step_name: string;
    step_order: number;
    submitted_at: string;
    waiting_hours: number;
    is_overdue: boolean;
    ocr_status: 'none' | 'pending' | 'completed' | 'mismatch' | 'failed';
    ocr_note: string | null;
    summary_period: string;
    reason: string | null;
    can_act: boolean;
    via_delegation: boolean;
};

type ActiveDelegationRow = {
    id: number;
    from_member_name: string;
    from_member_nip: string | null;
    to_member_name: string;
    to_member_nip: string | null;
    unit_name: string;
    starts_at: string;
    ends_at: string;
    remaining_hours: number;
    notes: string | null;
    is_mine: boolean;
};

type Props = {
    scope: 'all' | 'unit';
    scope_label: string;
    range: '7d' | '14d' | '30d';
    request_type: 'all' | 'leave' | 'overtime' | 'correction';
    delegation_scope: 'all' | 'mine';
    has_member_profile: boolean;
    timezone: string;
    metrics: ApprovalsMetrics;
    request_volume_series: RequestVolumePoint[];
    sla_trend_series: SlaTrendPoint[];
    priority_inbox: PriorityInboxRow[];
    priority_inbox_total: number;
    active_delegations: ActiveDelegationRow[];
    generated_at: string;
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const RANGE_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: '7d', label: '7 Hari Terakhir' },
    { value: '14d', label: '14 Hari Terakhir' },
    { value: '30d', label: '30 Hari Terakhir' },
];

const CATEGORY_FILTERS: ReadonlyArray<{
    value: Props['request_type'];
    label: string;
}> = [
    { value: 'all', label: 'Semua' },
    { value: 'leave', label: 'Izin & Cuti' },
    { value: 'overtime', label: 'Lembur' },
    { value: 'correction', label: 'Koreksi' },
];

const VOLUME_CHART_CONFIG = {
    leave: {
        label: 'Izin & Cuti',
        color: 'var(--chart-1)',
    },
    overtime: {
        label: 'Lembur',
        color: 'var(--chart-2)',
    },
    correction: {
        label: 'Koreksi',
        color: 'var(--chart-4)',
    },
} satisfies ChartConfig;

const SLA_CHART_CONFIG = {
    avg_hours: {
        label: 'Rata-rata SLA (Jam)',
        color: 'var(--chart-3)',
    },
} satisfies ChartConfig;

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatHours(hours: number): string {
    if (hours < 1) {
        return `${Math.round(hours * 60)} mnt`;
    }

    if (hours >= 48) {
        return `${(hours / 24).toFixed(1)} hari`;
    }

    return `${hours.toFixed(1)} jam`;
}

function formatDateTime(iso: string, timezone: string): string {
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

function getOcrBadge(
    status: PriorityInboxRow['ocr_status'],
): { label: string; className: string } | null {
    switch (status) {
        case 'mismatch':
            return {
                label: 'OCR Tidak Cocok',
                className:
                    'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
            };
        case 'failed':
            return {
                label: 'OCR Gagal',
                className:
                    'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
            };
        case 'completed':
            return {
                label: 'OCR Terverifikasi',
                className:
                    'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
            };
        case 'pending':
            return {
                label: 'OCR Diproses',
                className:
                    'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300',
            };
        default:
            return null;
    }
}

function getCategoryBadgeClass(category: PriorityInboxRow['category']): string {
    switch (category) {
        case 'leave':
            return 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300';
        case 'overtime':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        default:
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
    }
}

export default function ApprovalsDashboard({
    scope_label: scopeLabel,
    range,
    request_type: requestType,
    delegation_scope: delegationScope,
    has_member_profile: hasMemberProfile,
    timezone,
    metrics,
    request_volume_series: requestVolumeSeries,
    sla_trend_series: slaTrendSeries,
    priority_inbox: priorityInbox,
    priority_inbox_total: priorityInboxTotal,
    active_delegations: activeDelegations,
    generated_at: generatedAt,
}: Props) {
    const { tenancy } = usePage<{ tenancy?: TenancyState }>().props;
    const { can } = usePermission();

    const [isRefreshing, setIsRefreshing] = useState(false);
    const [isFiltering, setIsFiltering] = useState(false);
    const [processingApprovalId, setProcessingApprovalId] = useState<
        number | null
    >(null);
    const [rejectTarget, setRejectTarget] = useState<PriorityInboxRow | null>(
        null,
    );
    const [rejectNotes, setRejectNotes] = useState('');
    const [rejectError, setRejectError] = useState<string | null>(null);

    const terms = tenancy?.terminology ?? {};
    const employeeLabel = terms.employee || 'Pegawai';
    const unitLabel = terms.unit || 'Unit Kerja';
    const delegationLabel = terms.delegation || 'Pelaksana Tugas';
    const nipLabel = terms.nip || 'NIP';

    const canDecideApprovals = can('approvals.update');
    const canViewInbox = can('approvals.view');
    const canViewDelegations = can('delegations.view');

    function navigateWithQuery(nextQuery: {
        range?: string;
        request_type?: string;
        delegation_scope?: string;
    }): void {
        router.get(
            approvalsDashboardRoute.url({
                query: {
                    range: nextQuery.range ?? range,
                    request_type: nextQuery.request_type ?? requestType,
                    delegation_scope:
                        nextQuery.delegation_scope ?? delegationScope,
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
        router.reload({
            onStart: () => setIsRefreshing(true),
            onFinish: () => setIsRefreshing(false),
        });
    }

    function handleQuickApprove(row: PriorityInboxRow): void {
        setProcessingApprovalId(row.approval_id);

        router.post(
            approvalDecideRoute.url(row.approval_id),
            {
                action: 'approve',
                decision_notes: null,
            },
            {
                preserveScroll: true,
                onFinish: () => setProcessingApprovalId(null),
            },
        );
    }

    function openRejectDialog(row: PriorityInboxRow): void {
        setRejectTarget(row);
        setRejectNotes('');
        setRejectError(null);
    }

    function closeRejectDialog(): void {
        if (processingApprovalId !== null) {
            return;
        }
        setRejectTarget(null);
        setRejectNotes('');
        setRejectError(null);
    }

    function handleSubmitReject(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();

        if (!rejectTarget) {
            return;
        }

        const trimmed = rejectNotes.trim();
        if (trimmed.length < 3) {
            setRejectError('Alasan penolakan wajib diisi minimal 3 karakter.');
            return;
        }

        setRejectError(null);
        setProcessingApprovalId(rejectTarget.approval_id);

        router.post(
            approvalDecideRoute.url(rejectTarget.approval_id),
            {
                action: 'reject',
                decision_notes: trimmed,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setRejectTarget(null);
                    setRejectNotes('');
                },
                onError: (errors) => {
                    setRejectError(
                        errors.decision_notes ??
                            'Gagal memproses penolakan persetujuan.',
                    );
                },
                onFinish: () => setProcessingApprovalId(null),
            },
        );
    }

    const totalVolumeInRange = requestVolumeSeries.reduce(
        (sum, item) => sum + item.total,
        0,
    );
    const hasSlaData = slaTrendSeries.some((item) => item.decided_count > 0);

    return (
        <>
            <Head title="Dashboard Persetujuan & Pengajuan" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Dashboard Persetujuan & Pengajuan"
                    description="Pantauan antrean persetujuan lintas izin/cuti, lembur, koreksi presensi, SLA penyelesaian, status OCR surat, dan delegasi aktif."
                    meta={`Cakupan: ${scopeLabel} | Diperbarui ${formatClockTime(generatedAt, timezone)} (${timezone})`}
                    dateRange={range}
                    dateRangeOptions={RANGE_OPTIONS}
                    onDateRangeChange={(nextRange) =>
                        navigateWithQuery({ range: nextRange })
                    }
                    dateRangeLabel="Pilih rentang waktu analitik persetujuan"
                    showAskAi={true}
                    askAiPrompt="Ringkas pengajuan izin, lembur, dan koreksi yang paling lama menunggu persetujuan"
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <>
                            {canViewInbox ? (
                                <Button
                                    asChild
                                    size="sm"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <Link href={approvalInboxRoute.url()}>
                                        <Inbox
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Kotak Persetujuan
                                    </Link>
                                </Button>
                            ) : null}
                            {canViewDelegations ? (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <Link href={delegationsIndexRoute.url()}>
                                        <Users
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        {delegationLabel}
                                    </Link>
                                </Button>
                            ) : null}
                        </>
                    }
                />

                <section
                    aria-label="Metrik Utama Persetujuan"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Antrean Menunggu"
                        value={metrics.pending_count}
                        icon={CheckSquare}
                        tone={
                            metrics.overdue_24h_count > 0
                                ? 'warning'
                                : 'default'
                        }
                        description={
                            metrics.overdue_24h_count > 0
                                ? `${formatNumber(metrics.overdue_24h_count)} menunggu > 24 jam (${formatNumber(metrics.actionable_by_me_count)} siap Anda putuskan)`
                                : `${formatNumber(metrics.actionable_by_me_count)} siap Anda putuskan`
                        }
                    />

                    <KpiCard
                        label="Rata-Rata SLA Persetujuan"
                        value={
                            metrics.decided_in_range_count > 0
                                ? metrics.avg_sla_hours.toFixed(1)
                                : '-'
                        }
                        suffix={
                            metrics.decided_in_range_count > 0
                                ? 'jam'
                                : undefined
                        }
                        icon={Clock}
                        tone={
                            metrics.avg_sla_hours > 24
                                ? 'warning'
                                : metrics.decided_in_range_count > 0
                                  ? 'success'
                                  : 'default'
                        }
                        description={`${formatNumber(metrics.decided_in_range_count)} keputusan dalam periode ini`}
                    />

                    <KpiCard
                        label="Peringatan OCR Surat"
                        value={metrics.ocr_flagged_count}
                        icon={FileScan}
                        tone={
                            metrics.ocr_flagged_count > 0 ? 'danger' : 'default'
                        }
                        description={`${formatNumber(metrics.ocr_completed_in_range_count)} dokumen selesai diekstrak OCR`}
                    />

                    <KpiCard
                        label={`${delegationLabel} Aktif`}
                        value={metrics.active_delegations_count}
                        icon={Users}
                        description={
                            metrics.delegated_pending_count > 0
                                ? `${formatNumber(metrics.delegated_pending_count)} antrean aktif lewat delegasi`
                                : 'Wewenang aktif saat ini'
                        }
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Bagaimana volume pengajuan harian per jenis?"
                        description="Jumlah pengajuan izin/cuti, lembur, dan koreksi presensi yang masuk setiap hari."
                        isLoading={isFiltering}
                        loadingMessage="Memuat volume pengajuan..."
                        isEmpty={totalVolumeInRange === 0}
                        emptyTitle="Belum ada pengajuan pada periode ini"
                        emptyDescription="Ubah rentang waktu ke 30 hari atau tunggu pengajuan baru dari pegawai."
                        className="lg:col-span-7"
                    >
                        <ChartContainer
                            config={VOLUME_CHART_CONFIG}
                            className="h-[260px] w-full"
                        >
                            <BarChart
                                data={requestVolumeSeries}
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
                                        <ChartTooltipContent indicator="dot" />
                                    }
                                />
                                <Bar
                                    dataKey="leave"
                                    stackId="requests"
                                    fill="var(--color-leave)"
                                    radius={[0, 0, 2, 2]}
                                />
                                <Bar
                                    dataKey="overtime"
                                    stackId="requests"
                                    fill="var(--color-overtime)"
                                />
                                <Bar
                                    dataKey="correction"
                                    stackId="requests"
                                    fill="var(--color-correction)"
                                    radius={[3, 3, 0, 0]}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>

                    <ChartCard
                        title="Berapa lama waktu penyelesaian persetujuan per hari?"
                        description="Rata-rata durasi (jam) sejak langkah persetujuan dibuat hingga diputuskan."
                        isLoading={isFiltering}
                        loadingMessage="Memuat tren SLA persetujuan..."
                        isEmpty={!hasSlaData}
                        emptyTitle="Belum ada keputusan pada periode ini"
                        emptyDescription="Tren SLA akan terbentuk setelah langkah persetujuan disetujui atau ditolak."
                        className="lg:col-span-5"
                    >
                        <ChartContainer
                            config={SLA_CHART_CONFIG}
                            className="h-[260px] w-full"
                        >
                            <LineChart
                                data={slaTrendSeries}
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
                                    dataKey="avg_hours"
                                    type="monotone"
                                    stroke="var(--color-avg_hours)"
                                    strokeWidth={2}
                                    dot={{ r: 3 }}
                                    activeDot={{ r: 5 }}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </LineChart>
                        </ChartContainer>
                    </ChartCard>
                </div>

                <section
                    aria-label="Antrean Persetujuan Prioritas"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-col gap-3 border-b border-border px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Antrean Persetujuan Prioritas (Terlama Menunggu)
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Diurutkan dari waktu tunggu terlama agar
                                pengajuan berisiko melewati SLA segera ditindak.
                            </p>
                        </div>

                        <div
                            role="group"
                            aria-label="Filter jenis pengajuan"
                            className="flex flex-wrap items-center gap-1.5"
                        >
                            {CATEGORY_FILTERS.map((option) => (
                                <Button
                                    key={option.value}
                                    type="button"
                                    size="sm"
                                    variant={
                                        requestType === option.value
                                            ? 'default'
                                            : 'outline'
                                    }
                                    onClick={() =>
                                        navigateWithQuery({
                                            request_type: option.value,
                                        })
                                    }
                                    className="min-h-9 text-xs"
                                >
                                    {option.label}
                                </Button>
                            ))}
                        </div>
                    </div>

                    {priorityInbox.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Tidak ada pengajuan menunggu pada filter ini.
                            Seluruh antrean dalam cakupan Anda telah diproses.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Pemohon & {unitLabel}
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Jenis & Periode
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Tahap & OCR
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Lama Menunggu
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Tindakan Cepat
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {priorityInbox.map((row) => {
                                            const ocrBadge = getOcrBadge(
                                                row.ocr_status,
                                            );
                                            const isBusy =
                                                processingApprovalId ===
                                                row.approval_id;
                                            const allowQuickDecision =
                                                row.can_act &&
                                                canDecideApprovals;

                                            return (
                                                <tr
                                                    key={row.approval_id}
                                                    className="transition-colors hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium text-foreground">
                                                            {row.requester_name}
                                                        </p>
                                                        <p className="text-[11px] text-muted-foreground">
                                                            {row.unit_name ??
                                                                '-'}
                                                            {row.requester_nip
                                                                ? ` | ${nipLabel}: ${row.requester_nip}`
                                                                : ''}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <Badge
                                                                variant="outline"
                                                                className={getCategoryBadgeClass(
                                                                    row.category,
                                                                )}
                                                            >
                                                                {
                                                                    row.sub_type_label
                                                                }
                                                            </Badge>
                                                            <span className="text-foreground">
                                                                {
                                                                    row.summary_period
                                                                }
                                                            </span>
                                                        </div>
                                                        {row.reason ? (
                                                            <p className="mt-1 line-clamp-1 max-w-xs text-[11px] text-muted-foreground">
                                                                {row.reason}
                                                            </p>
                                                        ) : null}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium text-foreground">
                                                            {row.step_name}
                                                        </p>
                                                        <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                                            {ocrBadge ? (
                                                                <Badge
                                                                    variant="outline"
                                                                    className={
                                                                        ocrBadge.className
                                                                    }
                                                                    title={
                                                                        row.ocr_note ??
                                                                        undefined
                                                                    }
                                                                >
                                                                    {
                                                                        ocrBadge.label
                                                                    }
                                                                </Badge>
                                                            ) : null}
                                                            {row.via_delegation ? (
                                                                <Badge variant="outline">
                                                                    Via Delegasi
                                                                </Badge>
                                                            ) : null}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <span
                                                            className={
                                                                row.is_overdue
                                                                    ? 'inline-flex items-center gap-1 font-semibold text-rose-700 dark:text-rose-400'
                                                                    : 'font-medium text-foreground'
                                                            }
                                                        >
                                                            {row.is_overdue ? (
                                                                <AlertTriangle
                                                                    className="size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            ) : null}
                                                            {formatHours(
                                                                row.waiting_hours,
                                                            )}
                                                        </span>
                                                        <p className="text-[11px] text-muted-foreground">
                                                            {formatDateTime(
                                                                row.submitted_at,
                                                                timezone,
                                                            )}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        {allowQuickDecision ? (
                                                            <div className="inline-flex items-center gap-1.5">
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        handleQuickApprove(
                                                                            row,
                                                                        )
                                                                    }
                                                                    disabled={
                                                                        isBusy
                                                                    }
                                                                    className="h-8 text-xs"
                                                                >
                                                                    <Check
                                                                        className="mr-1 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Setujui
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="outline"
                                                                    onClick={() =>
                                                                        openRejectDialog(
                                                                            row,
                                                                        )
                                                                    }
                                                                    disabled={
                                                                        isBusy
                                                                    }
                                                                    className="h-8 text-xs text-rose-700 hover:text-rose-800 dark:text-rose-400"
                                                                >
                                                                    <X
                                                                        className="mr-1 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Tolak
                                                                </Button>
                                                            </div>
                                                        ) : canViewInbox ? (
                                                            <Button
                                                                asChild
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-8 text-xs"
                                                            >
                                                                <Link
                                                                    href={approvalInboxRoute.url()}
                                                                >
                                                                    Lihat Inbox
                                                                    <ArrowRight
                                                                        className="ml-1 size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Link>
                                                            </Button>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                Menunggu pejabat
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
                                {priorityInbox.map((row) => {
                                    const ocrBadge = getOcrBadge(
                                        row.ocr_status,
                                    );
                                    const isBusy =
                                        processingApprovalId ===
                                        row.approval_id;
                                    const allowQuickDecision =
                                        row.can_act && canDecideApprovals;

                                    return (
                                        <div
                                            key={row.approval_id}
                                            className="flex flex-col gap-2.5 px-4 py-3.5 text-xs tabular-nums"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-medium text-foreground">
                                                        {row.requester_name}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {row.unit_name ?? '-'} |{' '}
                                                        {row.step_name}
                                                    </p>
                                                </div>
                                                <span
                                                    className={
                                                        row.is_overdue
                                                            ? 'shrink-0 font-semibold text-rose-700 dark:text-rose-400'
                                                            : 'shrink-0 text-muted-foreground'
                                                    }
                                                >
                                                    {formatHours(
                                                        row.waiting_hours,
                                                    )}
                                                </span>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Badge
                                                    variant="outline"
                                                    className={getCategoryBadgeClass(
                                                        row.category,
                                                    )}
                                                >
                                                    {row.sub_type_label}
                                                </Badge>
                                                <span className="text-muted-foreground">
                                                    {row.summary_period}
                                                </span>
                                                {ocrBadge ? (
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            ocrBadge.className
                                                        }
                                                    >
                                                        {ocrBadge.label}
                                                    </Badge>
                                                ) : null}
                                            </div>
                                            {allowQuickDecision ? (
                                                <div className="flex items-center gap-2 pt-1">
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        onClick={() =>
                                                            handleQuickApprove(
                                                                row,
                                                            )
                                                        }
                                                        disabled={isBusy}
                                                        className="min-h-10 flex-1 text-xs"
                                                    >
                                                        <Check
                                                            className="mr-1 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Setujui
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            openRejectDialog(
                                                                row,
                                                            )
                                                        }
                                                        disabled={isBusy}
                                                        className="min-h-10 flex-1 text-xs text-rose-700 dark:text-rose-400"
                                                    >
                                                        <X
                                                            className="mr-1 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Tolak
                                                    </Button>
                                                </div>
                                            ) : null}
                                        </div>
                                    );
                                })}
                            </div>

                            {priorityInboxTotal > priorityInbox.length ? (
                                <div className="border-t border-border/60 px-4 py-2.5 text-[11px] text-muted-foreground tabular-nums">
                                    Menampilkan{' '}
                                    {formatNumber(priorityInbox.length)} dari{' '}
                                    {formatNumber(priorityInboxTotal)} antrean
                                    terlama.
                                </div>
                            ) : null}
                        </>
                    )}
                </section>

                <section
                    aria-label={`Monitor ${delegationLabel} Aktif`}
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-col gap-3 border-b border-border px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Monitor {delegationLabel} Aktif
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Pelimpahan wewenang persetujuan yang sedang
                                berlaku saat ini, diurutkan dari yang paling
                                cepat berakhir.
                            </p>
                        </div>

                        {hasMemberProfile ? (
                            <div
                                role="group"
                                aria-label="Filter cakupan delegasi aktif"
                                className="flex items-center gap-1.5"
                            >
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        delegationScope === 'all'
                                            ? 'default'
                                            : 'outline'
                                    }
                                    onClick={() =>
                                        navigateWithQuery({
                                            delegation_scope: 'all',
                                        })
                                    }
                                    className="min-h-9 text-xs"
                                >
                                    Semua Cakupan
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        delegationScope === 'mine'
                                            ? 'default'
                                            : 'outline'
                                    }
                                    onClick={() =>
                                        navigateWithQuery({
                                            delegation_scope: 'mine',
                                        })
                                    }
                                    className="min-h-9 text-xs"
                                >
                                    Terkait Saya
                                </Button>
                            </div>
                        ) : null}
                    </div>

                    {activeDelegations.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Tidak ada {delegationLabel.toLowerCase()} yang
                            sedang aktif pada filter ini.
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
                                            <th className="px-4 py-2.5 font-medium">
                                                Pemberi Wewenang
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Penerima ({delegationLabel})
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Berlaku Hingga
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Sisa Waktu
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {activeDelegations.map((delegation) => (
                                            <tr
                                                key={delegation.id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3 font-medium text-foreground">
                                                    {delegation.unit_name}
                                                    {delegation.notes ? (
                                                        <p className="mt-0.5 font-normal text-muted-foreground">
                                                            {delegation.notes}
                                                        </p>
                                                    ) : null}
                                                </td>
                                                <td className="px-4 py-3 text-foreground">
                                                    {
                                                        delegation.from_member_name
                                                    }
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span className="font-medium text-foreground">
                                                        {
                                                            delegation.to_member_name
                                                        }
                                                    </span>
                                                    {delegation.is_mine ? (
                                                        <Badge
                                                            variant="outline"
                                                            className="ml-2 text-[10px]"
                                                        >
                                                            Terkait Anda
                                                        </Badge>
                                                    ) : null}
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                    {formatDateTime(
                                                        delegation.ends_at,
                                                        timezone,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right font-medium whitespace-nowrap text-foreground">
                                                    {formatHours(
                                                        delegation.remaining_hours,
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {activeDelegations.map((delegation) => (
                                    <div
                                        key={delegation.id}
                                        className="flex flex-col gap-1.5 px-4 py-3.5 text-xs tabular-nums"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-medium text-foreground">
                                                {delegation.unit_name}
                                            </span>
                                            <span className="font-medium text-foreground">
                                                Sisa{' '}
                                                {formatHours(
                                                    delegation.remaining_hours,
                                                )}
                                            </span>
                                        </div>
                                        <p className="text-muted-foreground">
                                            {delegation.from_member_name} ke{' '}
                                            <strong className="font-medium text-foreground">
                                                {delegation.to_member_name}
                                            </strong>
                                        </p>
                                        <p className="text-[11px] text-muted-foreground">
                                            Berakhir{' '}
                                            {formatDateTime(
                                                delegation.ends_at,
                                                timezone,
                                            )}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <Dialog
                open={rejectTarget !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        closeRejectDialog();
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Tolak Pengajuan</DialogTitle>
                        <DialogDescription>
                            {rejectTarget
                                ? `Masukkan alasan penolakan untuk pengajuan ${rejectTarget.sub_type_label.toLowerCase()} dari ${rejectTarget.requester_name} (${employeeLabel}).`
                                : ''}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSubmitReject} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="reject-decision-notes">
                                Alasan Penolakan
                            </Label>
                            <textarea
                                id="reject-decision-notes"
                                rows={3}
                                value={rejectNotes}
                                onChange={(event) =>
                                    setRejectNotes(event.target.value)
                                }
                                placeholder="Tuliskan alasan penolakan minimal 3 karakter..."
                                required
                                minLength={3}
                                maxLength={1000}
                                className="flex w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-colors placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden disabled:cursor-not-allowed disabled:opacity-50"
                            />
                            {rejectError ? (
                                <p
                                    role="alert"
                                    className="text-xs text-destructive"
                                >
                                    {rejectError}
                                </p>
                            ) : null}
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={closeRejectDialog}
                                disabled={processingApprovalId !== null}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={processingApprovalId !== null}
                            >
                                {processingApprovalId !== null
                                    ? 'Memproses...'
                                    : 'Konfirmasi Tolak'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

ApprovalsDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Persetujuan & Pengajuan',
            href: approvalsDashboardRoute(),
        },
    ],
};
