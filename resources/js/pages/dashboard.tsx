import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    CalendarCheck2,
    Clock,
    FileText,
    Fingerprint,
    UserCheck,
    Users,
    UserX,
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
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import { index as checkInIndexRoute } from '@/routes/tenant/attendance/check-in';
import { index as reportsIndexRoute } from '@/routes/tenant/attendance/reports';
import { index as leaveRequestsIndexRoute } from '@/routes/tenant/leave-requests';
import type { TenancyState } from '@/types';

type DailyMetrics = {
    total_members: number;
    present_count: number;
    on_time_count: number;
    late_count: number;
    leave_count: number;
    holiday_count: number;
    scheduled_off_count: number;
    absent_count: number;
    not_checked_in_count: number;
    attendance_rate: number;
    avg_late_minutes: number;
};

type HourlyCheckInPoint = {
    hour: string;
    label: string;
    on_time: number;
    late: number;
    total: number;
};

type StatusDistributionSlice = {
    status: 'on_time' | 'late' | 'leave' | 'not_checked_in';
    label: string;
    count: number;
    percentage: number;
};

type LiveFeedRow = {
    id: number;
    member_id: number;
    member_name: string;
    member_nip: string | null;
    unit_name: string | null;
    check_in_at: string | null;
    check_in_time: string;
    check_out_time: string | null;
    check_in_method: string | null;
    check_in_method_label: string;
    status: string;
    status_label: string;
    late_minutes: number;
    is_offline_sync: boolean;
};

type NotCheckedInRow = {
    member_id: number;
    name: string;
    nip: string | null;
    position: string | null;
    unit_name: string | null;
    status: string;
    status_label: string;
};

type PersonalTodaySummary = {
    member_name: string;
    member_nip: string | null;
    position: string | null;
    unit_name: string | null;
    status: string;
    status_label: string;
    check_in_time: string | null;
    check_out_time: string | null;
    check_in_method_label: string | null;
    late_minutes: number;
    worked_minutes: number;
    leave_label: string | null;
};

type PersonalRecentRow = {
    id: number;
    attendance_date: string;
    check_in_time: string | null;
    check_out_time: string | null;
    status: string;
    status_label: string;
    late_minutes: number;
    worked_minutes: number;
    check_in_method_label: string | null;
};

type Props = {
    has_access: boolean;
    scope: 'all' | 'unit' | 'self' | 'none';
    scope_label: string;
    scoped_unit_names: string[];
    selected_date: string;
    is_today: boolean;
    timezone: string;
    metrics: DailyMetrics | null;
    hourly_check_ins: HourlyCheckInPoint[];
    status_distribution: StatusDistributionSlice[];
    live_feed: LiveFeedRow[];
    not_checked_in: NotCheckedInRow[];
    not_checked_in_total: number;
    personal_today: PersonalTodaySummary | null;
    personal_recent: PersonalRecentRow[];
    generated_at: string;
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const HOURLY_CHART_CONFIG = {
    on_time: {
        label: 'Tepat Waktu',
        color: 'var(--chart-2)',
    },
    late: {
        label: 'Terlambat',
        color: 'var(--chart-4)',
    },
} satisfies ChartConfig;

const STATUS_CHART_CONFIG = {
    on_time: {
        label: 'Tepat Waktu',
        color: 'var(--chart-2)',
    },
    late: {
        label: 'Terlambat',
        color: 'var(--chart-4)',
    },
    leave: {
        label: 'Izin / Cuti',
        color: 'var(--chart-3)',
    },
    not_checked_in: {
        label: 'Belum Hadir',
        color: 'var(--chart-5)',
    },
} satisfies ChartConfig;

const STATUS_FILL_MAP: Record<StatusDistributionSlice['status'], string> = {
    on_time: 'var(--color-on_time)',
    late: 'var(--color-late)',
    leave: 'var(--color-leave)',
    not_checked_in: 'var(--color-not_checked_in)',
};

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatReadableDate(dateString: string): string {
    const [year, month, day] = dateString.split('-').map(Number);
    if (!year || !month || !day) {
        return dateString;
    }

    return new Intl.DateTimeFormat('id-ID', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

function formatShortDate(dateString: string): string {
    const [year, month, day] = dateString.split('-').map(Number);
    if (!year || !month || !day) {
        return dateString;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

function formatDuration(minutes: number): string {
    if (minutes <= 0) {
        return '0 mnt';
    }

    const hours = Math.floor(minutes / 60);
    const remaining = minutes % 60;

    if (hours === 0) {
        return `${remaining} mnt`;
    }

    if (remaining === 0) {
        return `${hours} jam`;
    }

    return `${hours} jam ${remaining} mnt`;
}

function formatGeneratedTime(iso: string, timezone: string): string {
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

function getStatusBadgeClass(status: string): string {
    switch (status) {
        case 'present':
        case 'on_time':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'late':
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'early_leave':
        case 'leave':
            return 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300';
        case 'absent':
            return 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
        default:
            return 'border-border bg-muted/40 text-muted-foreground';
    }
}

export default function Dashboard({
    has_access: hasAccess,
    scope,
    scope_label: scopeLabel,
    scoped_unit_names: scopedUnitNames,
    selected_date: selectedDate,
    is_today: isToday,
    timezone,
    metrics,
    hourly_check_ins: hourlyCheckIns,
    status_distribution: statusDistribution,
    live_feed: liveFeed,
    not_checked_in: notCheckedIn,
    not_checked_in_total: notCheckedInTotal,
    personal_today: personalToday,
    personal_recent: personalRecent,
    generated_at: generatedAt,
}: Props) {
    const { tenancy } = usePage<{ tenancy?: TenancyState }>().props;
    const { can } = usePermission();

    const [isRefreshing, setIsRefreshing] = useState(false);
    const [isChangingDate, setIsChangingDate] = useState(false);

    const terms = tenancy?.terminology ?? {};
    const employeeLabel = terms.employee || 'Pegawai';
    const unitLabel = terms.unit || 'Unit Kerja';
    const attendanceLabel = terms.attendance || 'Presensi';
    const leaveLabel = terms.leave || 'Izin & Cuti';
    const nipLabel = terms.nip || 'NIP';

    const canCheckIn = can('attendances.view');
    const canViewLeave = can('leaves.view');
    const canViewReports = can('attendance_reports.view');

    function handleDateChange(nextDate: string): void {
        if (!nextDate || nextDate === selectedDate) {
            return;
        }

        router.get(
            dashboard.url({ query: { date: nextDate } }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsChangingDate(true),
                onFinish: () => setIsChangingDate(false),
            },
        );
    }

    function handleResetToday(): void {
        router.get(
            dashboard.url(),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsChangingDate(true),
                onFinish: () => setIsChangingDate(false),
            },
        );
    }

    function handleRefresh(): void {
        router.reload({
            onStart: () => setIsRefreshing(true),
            onFinish: () => setIsRefreshing(false),
        });
    }

    const dateControls = (
        <div className="flex flex-wrap items-center gap-2">
            <label htmlFor="daily-dashboard-date" className="sr-only">
                Pilih tanggal pantauan {attendanceLabel.toLowerCase()}
            </label>
            <Input
                id="daily-dashboard-date"
                type="date"
                value={selectedDate}
                onChange={(event) => handleDateChange(event.target.value)}
                disabled={isChangingDate}
                className="min-h-11 w-[10.5rem] text-xs tabular-nums sm:min-h-9"
            />
            {!isToday ? (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={handleResetToday}
                    disabled={isChangingDate}
                    className="min-h-11 sm:min-h-9"
                >
                    Hari Ini
                </Button>
            ) : null}
        </div>
    );

    if (!hasAccess) {
        return (
            <>
                <Head title="Dashboard Kehadiran Harian" />

                <div className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-4 py-10 sm:px-6">
                    <div className="rounded-lg border border-border bg-card p-6">
                        <div className="flex items-start gap-3">
                            <AlertCircle
                                className="mt-0.5 size-5 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <div className="space-y-1.5">
                                <h1 className="text-lg font-semibold tracking-tight text-foreground">
                                    Akses Dashboard Terbatas
                                </h1>
                                <p className="text-sm text-muted-foreground">
                                    Peran akun Anda tidak memiliki izin melihat
                                    ringkasan kehadiran harian. Hubungi
                                    administrator instansi jika Anda memerlukan
                                    akses dashboard.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </>
        );
    }

    if (scope === 'self') {
        const personalStatusTone =
            personalToday?.status === 'present'
                ? 'success'
                : personalToday?.status === 'late'
                  ? 'warning'
                  : personalToday?.status === 'absent'
                    ? 'danger'
                    : 'default';

        return (
            <>
                <Head title="Kehadiran Harian Saya" />

                <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                    <DashboardHeader
                        title="Kehadiran Harian Saya"
                        description={`Ringkasan ${attendanceLabel.toLowerCase()} pribadi untuk ${formatReadableDate(selectedDate)}.`}
                        meta={`${scopeLabel} | Diperbarui pukul ${formatGeneratedTime(generatedAt, timezone)} (${timezone})`}
                        showAskAi={true}
                        askAiPrompt={`Ringkas riwayat ${attendanceLabel.toLowerCase()} saya minggu ini`}
                        onRefresh={handleRefresh}
                        isRefreshing={isRefreshing}
                        actions={
                            <>
                                {dateControls}
                                {canCheckIn ? (
                                    <Button
                                        asChild
                                        size="sm"
                                        className="min-h-11 sm:min-h-9"
                                    >
                                        <Link href={checkInIndexRoute.url()}>
                                            <Fingerprint
                                                className="mr-1.5 size-4"
                                                aria-hidden="true"
                                            />
                                            Catat {attendanceLabel}
                                        </Link>
                                    </Button>
                                ) : null}
                            </>
                        }
                    />

                    {!personalToday ? (
                        <section className="rounded-lg border border-dashed border-border bg-card p-6 text-center">
                            <p className="text-sm font-medium text-foreground">
                                Profil {employeeLabel.toLowerCase()} belum
                                terhubung
                            </p>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Akun login Anda belum dikaitkan dengan data{' '}
                                {employeeLabel.toLowerCase()} aktif pada
                                instansi ini. Hubungi administrator untuk
                                menyelesaikan pemetaan profil.
                            </p>
                        </section>
                    ) : (
                        <>
                            <section
                                aria-label="Status Kehadiran Pribadi"
                                className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                            >
                                <KpiCard
                                    label="Status Hari Ini"
                                    value={personalToday.status_label}
                                    icon={UserCheck}
                                    tone={personalStatusTone}
                                    description={
                                        personalToday.unit_name
                                            ? `${unitLabel}: ${personalToday.unit_name}`
                                            : (personalToday.position ??
                                              personalToday.member_name)
                                    }
                                />
                                <KpiCard
                                    label="Jam Masuk"
                                    value={personalToday.check_in_time ?? '-'}
                                    icon={Clock}
                                    description={
                                        personalToday.check_in_method_label ??
                                        (isToday
                                            ? 'Belum ada catatan masuk'
                                            : 'Tidak ada catatan masuk')
                                    }
                                />
                                <KpiCard
                                    label="Jam Pulang"
                                    value={personalToday.check_out_time ?? '-'}
                                    icon={CalendarCheck2}
                                    description={
                                        personalToday.worked_minutes > 0
                                            ? `Durasi kerja ${formatDuration(personalToday.worked_minutes)}`
                                            : 'Menunggu check-out'
                                    }
                                />
                                <KpiCard
                                    label="Keterlambatan"
                                    value={personalToday.late_minutes}
                                    suffix="mnt"
                                    icon={AlertCircle}
                                    tone={
                                        personalToday.late_minutes > 0
                                            ? 'warning'
                                            : 'default'
                                    }
                                    description={
                                        personalToday.late_minutes > 0
                                            ? 'Tercatat melewati jam masuk'
                                            : 'Tidak ada keterlambatan'
                                    }
                                />
                            </section>

                            <section
                                aria-label="Tindakan Cepat Pribadi"
                                className="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-card px-4 py-3.5"
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="text-sm font-medium text-foreground">
                                        {personalToday.member_name}
                                        {personalToday.member_nip ? (
                                            <span className="ml-2 text-xs font-normal text-muted-foreground tabular-nums">
                                                {nipLabel}:{' '}
                                                {personalToday.member_nip}
                                            </span>
                                        ) : null}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {personalToday.leave_label
                                            ? `Anda sedang dalam status ${personalToday.leave_label} yang telah disetujui.`
                                            : personalToday.check_in_time
                                              ? 'Data kehadiran hari ini sudah tercatat pada sistem.'
                                              : `Silakan catat ${attendanceLabel.toLowerCase()} atau ajukan ${leaveLabel.toLowerCase()} jika berhalangan hadir.`}
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    {canViewLeave ? (
                                        <Button
                                            asChild
                                            variant="outline"
                                            size="sm"
                                            className="min-h-11 sm:min-h-9"
                                        >
                                            <Link
                                                href={leaveRequestsIndexRoute.url()}
                                            >
                                                <FileText
                                                    className="mr-1.5 size-4"
                                                    aria-hidden="true"
                                                />
                                                Ajukan {leaveLabel}
                                            </Link>
                                        </Button>
                                    ) : null}
                                </div>
                            </section>

                            <section
                                aria-label="Riwayat 7 Hari Terakhir"
                                className="rounded-lg border border-border bg-card"
                            >
                                <div className="border-b border-border px-4 py-3.5">
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Riwayat 7 Hari Terakhir
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        Catatan {attendanceLabel.toLowerCase()}{' '}
                                        pribadi hingga tanggal{' '}
                                        {formatShortDate(selectedDate)}.
                                    </p>
                                </div>

                                {personalRecent.length === 0 ? (
                                    <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                                        Belum ada riwayat{' '}
                                        {attendanceLabel.toLowerCase()} dalam 7
                                        hari terakhir.
                                    </div>
                                ) : (
                                    <>
                                        <div className="hidden overflow-x-auto md:block">
                                            <table className="w-full text-left text-xs tabular-nums">
                                                <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                                    <tr>
                                                        <th className="px-4 py-2.5 font-medium">
                                                            Tanggal
                                                        </th>
                                                        <th className="px-4 py-2.5 font-medium">
                                                            Status
                                                        </th>
                                                        <th className="px-4 py-2.5 font-medium">
                                                            Masuk
                                                        </th>
                                                        <th className="px-4 py-2.5 font-medium">
                                                            Pulang
                                                        </th>
                                                        <th className="px-4 py-2.5 font-medium">
                                                            Metode
                                                        </th>
                                                        <th className="px-4 py-2.5 text-right font-medium">
                                                            Telat
                                                        </th>
                                                        <th className="px-4 py-2.5 text-right font-medium">
                                                            Durasi
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-border">
                                                    {personalRecent.map(
                                                        (row) => (
                                                            <tr
                                                                key={row.id}
                                                                className="transition-colors hover:bg-muted/25"
                                                            >
                                                                <td className="px-4 py-3 font-medium whitespace-nowrap text-foreground">
                                                                    {formatShortDate(
                                                                        row.attendance_date,
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap">
                                                                    <Badge
                                                                        variant="outline"
                                                                        className={getStatusBadgeClass(
                                                                            row.status,
                                                                        )}
                                                                    >
                                                                        {
                                                                            row.status_label
                                                                        }
                                                                    </Badge>
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-foreground">
                                                                    {row.check_in_time ??
                                                                        '-'}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-foreground">
                                                                    {row.check_out_time ??
                                                                        '-'}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                                    {row.check_in_method_label ??
                                                                        '-'}
                                                                </td>
                                                                <td className="px-4 py-3 text-right whitespace-nowrap text-foreground">
                                                                    {row.late_minutes >
                                                                    0
                                                                        ? `${row.late_minutes} mnt`
                                                                        : '-'}
                                                                </td>
                                                                <td className="px-4 py-3 text-right whitespace-nowrap text-muted-foreground">
                                                                    {row.worked_minutes >
                                                                    0
                                                                        ? formatDuration(
                                                                              row.worked_minutes,
                                                                          )
                                                                        : '-'}
                                                                </td>
                                                            </tr>
                                                        ),
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>

                                        <div className="divide-y divide-border md:hidden">
                                            {personalRecent.map((row) => (
                                                <div
                                                    key={row.id}
                                                    className="flex flex-col gap-2 px-4 py-3.5 text-xs tabular-nums"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="font-medium text-foreground">
                                                            {formatShortDate(
                                                                row.attendance_date,
                                                            )}
                                                        </span>
                                                        <Badge
                                                            variant="outline"
                                                            className={getStatusBadgeClass(
                                                                row.status,
                                                            )}
                                                        >
                                                            {row.status_label}
                                                        </Badge>
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-muted-foreground">
                                                        <span>
                                                            Masuk:{' '}
                                                            <strong className="font-medium text-foreground">
                                                                {row.check_in_time ??
                                                                    '-'}
                                                            </strong>
                                                        </span>
                                                        <span>
                                                            Pulang:{' '}
                                                            <strong className="font-medium text-foreground">
                                                                {row.check_out_time ??
                                                                    '-'}
                                                            </strong>
                                                        </span>
                                                        {row.late_minutes >
                                                        0 ? (
                                                            <span>
                                                                Telat{' '}
                                                                {
                                                                    row.late_minutes
                                                                }{' '}
                                                                mnt
                                                            </span>
                                                        ) : null}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </>
                                )}
                            </section>
                        </>
                    )}
                </div>
            </>
        );
    }

    const totalExpected = metrics
        ? Math.max(
              0,
              metrics.total_members -
                  metrics.leave_count -
                  metrics.holiday_count -
                  (metrics.scheduled_off_count ?? 0),
          )
        : 0;
    const totalCheckInsForChart = hourlyCheckIns.reduce(
        (sum, item) => sum + item.total,
        0,
    );
    const nonZeroStatusSlices = statusDistribution.filter(
        (slice) => slice.count > 0,
    );
    const donutCenterTotal = metrics
        ? Math.max(
              0,
              metrics.total_members -
                  metrics.holiday_count -
                  (metrics.scheduled_off_count ?? 0),
          )
        : 0;

    return (
        <>
            <Head title="Dashboard Kehadiran Harian" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Dashboard Kehadiran Harian"
                    description={`Pantauan real-time ${attendanceLabel.toLowerCase()} ${employeeLabel.toLowerCase()} untuk ${formatReadableDate(selectedDate)}.`}
                    meta={
                        <span>
                            Cakupan: {scopeLabel}
                            {scopedUnitNames.length > 1
                                ? ` (${scopedUnitNames.slice(0, 3).join(', ')}${scopedUnitNames.length > 3 ? `, +${scopedUnitNames.length - 3}` : ''})`
                                : ''}
                            {' | '}Diperbarui{' '}
                            {formatGeneratedTime(generatedAt, timezone)} (
                            {timezone})
                        </span>
                    }
                    showAskAi={true}
                    askAiPrompt={`Siapa saja ${employeeLabel.toLowerCase()} yang terlambat atau belum hadir pada ${selectedDate}?`}
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <>
                            {dateControls}
                            {canCheckIn ? (
                                <Button
                                    asChild
                                    size="sm"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <Link href={checkInIndexRoute.url()}>
                                        <Fingerprint
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Catat {attendanceLabel}
                                    </Link>
                                </Button>
                            ) : null}
                        </>
                    }
                />

                {metrics ? (
                    <section
                        aria-label="Metrik Kehadiran Hari Ini"
                        className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                    >
                        <KpiCard
                            label="Hadir"
                            value={metrics.present_count}
                            suffix={`/ ${formatNumber(totalExpected)}`}
                            icon={UserCheck}
                            tone={
                                totalExpected > 0 &&
                                metrics.attendance_rate >= 90
                                    ? 'success'
                                    : 'default'
                            }
                            description={`${formatNumber(metrics.on_time_count)} tepat waktu (${metrics.attendance_rate.toFixed(1)}%)`}
                        />

                        <KpiCard
                            label="Terlambat"
                            value={metrics.late_count}
                            icon={Clock}
                            tone={
                                metrics.late_count > 0 ? 'warning' : 'default'
                            }
                            description={
                                metrics.late_count > 0
                                    ? `Rata-rata ${formatNumber(metrics.avg_late_minutes)} menit`
                                    : 'Belum ada keterlambatan'
                            }
                        />

                        <KpiCard
                            label={leaveLabel}
                            value={metrics.leave_count}
                            icon={FileText}
                            description={
                                metrics.holiday_count > 0 &&
                                (metrics.scheduled_off_count ?? 0) > 0
                                    ? `${formatNumber(metrics.holiday_count)} hari libur, ${formatNumber(metrics.scheduled_off_count)} libur jadwal`
                                    : metrics.holiday_count > 0
                                      ? `${formatNumber(metrics.holiday_count)} tercatat hari libur`
                                      : (metrics.scheduled_off_count ?? 0) > 0
                                        ? `${formatNumber(metrics.scheduled_off_count)} terjadwal libur`
                                        : 'Disetujui aktif pada tanggal ini'
                            }
                        />

                        <KpiCard
                            label="Belum Hadir"
                            value={metrics.not_checked_in_count}
                            icon={UserX}
                            tone={
                                metrics.absent_count > 0 ? 'danger' : 'default'
                            }
                            description={
                                metrics.absent_count > 0
                                    ? `Termasuk ${formatNumber(metrics.absent_count)} tanpa keterangan`
                                    : `Dari ${formatNumber(metrics.total_members)} ${employeeLabel.toLowerCase()} aktif`
                            }
                        />
                    </section>
                ) : null}

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Kapan puncak jam check-in hari ini?"
                        description={`Distribusi jumlah check-in per jam (${timezone}) antara tepat waktu dan terlambat.`}
                        isLoading={isChangingDate}
                        loadingMessage="Memuat distribusi jam check-in..."
                        isEmpty={totalCheckInsForChart === 0}
                        emptyTitle="Belum ada check-in tercatat"
                        emptyDescription={`Distribusi per jam akan tampil begitu ${employeeLabel.toLowerCase()} melakukan check-in pada ${formatShortDate(selectedDate)}.`}
                        className="lg:col-span-8"
                    >
                        <ChartContainer
                            config={HOURLY_CHART_CONFIG}
                            className="h-[270px] w-full"
                        >
                            <BarChart
                                data={hourlyCheckIns}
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
                                <Bar
                                    dataKey="on_time"
                                    stackId="check_in"
                                    fill="var(--color-on_time)"
                                    radius={[0, 0, 2, 2]}
                                />
                                <Bar
                                    dataKey="late"
                                    stackId="check_in"
                                    fill="var(--color-late)"
                                    radius={[3, 3, 0, 0]}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>

                    <ChartCard
                        title="Bagaimana komposisi status kehadiran hari ini?"
                        description={`Proporsi seluruh ${employeeLabel.toLowerCase()} aktif dalam cakupan akses Anda.`}
                        isLoading={isChangingDate}
                        loadingMessage="Memuat komposisi status..."
                        isEmpty={donutCenterTotal === 0}
                        emptyTitle={`Belum ada ${employeeLabel.toLowerCase()} aktif`}
                        emptyDescription={`Tambahkan data ${employeeLabel.toLowerCase()} aktif untuk melihat komposisi kehadiran harian.`}
                        className="lg:col-span-4"
                    >
                        <div className="flex flex-col gap-4">
                            <div className="relative">
                                <ChartContainer
                                    config={STATUS_CHART_CONFIG}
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
                                        {formatNumber(donutCenterTotal)}
                                    </span>
                                    <span className="text-[11px] text-muted-foreground">
                                        {employeeLabel} Aktif
                                    </span>
                                </div>
                            </div>

                            <dl className="space-y-2 border-t border-border/60 pt-3 text-xs tabular-nums">
                                {statusDistribution.map((slice) => (
                                    <div
                                        key={slice.status}
                                        className="flex items-center justify-between gap-2"
                                    >
                                        <dt className="flex items-center gap-2 text-muted-foreground">
                                            <span
                                                className="size-2.5 shrink-0 rounded-[2px]"
                                                style={{
                                                    backgroundColor:
                                                        STATUS_CHART_CONFIG[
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

                <div className="grid grid-cols-1 gap-6 xl:grid-cols-12">
                    <section
                        aria-label="Live Check-In Feed"
                        className="rounded-lg border border-border bg-card xl:col-span-7"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                            <div className="flex items-start gap-2.5">
                                <Users
                                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <div>
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Live Check-In Feed
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        20 aktivitas check-in terbaru pada{' '}
                                        {formatShortDate(selectedDate)}.
                                    </p>
                                </div>
                            </div>
                            {canViewReports ? (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className="h-8 text-xs"
                                >
                                    <Link href={reportsIndexRoute.url()}>
                                        Laporan Lengkap
                                    </Link>
                                </Button>
                            ) : null}
                        </div>

                        {liveFeed.length === 0 ? (
                            <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                                Belum ada check-in yang masuk pada{' '}
                                {formatShortDate(selectedDate)}. Data akan
                                muncul setelah {employeeLabel.toLowerCase()}{' '}
                                melakukan {attendanceLabel.toLowerCase()}.
                            </div>
                        ) : (
                            <>
                                <div className="hidden overflow-x-auto md:block">
                                    <table className="w-full text-left text-xs tabular-nums">
                                        <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                            <tr>
                                                <th className="px-4 py-2.5 font-medium">
                                                    {employeeLabel}
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    {unitLabel}
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Masuk
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Metode
                                                </th>
                                                <th className="px-4 py-2.5 font-medium">
                                                    Status
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border">
                                            {liveFeed.map((row) => (
                                                <tr
                                                    key={row.id}
                                                    className="transition-colors hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium text-foreground">
                                                            {row.member_name}
                                                        </p>
                                                        {row.member_nip ? (
                                                            <p className="text-[11px] text-muted-foreground">
                                                                {nipLabel}:{' '}
                                                                {row.member_nip}
                                                            </p>
                                                        ) : null}
                                                    </td>
                                                    <td className="px-4 py-3 text-muted-foreground">
                                                        {row.unit_name ?? '-'}
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <p className="font-medium text-foreground">
                                                            {row.check_in_time}
                                                        </p>
                                                        {row.check_out_time ? (
                                                            <p className="text-[11px] text-muted-foreground">
                                                                Pulang{' '}
                                                                {
                                                                    row.check_out_time
                                                                }
                                                            </p>
                                                        ) : null}
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                        <span className="inline-flex items-center gap-1">
                                                            {
                                                                row.check_in_method_label
                                                            }
                                                            {row.is_offline_sync ? (
                                                                <span
                                                                    title="Disinkronkan dari mode offline"
                                                                    className="inline-flex items-center text-amber-700 dark:text-amber-400"
                                                                >
                                                                    <WifiOff
                                                                        className="size-3"
                                                                        aria-hidden="true"
                                                                    />
                                                                    <span className="sr-only">
                                                                        Sinkron
                                                                        offline
                                                                    </span>
                                                                </span>
                                                            ) : null}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <Badge
                                                            variant="outline"
                                                            className={getStatusBadgeClass(
                                                                row.status,
                                                            )}
                                                        >
                                                            {row.status_label}
                                                            {row.late_minutes >
                                                            0
                                                                ? ` +${row.late_minutes}m`
                                                                : ''}
                                                        </Badge>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="divide-y divide-border md:hidden">
                                    {liveFeed.map((row) => (
                                        <div
                                            key={row.id}
                                            className="flex flex-col gap-2 px-4 py-3.5 text-xs tabular-nums"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="truncate font-medium text-foreground">
                                                        {row.member_name}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {row.unit_name ?? '-'}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant="outline"
                                                    className={getStatusBadgeClass(
                                                        row.status,
                                                    )}
                                                >
                                                    {row.status_label}
                                                    {row.late_minutes > 0
                                                        ? ` +${row.late_minutes}m`
                                                        : ''}
                                                </Badge>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-muted-foreground">
                                                <span>
                                                    Masuk{' '}
                                                    <strong className="font-medium text-foreground">
                                                        {row.check_in_time}
                                                    </strong>
                                                </span>
                                                <span>
                                                    {row.check_in_method_label}
                                                </span>
                                                {row.is_offline_sync ? (
                                                    <span className="text-amber-700 dark:text-amber-400">
                                                        Offline Sync
                                                    </span>
                                                ) : null}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </section>

                    <section
                        aria-label="Daftar Belum Hadir"
                        className="rounded-lg border border-border bg-card xl:col-span-5"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                            <div className="flex items-start gap-2.5">
                                <UserX
                                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <div>
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Belum Hadir Hari Ini
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        {employeeLabel} aktif tanpa catatan
                                        check-in maupun{' '}
                                        {leaveLabel.toLowerCase()}.
                                    </p>
                                </div>
                            </div>
                            <Badge variant="outline" className="tabular-nums">
                                {formatNumber(notCheckedInTotal)} orang
                            </Badge>
                        </div>

                        {notCheckedIn.length === 0 ? (
                            <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                                Seluruh {employeeLabel.toLowerCase()} dalam
                                cakupan Anda telah check-in atau memiliki{' '}
                                {leaveLabel.toLowerCase()} yang disetujui.
                            </div>
                        ) : (
                            <>
                                <div className="divide-y divide-border">
                                    {notCheckedIn.map((person) => (
                                        <div
                                            key={person.member_id}
                                            className="flex items-start justify-between gap-3 px-4 py-3 text-xs transition-colors hover:bg-muted/25"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-foreground">
                                                    {person.name}
                                                </p>
                                                <p className="truncate text-[11px] text-muted-foreground">
                                                    {person.unit_name ?? '-'}
                                                    {person.position
                                                        ? ` | ${person.position}`
                                                        : ''}
                                                </p>
                                                {person.nip ? (
                                                    <p className="text-[11px] text-muted-foreground tabular-nums">
                                                        {nipLabel}: {person.nip}
                                                    </p>
                                                ) : null}
                                            </div>
                                            <Badge
                                                variant="outline"
                                                className={getStatusBadgeClass(
                                                    person.status,
                                                )}
                                            >
                                                {person.status_label}
                                            </Badge>
                                        </div>
                                    ))}
                                </div>

                                {notCheckedInTotal > notCheckedIn.length ? (
                                    <div className="border-t border-border/60 px-4 py-2.5 text-[11px] text-muted-foreground tabular-nums">
                                        Menampilkan{' '}
                                        {formatNumber(notCheckedIn.length)} dari{' '}
                                        {formatNumber(notCheckedInTotal)}{' '}
                                        {employeeLabel.toLowerCase()} yang belum
                                        hadir.
                                    </div>
                                ) : null}
                            </>
                        )}
                    </section>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
    ],
};
