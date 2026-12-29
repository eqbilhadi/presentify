import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    CheckCircle2,
    KeyRound,
    Monitor,
    QrCode,
    ShieldCheck,
    WifiOff,
} from 'lucide-react';
import { useState } from 'react';
import {
    Bar,
    BarChart,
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
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import { kioskOffline as kioskOfflineRoute } from '@/routes/tenant/dashboard';
import { index as kioskIndexRoute } from '@/routes/tenant/kiosk';
import type { TenancyState } from '@/types';

type KioskOfflineMetrics = {
    total_kiosks_count: number;
    online_kiosks_count: number;
    idle_kiosks_count: number;
    waiting_pair_kiosks_count: number;
    revoked_kiosks_count: number;
    active_pairing_codes_count: number;
    total_check_ins_in_range: number;
    kiosk_scans_in_range_count: number;
    offline_sync_24h_count: number;
    avg_sync_delay_minutes: number;
};

type MethodDistributionSlice = {
    channel: 'mobile' | 'kiosk_qr' | 'offline_sync';
    label: string;
    count: number;
    percentage: number;
};

type KioskActivityRow = {
    device_id: string;
    device_name: string;
    unit_name: string;
    scans_count: number;
    unique_members_count: number;
};

type KioskFleetRow = {
    id: string;
    name: string;
    unit_name: string;
    fleet_status: 'online' | 'idle' | 'waiting_pair' | 'revoked';
    fleet_status_label: string;
    rotation_seconds: number;
    is_active: boolean;
    is_paired: boolean;
    paired_at: string | null;
    last_heartbeat_at: string | null;
    has_active_pairing_code: boolean;
    pairing_code_expires_at: string | null;
    scans_in_range: number;
};

type OfflineSyncLogRow = {
    id: number;
    member_name: string;
    member_nip: string | null;
    unit_name: string;
    attendance_date: string;
    check_in_method_label: string;
    client_recorded_at: string | null;
    synced_at: string | null;
    delay_minutes: number;
    has_signature: boolean;
    status: string;
    status_label: string;
};

type Props = {
    range: '7d' | '14d' | '30d';
    timezone: string;
    metrics: KioskOfflineMetrics;
    method_distribution: MethodDistributionSlice[];
    kiosk_activity: KioskActivityRow[];
    kiosk_fleet: KioskFleetRow[];
    offline_sync_logs: OfflineSyncLogRow[];
    generated_at: string;
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const RANGE_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: '7d', label: '7 Hari Terakhir' },
    { value: '14d', label: '14 Hari Terakhir' },
    { value: '30d', label: '30 Hari Terakhir' },
];

const METHOD_CHART_CONFIG = {
    mobile: {
        label: 'Mobile / Web Online',
        color: 'var(--chart-1)',
    },
    kiosk_qr: {
        label: 'Kiosk QR',
        color: 'var(--chart-2)',
    },
    offline_sync: {
        label: 'Offline Sync',
        color: 'var(--chart-4)',
    },
} satisfies ChartConfig;

const METHOD_FILL_MAP: Record<MethodDistributionSlice['channel'], string> = {
    mobile: 'var(--color-mobile)',
    kiosk_qr: 'var(--color-kiosk_qr)',
    offline_sync: 'var(--color-offline_sync)',
};

const KIOSK_ACTIVITY_CHART_CONFIG = {
    scans_count: {
        label: 'Total Pindaian',
        color: 'var(--chart-2)',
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

function getFleetStatusBadgeClass(
    status: KioskFleetRow['fleet_status'],
): string {
    switch (status) {
        case 'online':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'idle':
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'waiting_pair':
            return 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300';
        default:
            return 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
    }
}

export default function KioskOfflineDashboard({
    range,
    timezone,
    metrics,
    method_distribution: methodDistribution,
    kiosk_activity: kioskActivity,
    kiosk_fleet: kioskFleet,
    offline_sync_logs: offlineSyncLogs,
    generated_at: generatedAt,
}: Props) {
    const { tenancy } = usePage<{ tenancy?: TenancyState }>().props;
    const { can } = usePermission();

    const [isRefreshing, setIsRefreshing] = useState(false);
    const [isChangingRange, setIsChangingRange] = useState(false);

    const terms = tenancy?.terminology ?? {};
    const employeeLabel = terms.employee || 'Pegawai';
    const unitLabel = terms.unit || 'Unit Kerja';
    const nipLabel = terms.nip || 'NIP';
    const canManageKiosk = can('kiosk.manage');

    function handleRangeChange(nextRange: string): void {
        if (nextRange === range) {
            return;
        }

        router.get(
            kioskOfflineRoute.url({ query: { range: nextRange } }),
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
            kioskOfflineRoute.url({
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

    const nonZeroMethodSlices = methodDistribution.filter(
        (slice) => slice.count > 0,
    );

    return (
        <>
            <Head title="Dashboard Kiosk & Sinkronisasi Offline" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Dashboard Kiosk & Sinkronisasi Offline"
                    description="Pemantauan armada anjungan QR Kiosk, kode pairing aktif, distribusi kanal presensi, serta log sinkronisasi offline 24 jam terakhir."
                    meta={`Diperbarui ${formatClockTime(generatedAt, timezone)} (${timezone})`}
                    dateRange={range}
                    dateRangeOptions={RANGE_OPTIONS}
                    onDateRangeChange={handleRangeChange}
                    dateRangeLabel="Pilih rentang waktu aktivitas kiosk"
                    showAskAi={true}
                    askAiPrompt="Ringkas aktivitas presensi kiosk dan sinkronisasi offline minggu ini"
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        canManageKiosk ? (
                            <Button
                                asChild
                                size="sm"
                                className="min-h-11 sm:min-h-9"
                            >
                                <Link href={kioskIndexRoute.url()}>
                                    <QrCode
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Kelola Kiosk
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />

                <section
                    aria-label="Metrik Utama Kiosk dan Offline Sync"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Armada Kiosk Online"
                        value={metrics.online_kiosks_count}
                        suffix={`/ ${formatNumber(metrics.total_kiosks_count)}`}
                        icon={Monitor}
                        tone={
                            metrics.total_kiosks_count > 0 &&
                            metrics.online_kiosks_count === 0
                                ? 'warning'
                                : 'default'
                        }
                        description={`${formatNumber(metrics.idle_kiosks_count)} idle, ${formatNumber(metrics.waiting_pair_kiosks_count)} tunggu pairing`}
                    />

                    <KpiCard
                        label="Kode Pairing Aktif"
                        value={metrics.active_pairing_codes_count}
                        icon={KeyRound}
                        description={`${formatNumber(metrics.revoked_kiosks_count)} perangkat nonaktif/dicabut`}
                    />

                    <KpiCard
                        label="Scan QR Kiosk"
                        value={metrics.kiosk_scans_in_range_count}
                        icon={QrCode}
                        description={`Dari ${formatNumber(metrics.total_check_ins_in_range)} check-in pada periode ini`}
                    />

                    <KpiCard
                        label="Sinkronisasi Offline (24 Jam)"
                        value={metrics.offline_sync_24h_count}
                        icon={WifiOff}
                        tone={
                            metrics.avg_sync_delay_minutes > 60
                                ? 'warning'
                                : 'default'
                        }
                        description={
                            metrics.offline_sync_24h_count > 0
                                ? `Rata-rata jeda ${formatNumber(metrics.avg_sync_delay_minutes)} menit`
                                : 'Tidak ada batch offline 24 jam terakhir'
                        }
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Bagaimana perbandingan kanal presensi?"
                        description="Proporsi presensi Mobile/Web Online, Kiosk QR, dan Offline Sync pada periode terpilih."
                        isLoading={isChangingRange}
                        loadingMessage="Memuat komposisi metode presensi..."
                        isEmpty={metrics.total_check_ins_in_range === 0}
                        emptyTitle="Belum ada data check-in pada periode ini"
                        emptyDescription="Perbandingan kanal akan tampil otomatis setelah presensi masuk tercatat."
                        className="lg:col-span-5"
                    >
                        <div className="flex flex-col gap-4">
                            <div className="relative">
                                <ChartContainer
                                    config={METHOD_CHART_CONFIG}
                                    className="mx-auto h-[210px] w-full max-w-[230px]"
                                >
                                    <PieChart>
                                        <ChartTooltip
                                            content={
                                                <ChartTooltipContent
                                                    hideLabel
                                                    nameKey="channel"
                                                />
                                            }
                                        />
                                        <Pie
                                            data={nonZeroMethodSlices}
                                            dataKey="count"
                                            nameKey="channel"
                                            innerRadius={54}
                                            outerRadius={84}
                                            paddingAngle={2}
                                            strokeWidth={1}
                                        >
                                            {nonZeroMethodSlices.map(
                                                (slice) => (
                                                    <Cell
                                                        key={slice.channel}
                                                        fill={
                                                            METHOD_FILL_MAP[
                                                                slice.channel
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
                                        {formatNumber(
                                            metrics.total_check_ins_in_range,
                                        )}
                                    </span>
                                    <span className="text-[11px] text-muted-foreground">
                                        Check-In
                                    </span>
                                </div>
                            </div>

                            <dl className="space-y-2 border-t border-border/60 pt-3 text-xs tabular-nums">
                                {methodDistribution.map((slice) => (
                                    <div
                                        key={slice.channel}
                                        className="flex items-center justify-between gap-2"
                                    >
                                        <dt className="flex items-center gap-2 text-muted-foreground">
                                            <span
                                                className="size-2.5 shrink-0 rounded-[2px]"
                                                style={{
                                                    backgroundColor:
                                                        METHOD_CHART_CONFIG[
                                                            slice.channel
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
                        title="Lokasi kiosk mana yang paling aktif dipindai?"
                        description="Total pindaian QR (check-in dan check-out) per perangkat anjungan pada periode terpilih."
                        isLoading={isChangingRange}
                        loadingMessage="Memuat aktivitas pindaian kiosk..."
                        isEmpty={kioskActivity.length === 0}
                        emptyTitle="Belum ada aktivitas pindaian QR Kiosk"
                        emptyDescription="Scan presensi melalui anjungan Kiosk QR akan langsung terdata di grafik ini."
                        className="lg:col-span-7"
                    >
                        <ChartContainer
                            config={KIOSK_ACTIVITY_CHART_CONFIG}
                            className="h-[270px] w-full"
                        >
                            <BarChart
                                data={kioskActivity}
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
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                />
                                <YAxis
                                    type="category"
                                    dataKey="device_name"
                                    tickLine={false}
                                    axisLine={false}
                                    width={136}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="dot" />
                                    }
                                />
                                <Bar
                                    dataKey="scans_count"
                                    fill="var(--color-scans_count)"
                                    radius={[0, 4, 4, 0]}
                                    maxBarSize={24}
                                />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>
                </div>

                <section
                    aria-label="Status Armada Kiosk"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Status Armada Kiosk
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Kesehatan heartbeat (ambang online 5 menit),
                                rotasi QR TOTP, dan status pairing seluruh
                                perangkat kiosk.
                            </p>
                        </div>
                        <Badge variant="outline" className="tabular-nums">
                            {formatNumber(kioskFleet.length)} perangkat
                        </Badge>
                    </div>

                    {kioskFleet.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Belum ada perangkat kiosk terdaftar. Tambahkan
                            perangkat di menu Manajemen Kiosk untuk mulai
                            memantau armada.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Perangkat & {unitLabel}
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Status Armada
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Rotasi QR
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Heartbeat Terakhir
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Pindaian ({range})
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {kioskFleet.map((device) => (
                                            <tr
                                                key={device.id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3">
                                                    <p className="font-medium text-foreground">
                                                        {device.name}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {device.unit_name}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <Badge
                                                            variant="outline"
                                                            className={getFleetStatusBadgeClass(
                                                                device.fleet_status,
                                                            )}
                                                        >
                                                            {
                                                                device.fleet_status_label
                                                            }
                                                        </Badge>
                                                        {device.has_active_pairing_code ? (
                                                            <Badge
                                                                variant="outline"
                                                                className="text-[10px]"
                                                            >
                                                                Kode Pairing
                                                                Aktif
                                                            </Badge>
                                                        ) : null}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                    {device.rotation_seconds}{' '}
                                                    detik
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                    {formatDateTime(
                                                        device.last_heartbeat_at,
                                                        timezone,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right font-medium whitespace-nowrap text-foreground">
                                                    {formatNumber(
                                                        device.scans_in_range,
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {kioskFleet.map((device) => (
                                    <div
                                        key={device.id}
                                        className="flex flex-col gap-1.5 px-4 py-3.5 text-xs tabular-nums"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <p className="font-medium text-foreground">
                                                    {device.name}
                                                </p>
                                                <p className="text-[11px] text-muted-foreground">
                                                    {device.unit_name}
                                                </p>
                                            </div>
                                            <Badge
                                                variant="outline"
                                                className={getFleetStatusBadgeClass(
                                                    device.fleet_status,
                                                )}
                                            >
                                                {device.fleet_status_label}
                                            </Badge>
                                        </div>
                                        <p className="text-[11px] text-muted-foreground">
                                            Rotasi {device.rotation_seconds} dtk
                                            | Pindaian:{' '}
                                            {formatNumber(
                                                device.scans_in_range,
                                            )}{' '}
                                            | Heartbeat:{' '}
                                            {formatDateTime(
                                                device.last_heartbeat_at,
                                                timezone,
                                            )}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>

                <section
                    aria-label="Log Sinkronisasi Offline 24 Jam Terakhir"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Log Sinkronisasi Offline (24 Jam Terakhir)
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Catatan presensi yang direkam secara luring dan
                                telah disinkronkan ke server beserta jeda waktu
                                dan validitas tanda tangan kriptografis.
                            </p>
                        </div>
                        <Badge variant="outline" className="tabular-nums">
                            {formatNumber(metrics.offline_sync_24h_count)}{' '}
                            catatan
                        </Badge>
                    </div>

                    {offlineSyncLogs.length === 0 ? (
                        <div className="flex items-center justify-center gap-2 px-4 py-8 text-xs text-muted-foreground">
                            <CheckCircle2
                                className="size-4 text-emerald-600 dark:text-emerald-400"
                                aria-hidden="true"
                            />
                            <span>
                                Tidak ada unggahan sinkronisasi offline dalam 24
                                jam terakhir.
                            </span>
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
                                                Direkam di Klien
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Tersinkronisasi
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Jeda
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Integritas
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {offlineSyncLogs.map((log) => (
                                            <tr
                                                key={log.id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3">
                                                    <p className="font-medium text-foreground">
                                                        {log.member_name}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {log.unit_name}
                                                        {log.member_nip
                                                            ? ` | ${nipLabel}: ${log.member_nip}`
                                                            : ''}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <p className="font-medium text-foreground">
                                                        {log.attendance_date}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {
                                                            log.check_in_method_label
                                                        }
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                    {formatDateTime(
                                                        log.client_recorded_at,
                                                        timezone,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap text-foreground">
                                                    {formatDateTime(
                                                        log.synced_at,
                                                        timezone,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right font-medium whitespace-nowrap text-foreground">
                                                    {formatNumber(
                                                        log.delay_minutes,
                                                    )}{' '}
                                                    mnt
                                                </td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap">
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            log.has_signature
                                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                                : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                        }
                                                    >
                                                        {log.has_signature ? (
                                                            <span className="inline-flex items-center gap-1">
                                                                <ShieldCheck
                                                                    className="size-3"
                                                                    aria-hidden="true"
                                                                />
                                                                HMAC Valid
                                                            </span>
                                                        ) : (
                                                            'Tanpa Signature'
                                                        )}
                                                    </Badge>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {offlineSyncLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="flex flex-col gap-1.5 px-4 py-3.5 text-xs tabular-nums"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <p className="font-medium text-foreground">
                                                    {log.member_name}
                                                </p>
                                                <p className="text-[11px] text-muted-foreground">
                                                    {log.unit_name} |{' '}
                                                    {log.attendance_date}
                                                </p>
                                            </div>
                                            <span className="font-medium text-foreground">
                                                +
                                                {formatNumber(
                                                    log.delay_minutes,
                                                )}{' '}
                                                mnt
                                            </span>
                                        </div>
                                        <p className="text-[11px] text-muted-foreground">
                                            Klien:{' '}
                                            {formatDateTime(
                                                log.client_recorded_at,
                                                timezone,
                                            )}{' '}
                                            | Server:{' '}
                                            {formatDateTime(
                                                log.synced_at,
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
        </>
    );
}

KioskOfflineDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Kiosk & Sinkronisasi Offline',
            href: kioskOfflineRoute(),
        },
    ],
};
