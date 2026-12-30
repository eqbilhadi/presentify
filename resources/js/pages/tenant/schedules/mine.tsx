import { Head, Link, router } from '@inertiajs/react';
import {
    AlertCircle,
    Calendar,
    ChevronLeft,
    ChevronRight,
    Clock,
    Fingerprint,
} from 'lucide-react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { usePermission } from '@/hooks/use-permission';
import { useTerminology } from '@/hooks/use-terminology';
import { index as checkInIndexRoute } from '@/routes/tenant/attendance/check-in';
import { mine as myScheduleRoute } from '@/routes/tenant/schedules';
import type {
    PersonalCurrentScheduleInfo,
    PersonalScheduleDayItem,
    PersonalScheduleMemberInfo,
    PersonalScheduleSummary,
    ScheduleSource,
} from '@/types';

type Props = {
    member: PersonalScheduleMemberInfo | null;
    weekStart: string;
    weekEnd: string;
    previousWeekStart: string;
    nextWeekStart: string;
    timezone: string;
    currentMemberSchedule: PersonalCurrentScheduleInfo | null;
    days: PersonalScheduleDayItem[];
    summary: PersonalScheduleSummary | null;
};

const SOURCE_LABELS: Record<
    ScheduleSource,
    { label: string; badgeClass: string }
> = {
    override: {
        label: 'Roster Khusus',
        badgeClass:
            'border-violet-200 bg-violet-50 text-violet-800 dark:border-violet-800 dark:bg-violet-950/60 dark:text-violet-300',
    },
    holiday: {
        label: 'Hari Libur',
        badgeClass:
            'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    },
    member_schedule: {
        label: 'Jadwal Individu',
        badgeClass:
            'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300',
    },
    unit_schedule: {
        label: 'Jadwal Unit',
        badgeClass:
            'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
    default_schedule: {
        label: 'Default Instansi',
        badgeClass: 'border-border bg-muted/50 text-muted-foreground',
    },
    policy_fallback: {
        label: 'Kebijakan Presensi',
        badgeClass: 'border-border bg-muted/40 text-muted-foreground',
    },
};

function formatDateShort(dateString: string): string {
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

function formatWeekRange(start: string, end: string): string {
    const [sy, sm, sd] = start.split('-').map(Number);
    const [ey, em, ed] = end.split('-').map(Number);
    if (!sy || !sm || !sd || !ey || !em || !ed) {
        return `${start} - ${end}`;
    }

    const startText = new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(sy, sm - 1, sd)));

    const endText = new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(ey, em - 1, ed)));

    return `${startText} - ${endText}`;
}

function formatDuration(minutes: number): string {
    if (minutes <= 0) {
        return '0 jam';
    }

    const hours = Math.floor(minutes / 60);
    const remainder = minutes % 60;

    if (hours === 0) {
        return `${remainder} mnt`;
    }

    if (remainder === 0) {
        return `${hours} jam`;
    }

    return `${hours} jam ${remainder} mnt`;
}

function formatDayScheduleHeadline(day: PersonalScheduleDayItem): string {
    if (day.is_holiday) {
        return day.holiday_name ?? 'Hari Libur';
    }

    if (!day.is_working_day || day.work_pattern === 'off') {
        return 'Libur Mingguan';
    }

    if (day.work_pattern === 'flexi') {
        return `Flexi (${day.earliest_check_in ?? '07:00'} - ${day.latest_check_in ?? '10:00'})`;
    }

    if (day.work_pattern === 'shift') {
        const shiftTitle = day.shift_code ? `Shift ${day.shift_code}` : 'Shift';
        if (day.start_time && day.end_time) {
            return `${shiftTitle} (${day.start_time} - ${day.end_time}${day.crosses_midnight ? ' +1' : ''})`;
        }

        return shiftTitle;
    }

    return `${day.start_time ?? '08:00'} - ${day.end_time ?? '16:30'}${day.crosses_midnight ? ' +1' : ''}`;
}

export default function MySchedulePage({
    member,
    weekStart,
    weekEnd,
    previousWeekStart,
    nextWeekStart,
    timezone,
    currentMemberSchedule,
    days,
    summary,
}: Props) {
    const { can } = usePermission();
    const canCheckIn = can('attendances.view');

    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const employeeLabel = useTerminology('employee', 'Pegawai');
    const attendanceLabel = useTerminology('attendance', 'Presensi');

    const [isLoading, setIsLoading] = useState(false);

    function navigateWeek(nextWeek: string): void {
        const query: Record<string, string> = {};
        if (nextWeek !== '') {
            query.week_start = nextWeek;
        }

        router.get(
            myScheduleRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsLoading(true),
                onFinish: () => setIsLoading(false),
            },
        );
    }

    return (
        <>
            <Head title="Jadwal Saya" />

            <div className="mx-auto flex w-full max-w-5xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b border-border pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                            Jadwal Saya
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {member ? (
                                <>
                                    {member.name}
                                    {member.nip ? ` (${member.nip})` : ''}
                                    {member.unit_name
                                        ? ` · ${unitLabel}: ${member.unit_name}`
                                        : ''}
                                    {' · '}
                                    <span className="font-medium text-foreground tabular-nums">
                                        {formatWeekRange(weekStart, weekEnd)}
                                    </span>
                                </>
                            ) : (
                                `Jadwal kerja mingguan pribadi (${formatWeekRange(weekStart, weekEnd)}).`
                            )}
                        </p>
                    </div>

                    {canCheckIn ? (
                        <Button
                            asChild
                            size="sm"
                            className="min-h-11 shrink-0 whitespace-nowrap sm:min-h-9"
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
                </header>

                {!member || !summary ? (
                    <section className="rounded-lg border border-dashed border-border bg-card px-6 py-12 text-center">
                        <AlertCircle
                            className="mx-auto size-8 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <h2 className="mt-3 text-base font-semibold text-foreground">
                            Profil {employeeLabel.toLowerCase()} belum terhubung
                        </h2>
                        <p className="mx-auto mt-1.5 max-w-md text-sm text-muted-foreground">
                            Akun login Anda belum dikaitkan dengan data{' '}
                            {employeeLabel.toLowerCase()} aktif pada instansi
                            ini. Hubungi administrator instansi agar jadwal
                            mingguan Anda dapat ditampilkan.
                        </p>
                    </section>
                ) : (
                    <>
                        <section
                            aria-label="Navigasi Minggu"
                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border bg-card p-3.5"
                        >
                            <div className="flex flex-wrap items-center gap-1.5">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={isLoading}
                                    onClick={() =>
                                        navigateWeek(previousWeekStart)
                                    }
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <ChevronLeft
                                        className="mr-1 size-4"
                                        aria-hidden="true"
                                    />
                                    Minggu Lalu
                                </Button>

                                <div className="flex items-center">
                                    <Label
                                        htmlFor="my-schedule-week-picker"
                                        className="sr-only"
                                    >
                                        Pilih minggu jadwal
                                    </Label>
                                    <Input
                                        id="my-schedule-week-picker"
                                        type="date"
                                        value={weekStart}
                                        disabled={isLoading}
                                        onChange={(event) => {
                                            if (event.target.value) {
                                                navigateWeek(
                                                    event.target.value,
                                                );
                                            }
                                        }}
                                        className="min-h-11 w-[10.5rem] text-xs tabular-nums sm:min-h-9"
                                    />
                                </div>

                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={isLoading}
                                    onClick={() => navigateWeek('')}
                                    className="min-h-11 sm:min-h-9"
                                >
                                    Minggu Ini
                                </Button>

                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={isLoading}
                                    onClick={() => navigateWeek(nextWeekStart)}
                                    className="min-h-11 sm:min-h-9"
                                >
                                    Minggu Depan
                                    <ChevronRight
                                        className="ml-1 size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                            </div>

                            <div className="flex items-center gap-2 text-xs text-muted-foreground">
                                {isLoading ? (
                                    <span className="inline-flex items-center gap-1.5">
                                        <Spinner className="size-3.5" />
                                        Memuat...
                                    </span>
                                ) : (
                                    <span>Zona waktu: {timezone}</span>
                                )}
                            </div>
                        </section>

                        <section
                            aria-label="Ringkasan Jam Kerja Mingguan"
                            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                        >
                            <div className="rounded-lg border border-border bg-card px-4 py-3">
                                <p className="text-xs text-muted-foreground">
                                    Hari Kerja
                                </p>
                                <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                                    {summary.working_days_count}
                                    <span className="ml-1 text-xs font-normal text-muted-foreground">
                                        hari
                                    </span>
                                </p>
                            </div>
                            <div className="rounded-lg border border-border bg-card px-4 py-3">
                                <p className="text-xs text-muted-foreground">
                                    Total Target Kerja
                                </p>
                                <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                                    {formatDuration(
                                        summary.total_required_minutes,
                                    )}
                                </p>
                            </div>
                            <div className="rounded-lg border border-border bg-card px-4 py-3">
                                <p className="text-xs text-muted-foreground">
                                    Libur / Off
                                </p>
                                <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                                    {summary.holiday_days_count +
                                        summary.off_days_count}
                                    <span className="ml-1 text-xs font-normal text-muted-foreground">
                                        hari
                                    </span>
                                </p>
                            </div>
                            <div className="rounded-lg border border-border bg-card px-4 py-3">
                                <p className="text-xs text-muted-foreground">
                                    Roster Khusus
                                </p>
                                <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                                    {summary.override_days_count}
                                    <span className="ml-1 text-xs font-normal text-muted-foreground">
                                        hari
                                    </span>
                                </p>
                            </div>
                        </section>

                        {currentMemberSchedule ? (
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-border bg-muted/25 px-4 py-2.5 text-xs text-muted-foreground">
                                <Calendar
                                    className="size-4 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <span>
                                    Jadwal mingguan aktif:{' '}
                                    <strong className="font-medium text-foreground">
                                        {currentMemberSchedule.work_schedule_name ??
                                            'Jadwal Kustom 7 Hari'}
                                    </strong>{' '}
                                    (berlaku sejak{' '}
                                    <span className="tabular-nums">
                                        {formatDateShort(
                                            currentMemberSchedule.effective_from,
                                        )}
                                    </span>
                                    {currentMemberSchedule.effective_to
                                        ? ` s.d. ${formatDateShort(currentMemberSchedule.effective_to)}`
                                        : ''}
                                    ).
                                </span>
                            </div>
                        ) : null}

                        <section
                            aria-label="Rincian Jadwal 7 Hari"
                            className="space-y-2.5"
                        >
                            {days.map((day) => {
                                const sourceMeta =
                                    SOURCE_LABELS[day.source] ??
                                    SOURCE_LABELS.policy_fallback;
                                const isWorking =
                                    day.is_working_day &&
                                    !day.is_holiday &&
                                    day.work_pattern !== 'off';

                                return (
                                    <article
                                        key={day.date}
                                        className={`flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between ${
                                            day.is_today
                                                ? 'border-primary/60 bg-primary/5'
                                                : isWorking
                                                  ? 'border-border bg-card'
                                                  : 'border-border/70 bg-muted/20'
                                        }`}
                                    >
                                        <div className="flex items-start gap-3">
                                            <div
                                                className={`flex w-14 shrink-0 flex-col items-center justify-center rounded-md border px-2 py-1.5 text-center tabular-nums ${
                                                    day.is_today
                                                        ? 'border-primary/50 bg-primary/10 text-foreground'
                                                        : 'border-border bg-background text-foreground'
                                                }`}
                                            >
                                                <span className="text-[11px] font-medium text-muted-foreground">
                                                    {day.short_label}
                                                </span>
                                                <span className="text-sm font-semibold">
                                                    {day.date.slice(8, 10)}
                                                </span>
                                            </div>

                                            <div className="min-w-0 space-y-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <h2 className="text-sm font-semibold text-foreground">
                                                        {day.label},{' '}
                                                        <span className="font-normal text-muted-foreground tabular-nums">
                                                            {formatDateShort(
                                                                day.date,
                                                            )}
                                                        </span>
                                                    </h2>
                                                    {day.is_today ? (
                                                        <Badge variant="default">
                                                            Hari Ini
                                                        </Badge>
                                                    ) : null}
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            sourceMeta.badgeClass
                                                        }
                                                    >
                                                        {sourceMeta.label}
                                                    </Badge>
                                                </div>

                                                <p className="flex items-center gap-1.5 text-sm font-medium text-foreground tabular-nums">
                                                    <Clock
                                                        className="size-3.5 shrink-0 text-muted-foreground"
                                                        aria-hidden="true"
                                                    />
                                                    {formatDayScheduleHeadline(
                                                        day,
                                                    )}
                                                </p>

                                                {day.override_reason ? (
                                                    <p className="text-xs text-muted-foreground">
                                                        Catatan:{' '}
                                                        {day.override_reason}
                                                    </p>
                                                ) : null}
                                            </div>
                                        </div>

                                        {isWorking ? (
                                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-border/60 pt-2.5 text-xs text-muted-foreground tabular-nums sm:border-t-0 sm:pt-0 sm:text-right">
                                                {day.break_minutes > 0 ? (
                                                    <span>
                                                        Istirahat:{' '}
                                                        <strong className="font-medium text-foreground">
                                                            {day.break_minutes}{' '}
                                                            mnt
                                                        </strong>
                                                    </span>
                                                ) : null}
                                                {day.required_daily_minutes &&
                                                day.required_daily_minutes >
                                                    0 ? (
                                                    <span>
                                                        Target:{' '}
                                                        <strong className="font-medium text-foreground">
                                                            {formatDuration(
                                                                day.required_daily_minutes,
                                                            )}
                                                        </strong>
                                                    </span>
                                                ) : null}
                                                {day.late_tolerance_minutes !==
                                                null ? (
                                                    <span>
                                                        Toleransi:{' '}
                                                        <strong className="font-medium text-foreground">
                                                            {
                                                                day.late_tolerance_minutes
                                                            }{' '}
                                                            mnt
                                                        </strong>
                                                    </span>
                                                ) : null}
                                            </div>
                                        ) : (
                                            <span className="text-xs text-muted-foreground">
                                                Tidak wajib check-in
                                            </span>
                                        )}
                                    </article>
                                );
                            })}
                        </section>
                    </>
                )}
            </div>
        </>
    );
}
