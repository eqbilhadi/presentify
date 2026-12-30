import { Head, router } from '@inertiajs/react';
import {
    CalendarClock,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Copy,
    Download,
    FileSpreadsheet,
    Search,
    Upload,
    Users,
    X,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { MemberWeeklyScheduleDialog } from '@/components/schedule/member-weekly-schedule-dialog';
import { RosterOverrideDialog } from '@/components/schedule/roster-override-dialog';
import {
    RosterBulkAssignDialog,
    RosterCopyPreviousWeekDialog,
    RosterImportCsvDialog,
} from '@/components/schedule/roster-toolbar-dialogs';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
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
import { useTerminology } from '@/hooks/use-terminology';
import {
    exportMethod as exportRosterCsvRoute,
    index as rosterIndexRoute,
} from '@/routes/tenant/schedules/roster';
import type {
    MemberUnitOption,
    ResolvedDayScheduleItem,
    RosterDayHeader,
    RosterImportResult,
    RosterMatrixRow,
    RosterMemberInfo,
    RosterShiftOption,
    RosterSummary,
    RosterTemplateOption,
    ScheduleSource,
    WeeklyDaysMap,
    WorkSchedulePolicyOption,
} from '@/types';

type Props = {
    scope: 'all' | 'unit' | 'none';
    scopeLabel: string;
    canAssign: boolean;
    weekStart: string;
    weekEnd: string;
    previousWeekStart: string;
    nextWeekStart: string;
    days: RosterDayHeader[];
    rows: RosterMatrixRow[];
    summary: RosterSummary;
    unitOptions: MemberUnitOption[];
    templateOptions: RosterTemplateOption[];
    shiftOptions: RosterShiftOption[];
    policyOptions: WorkSchedulePolicyOption[];
    defaultWeeklyDays: WeeklyDaysMap;
    filters: {
        week_start: string;
        unit_id: string;
        search: string;
    };
};

const SOURCE_META: Record<
    ScheduleSource,
    { label: string; cellClass: string; badgeClass: string }
> = {
    override: {
        label: 'Override',
        cellClass:
            'border-violet-200 bg-violet-50/70 hover:bg-violet-50 dark:border-violet-800/80 dark:bg-violet-950/35 dark:hover:bg-violet-950/55',
        badgeClass:
            'border-violet-200 bg-violet-100/80 text-violet-800 dark:border-violet-800 dark:bg-violet-950 dark:text-violet-300',
    },
    holiday: {
        label: 'Libur',
        cellClass:
            'border-rose-200 bg-rose-50/70 hover:bg-rose-50 dark:border-rose-800/80 dark:bg-rose-950/35 dark:hover:bg-rose-950/55',
        badgeClass:
            'border-rose-200 bg-rose-100/80 text-rose-800 dark:border-rose-800 dark:bg-rose-950 dark:text-rose-300',
    },
    member_schedule: {
        label: 'Individu',
        cellClass:
            'border-sky-200 bg-sky-50/50 hover:bg-sky-50 dark:border-sky-800/70 dark:bg-sky-950/25 dark:hover:bg-sky-950/45',
        badgeClass:
            'border-sky-200 bg-sky-100/70 text-sky-800 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-300',
    },
    unit_schedule: {
        label: 'Unit',
        cellClass:
            'border-emerald-200 bg-emerald-50/40 hover:bg-emerald-50 dark:border-emerald-800/70 dark:bg-emerald-950/25 dark:hover:bg-emerald-950/45',
        badgeClass:
            'border-emerald-200 bg-emerald-100/70 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
    },
    default_schedule: {
        label: 'Default',
        cellClass:
            'border-border bg-background hover:bg-muted/30 dark:hover:bg-muted/20',
        badgeClass: 'border-border bg-muted/50 text-muted-foreground',
    },
    policy_fallback: {
        label: 'Kebijakan',
        cellClass:
            'border-border bg-background hover:bg-muted/30 dark:hover:bg-muted/20',
        badgeClass: 'border-border bg-muted/40 text-muted-foreground',
    },
};

function formatDayColumnDate(dateString: string): string {
    const [year, month, day] = dateString.split('-').map(Number);
    if (!year || !month || !day) {
        return dateString;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

function formatWeekRangeLabel(start: string, end: string): string {
    const [sy, sm, sd] = start.split('-').map(Number);
    const [ey, em, ed] = end.split('-').map(Number);
    if (!sy || !sm || !sd || !ey || !em || !ed) {
        return `${start} - ${end}`;
    }

    const startFmt = new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(sy, sm - 1, sd)));

    const endFmt = new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(ey, em - 1, ed)));

    return `${startFmt} - ${endFmt}`;
}

function formatCellPrimary(cell: ResolvedDayScheduleItem): string {
    if (cell.is_holiday) {
        return cell.holiday_name ?? 'Hari Libur';
    }

    if (!cell.is_working_day || cell.work_pattern === 'off') {
        return 'Libur';
    }

    if (cell.work_pattern === 'flexi') {
        return `Flexi ${cell.required_daily_minutes ?? 480}m`;
    }

    if (cell.work_pattern === 'shift' && cell.shift_code) {
        return `Shift ${cell.shift_code}`;
    }

    return `${cell.start_time ?? '08:00'}-${cell.end_time ?? '16:30'}${cell.crosses_midnight ? ' +1' : ''}`;
}

function formatCellSecondary(cell: ResolvedDayScheduleItem): string | null {
    if (cell.is_holiday) {
        return 'Hari libur';
    }

    if (!cell.is_working_day || cell.work_pattern === 'off') {
        return cell.override_reason ?? 'Off';
    }

    if (cell.work_pattern === 'shift' && cell.start_time && cell.end_time) {
        return `${cell.start_time}-${cell.end_time}${cell.crosses_midnight ? ' +1' : ''}`;
    }

    if (
        cell.work_pattern === 'flexi' &&
        cell.earliest_check_in &&
        cell.latest_check_in
    ) {
        return `${cell.earliest_check_in}-${cell.latest_check_in}`;
    }

    return cell.override_reason ?? null;
}

export default function RosterWeeklyMatrixPage({
    scope,
    scopeLabel,
    canAssign,
    weekStart,
    weekEnd,
    previousWeekStart,
    nextWeekStart,
    days,
    rows,
    summary,
    unitOptions,
    templateOptions,
    shiftOptions,
    defaultWeeklyDays,
    filters,
}: Props) {
    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const employeeLabel = useTerminology('employee', 'Pegawai');

    const [unitFilter, setUnitFilter] = useState(filters.unit_id || 'all');
    const [search, setSearch] = useState(filters.search);
    const [isLoading, setIsLoading] = useState(false);

    const [overrideDialogOpen, setOverrideDialogOpen] = useState(false);
    const [selectedMember, setSelectedMember] =
        useState<RosterMemberInfo | null>(null);
    const [selectedCell, setSelectedCell] =
        useState<ResolvedDayScheduleItem | null>(null);

    const [weeklyDialogOpen, setWeeklyDialogOpen] = useState(false);
    const [weeklyTargetRow, setWeeklyTargetRow] =
        useState<RosterMatrixRow | null>(null);

    const [bulkDialogOpen, setBulkDialogOpen] = useState(false);
    const [copyDialogOpen, setCopyDialogOpen] = useState(false);
    const [importDialogOpen, setImportDialogOpen] = useState(false);
    const [importResult, setImportResult] = useState<RosterImportResult | null>(
        null,
    );

    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const result = flash?.rosterImportResult as
                | RosterImportResult
                | undefined;

            if (!result) {
                return;
            }

            setImportResult(result);
            if (result.errors.length === 0) {
                setImportDialogOpen(false);
            } else {
                setImportDialogOpen(true);
            }
        });
    }, []);

    const hasActiveFilters = filters.unit_id !== 'all' || filters.search !== '';

    const visibleMembers = rows.map((row) => row.member);

    function navigateRoster(
        nextWeek: string,
        nextUnitId: string,
        nextSearch: string,
    ): void {
        const query: Record<string, string> = {};
        if (nextWeek !== '') {
            query.week_start = nextWeek;
        }
        if (nextUnitId !== 'all') {
            query.unit_id = nextUnitId;
        }
        if (nextSearch.trim() !== '') {
            query.search = nextSearch.trim();
        }

        router.get(
            rosterIndexRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsLoading(true),
                onFinish: () => setIsLoading(false),
            },
        );
    }

    function handleGoToCurrentWeek(): void {
        navigateRoster('', unitFilter, search);
    }

    function handleResetFilters(): void {
        setUnitFilter('all');
        setSearch('');
        navigateRoster(weekStart, 'all', '');
    }

    function openCellDialog(
        member: RosterMemberInfo,
        cell: ResolvedDayScheduleItem,
    ): void {
        if (!canAssign) {
            return;
        }

        setSelectedMember(member);
        setSelectedCell(cell);
        setOverrideDialogOpen(true);
    }

    function openWeeklyDialog(row: RosterMatrixRow): void {
        if (!canAssign) {
            return;
        }

        setWeeklyTargetRow(row);
        setWeeklyDialogOpen(true);
    }

    const exportQuery: Record<string, string> = {
        week_start: weekStart,
    };
    if (filters.unit_id !== 'all') {
        exportQuery.unit_id = filters.unit_id;
    }
    if (filters.search !== '') {
        exportQuery.search = filters.search;
    }

    return (
        <>
            <Head title="Roster Mingguan" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b border-border pb-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                                Roster Mingguan
                            </h1>
                            <Badge variant="outline" className="font-normal">
                                {scopeLabel}
                            </Badge>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Kelola jadwal mingguan dan roster tanggal harian{' '}
                            {employeeLabel.toLowerCase()} untuk periode{' '}
                            <span className="font-medium text-foreground tabular-nums">
                                {formatWeekRangeLabel(weekStart, weekEnd)}
                            </span>
                            .
                        </p>
                    </div>

                    <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-nowrap lg:justify-end">
                        {canAssign ? (
                            <>
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() => setBulkDialogOpen(true)}
                                    disabled={visibleMembers.length === 0}
                                    className="min-h-11 whitespace-nowrap sm:min-h-9"
                                >
                                    <Users
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Bulk Assign
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setCopyDialogOpen(true)}
                                    className="min-h-11 whitespace-nowrap sm:min-h-9"
                                >
                                    <Copy
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Salin Minggu Lalu
                                </Button>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className="min-h-11 whitespace-nowrap sm:min-h-9"
                                        >
                                            <FileSpreadsheet
                                                className="mr-1.5 size-4"
                                                aria-hidden="true"
                                            />
                                            Impor / Ekspor
                                            <ChevronDown
                                                className="ml-1.5 size-3.5 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem
                                            onSelect={() => {
                                                setImportResult(null);
                                                setImportDialogOpen(true);
                                            }}
                                        >
                                            <Upload
                                                className="mr-2 size-4"
                                                aria-hidden="true"
                                            />
                                            Impor Roster CSV
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild>
                                            <a
                                                href={exportRosterCsvRoute.url({
                                                    query: exportQuery,
                                                })}
                                            >
                                                <Download
                                                    className="mr-2 size-4"
                                                    aria-hidden="true"
                                                />
                                                Ekspor CSV Minggu Ini
                                            </a>
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem asChild>
                                            <a
                                                href={exportRosterCsvRoute.url({
                                                    query: {
                                                        template: 1,
                                                        week_start: weekStart,
                                                    },
                                                })}
                                            >
                                                <FileSpreadsheet
                                                    className="mr-2 size-4"
                                                    aria-hidden="true"
                                                />
                                                Unduh Template CSV
                                            </a>
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </>
                        ) : (
                            <Button
                                asChild
                                variant="outline"
                                size="sm"
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                <a
                                    href={exportRosterCsvRoute.url({
                                        query: exportQuery,
                                    })}
                                >
                                    <Download
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Ekspor CSV
                                </a>
                            </Button>
                        )}
                    </div>
                </header>

                <section
                    aria-label="Ringkasan Matriks Mingguan"
                    className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                >
                    <div className="rounded-lg border border-border bg-card px-4 py-3">
                        <p className="text-xs text-muted-foreground">
                            {employeeLabel} Terlihat
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.total_members}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3">
                        <p className="text-xs text-muted-foreground">
                            Jadwal Kerja Aktif
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.working_cells_count}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3">
                        <p className="text-xs text-muted-foreground">
                            Roster Override
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.override_cells_count}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3">
                        <p className="text-xs text-muted-foreground">
                            Hari Libur / Off
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.holiday_cells_count +
                                summary.off_cells_count}
                        </p>
                    </div>
                </section>

                <section
                    aria-label="Navigasi Minggu dan Filter"
                    className="flex flex-col gap-3 rounded-lg border border-border bg-card p-4"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-1.5">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={isLoading}
                                onClick={() =>
                                    navigateRoster(
                                        previousWeekStart,
                                        unitFilter,
                                        search,
                                    )
                                }
                                className="min-h-11 sm:min-h-9"
                            >
                                <ChevronLeft
                                    className="mr-1 size-4"
                                    aria-hidden="true"
                                />
                                Minggu Sebelumnya
                            </Button>

                            <div className="flex items-center">
                                <Label
                                    htmlFor="roster-week-picker"
                                    className="sr-only"
                                >
                                    Pilih tanggal minggu
                                </Label>
                                <Input
                                    id="roster-week-picker"
                                    type="date"
                                    value={weekStart}
                                    disabled={isLoading}
                                    onChange={(event) => {
                                        if (event.target.value) {
                                            navigateRoster(
                                                event.target.value,
                                                unitFilter,
                                                search,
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
                                onClick={handleGoToCurrentWeek}
                                className="min-h-11 sm:min-h-9"
                            >
                                Minggu Ini
                            </Button>

                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={isLoading}
                                onClick={() =>
                                    navigateRoster(
                                        nextWeekStart,
                                        unitFilter,
                                        search,
                                    )
                                }
                                className="min-h-11 sm:min-h-9"
                            >
                                Minggu Berikutnya
                                <ChevronRight
                                    className="ml-1 size-4"
                                    aria-hidden="true"
                                />
                            </Button>
                        </div>

                        {isLoading ? (
                            <span className="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                                <Spinner className="size-3.5" />
                                Memuat roster...
                            </span>
                        ) : null}
                    </div>

                    <form
                        className="flex flex-col gap-3 border-t border-border pt-3 sm:flex-row sm:items-end"
                        onSubmit={(event) => {
                            event.preventDefault();
                            navigateRoster(weekStart, unitFilter, search);
                        }}
                    >
                        <div className="flex-1 space-y-1">
                            <Label
                                htmlFor="roster-search"
                                className="text-xs text-muted-foreground"
                            >
                                Cari {employeeLabel}
                            </Label>
                            <div className="relative">
                                <Search
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <Input
                                    id="roster-search"
                                    type="search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder="Nama, NIP, atau jabatan..."
                                    className="min-h-11 pl-9 sm:min-h-9"
                                />
                            </div>
                        </div>

                        <div className="w-full min-w-0 space-y-1 sm:w-64">
                            <Label
                                htmlFor="roster-unit-filter"
                                className="text-xs text-muted-foreground"
                            >
                                {unitLabel}
                            </Label>
                            <Select
                                value={unitFilter}
                                onValueChange={(value) => {
                                    setUnitFilter(value);
                                    navigateRoster(weekStart, value, search);
                                }}
                            >
                                <SelectTrigger
                                    id="roster-unit-filter"
                                    className="min-h-11 w-full sm:min-h-9"
                                >
                                    <SelectValue placeholder="Semua Unit" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua {unitLabel} dalam Cakupan
                                    </SelectItem>
                                    {unitOptions.map((unit) => (
                                        <SelectItem
                                            key={unit.id}
                                            value={String(unit.id)}
                                        >
                                            {' '.repeat(unit.depth)}
                                            {unit.depth > 0 ? '└ ' : ''}
                                            {unit.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="flex shrink-0 items-center gap-2">
                            <Button
                                type="submit"
                                variant="secondary"
                                disabled={isLoading}
                                className="min-h-11 sm:min-h-9"
                            >
                                Terapkan
                            </Button>
                            {hasActiveFilters ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={handleResetFilters}
                                    disabled={isLoading}
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <X
                                        className="mr-1 size-4"
                                        aria-hidden="true"
                                    />
                                    Reset
                                </Button>
                            ) : null}
                        </div>
                    </form>

                    <div
                        aria-label="Legenda Sumber Jadwal"
                        className="flex flex-wrap items-center gap-2 border-t border-border pt-3 text-[11px] text-muted-foreground"
                    >
                        <span className="font-medium text-foreground">
                            Sumber jadwal:
                        </span>
                        {(
                            [
                                'override',
                                'holiday',
                                'member_schedule',
                                'unit_schedule',
                                'default_schedule',
                            ] as ScheduleSource[]
                        ).map((sourceKey) => (
                            <span
                                key={sourceKey}
                                className={`inline-flex items-center rounded border px-1.5 py-0.5 ${SOURCE_META[sourceKey].badgeClass}`}
                            >
                                {SOURCE_META[sourceKey].label}
                            </span>
                        ))}
                        {canAssign ? (
                            <span className="ml-auto text-muted-foreground">
                                Klik sel hari untuk mengatur roster tanggal.
                            </span>
                        ) : null}
                    </div>
                </section>

                {rows.length === 0 ? (
                    <section className="rounded-lg border border-dashed border-border bg-card px-6 py-12 text-center">
                        <h2 className="text-base font-semibold text-foreground">
                            {scope === 'none'
                                ? 'Tidak ada unit kerja dalam cakupan Anda'
                                : hasActiveFilters
                                  ? `Tidak ada ${employeeLabel.toLowerCase()} yang cocok dengan filter`
                                  : `Belum ada ${employeeLabel.toLowerCase()} aktif dalam cakupan`}
                        </h2>
                        <p className="mx-auto mt-1.5 max-w-md text-sm text-muted-foreground">
                            {scope === 'none'
                                ? 'Akun Anda belum dipetakan sebagai pimpinan unit atau penerima delegasi aktif.'
                                : hasActiveFilters
                                  ? 'Ubah kata kunci pencarian atau pilih unit kerja lain untuk menampilkan daftar roster.'
                                  : `Tambahkan data ${employeeLabel.toLowerCase()} aktif terlebih dahulu pada menu Organisasi.`}
                        </p>
                        {hasActiveFilters ? (
                            <div className="mt-4">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={handleResetFilters}
                                    className="min-h-11 sm:min-h-9"
                                >
                                    Reset Filter
                                </Button>
                            </div>
                        ) : null}
                    </section>
                ) : (
                    <>
                        <section
                            aria-label="Matriks Roster Mingguan Desktop"
                            className="hidden overflow-hidden rounded-lg border border-border bg-card md:block"
                        >
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[920px] border-collapse text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-border bg-muted/30 text-muted-foreground">
                                            <th className="sticky left-0 z-20 min-w-[230px] border-r border-border bg-muted/95 px-4 py-3 font-medium backdrop-blur-xs">
                                                {employeeLabel}
                                            </th>
                                            {days.map((day) => (
                                                <th
                                                    key={day.date}
                                                    className={`min-w-[118px] px-2.5 py-2.5 text-center font-medium tabular-nums ${
                                                        day.is_today
                                                            ? 'bg-primary/10 text-foreground'
                                                            : day.is_weekend
                                                              ? 'bg-muted/50 text-muted-foreground'
                                                              : ''
                                                    }`}
                                                >
                                                    <div className="font-semibold">
                                                        {day.short_label}
                                                    </div>
                                                    <div className="text-[11px] font-normal text-muted-foreground">
                                                        {formatDayColumnDate(
                                                            day.date,
                                                        )}
                                                    </div>
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>

                                    <tbody className="divide-y divide-border">
                                        {rows.map((row) => (
                                            <tr
                                                key={row.member.id}
                                                className="group"
                                            >
                                                <td className="sticky left-0 z-10 border-r border-border bg-card px-4 py-3 align-top">
                                                    <div className="space-y-1">
                                                        <div className="font-semibold text-foreground">
                                                            {row.member.name}
                                                        </div>
                                                        <div className="flex flex-wrap items-center gap-x-2 text-[11px] text-muted-foreground tabular-nums">
                                                            {row.member.nip ? (
                                                                <span>
                                                                    {
                                                                        row
                                                                            .member
                                                                            .nip
                                                                    }
                                                                </span>
                                                            ) : null}
                                                            {row.member
                                                                .unit_name ? (
                                                                <span>
                                                                    {
                                                                        row
                                                                            .member
                                                                            .unit_name
                                                                    }
                                                                </span>
                                                            ) : null}
                                                        </div>
                                                        {row.current_member_schedule ? (
                                                            <div className="text-[11px] text-muted-foreground">
                                                                Jadwal:{' '}
                                                                <span className="font-medium text-foreground">
                                                                    {row
                                                                        .current_member_schedule
                                                                        .work_schedule_name ??
                                                                        'Kustom 7 Hari'}
                                                                </span>
                                                            </div>
                                                        ) : null}
                                                        {canAssign ? (
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="sm"
                                                                onClick={() =>
                                                                    openWeeklyDialog(
                                                                        row,
                                                                    )
                                                                }
                                                                className="mt-1 h-7 px-2 text-[11px] text-muted-foreground hover:text-foreground"
                                                            >
                                                                <CalendarClock
                                                                    className="mr-1 size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                                Atur Jadwal
                                                                Mingguan
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                </td>

                                                {days.map((day) => {
                                                    const cell =
                                                        row.days[day.date];
                                                    if (!cell) {
                                                        return (
                                                            <td
                                                                key={day.date}
                                                                className="p-1.5 text-center text-muted-foreground"
                                                            >
                                                                -
                                                            </td>
                                                        );
                                                    }

                                                    const meta =
                                                        SOURCE_META[
                                                            cell.source
                                                        ] ??
                                                        SOURCE_META.policy_fallback;
                                                    const primaryText =
                                                        formatCellPrimary(cell);
                                                    const secondaryText =
                                                        formatCellSecondary(
                                                            cell,
                                                        );

                                                    return (
                                                        <td
                                                            key={day.date}
                                                            className="p-1.5 align-top"
                                                        >
                                                            {canAssign ? (
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        openCellDialog(
                                                                            row.member,
                                                                            cell,
                                                                        )
                                                                    }
                                                                    aria-label={`Atur roster ${row.member.name} tanggal ${day.date}`}
                                                                    className={`flex min-h-[70px] w-full flex-col justify-between rounded-md border p-2 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none ${meta.cellClass}`}
                                                                >
                                                                    <div className="space-y-0.5">
                                                                        <p className="truncate font-semibold text-foreground tabular-nums">
                                                                            {
                                                                                primaryText
                                                                            }
                                                                        </p>
                                                                        {secondaryText ? (
                                                                            <p className="truncate text-[10px] text-muted-foreground tabular-nums">
                                                                                {
                                                                                    secondaryText
                                                                                }
                                                                            </p>
                                                                        ) : null}
                                                                    </div>
                                                                    <span
                                                                        className={`mt-1.5 inline-flex w-fit rounded border px-1 py-0 text-[10px] ${meta.badgeClass}`}
                                                                    >
                                                                        {
                                                                            meta.label
                                                                        }
                                                                    </span>
                                                                </button>
                                                            ) : (
                                                                <div
                                                                    className={`flex min-h-[70px] w-full flex-col justify-between rounded-md border p-2 text-left ${meta.cellClass}`}
                                                                >
                                                                    <div className="space-y-0.5">
                                                                        <p className="truncate font-semibold text-foreground tabular-nums">
                                                                            {
                                                                                primaryText
                                                                            }
                                                                        </p>
                                                                        {secondaryText ? (
                                                                            <p className="truncate text-[10px] text-muted-foreground tabular-nums">
                                                                                {
                                                                                    secondaryText
                                                                                }
                                                                            </p>
                                                                        ) : null}
                                                                    </div>
                                                                    <span
                                                                        className={`mt-1.5 inline-flex w-fit rounded border px-1 py-0 text-[10px] ${meta.badgeClass}`}
                                                                    >
                                                                        {
                                                                            meta.label
                                                                        }
                                                                    </span>
                                                                </div>
                                                            )}
                                                        </td>
                                                    );
                                                })}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </section>

                        <section
                            aria-label="Matriks Roster Mingguan Mobile"
                            className="space-y-3 md:hidden"
                        >
                            {rows.map((row) => (
                                <article
                                    key={row.member.id}
                                    className="rounded-lg border border-border bg-card p-4"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <h2 className="truncate text-sm font-semibold text-foreground">
                                                {row.member.name}
                                            </h2>
                                            <p className="text-xs text-muted-foreground tabular-nums">
                                                {row.member.nip
                                                    ? `${row.member.nip} · `
                                                    : ''}
                                                {row.member.unit_name ?? '-'}
                                            </p>
                                        </div>
                                        {canAssign ? (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    openWeeklyDialog(row)
                                                }
                                                className="min-h-11 shrink-0 text-xs"
                                            >
                                                <CalendarClock
                                                    className="mr-1 size-3.5"
                                                    aria-hidden="true"
                                                />
                                                Mingguan
                                            </Button>
                                        ) : null}
                                    </div>

                                    <div className="mt-3 grid grid-cols-2 gap-2">
                                        {days.map((day) => {
                                            const cell = row.days[day.date];
                                            if (!cell) {
                                                return null;
                                            }

                                            const meta =
                                                SOURCE_META[cell.source] ??
                                                SOURCE_META.policy_fallback;

                                            return (
                                                <button
                                                    key={day.date}
                                                    type="button"
                                                    disabled={!canAssign}
                                                    onClick={() =>
                                                        openCellDialog(
                                                            row.member,
                                                            cell,
                                                        )
                                                    }
                                                    className={`flex min-h-11 flex-col justify-between rounded-md border px-2.5 py-2 text-left text-xs tabular-nums ${meta.cellClass}`}
                                                >
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="font-semibold text-foreground">
                                                            {day.short_label}{' '}
                                                            {formatDayColumnDate(
                                                                day.date,
                                                            )}
                                                        </span>
                                                        <span
                                                            className={`rounded border px-1 text-[10px] ${meta.badgeClass}`}
                                                        >
                                                            {meta.label}
                                                        </span>
                                                    </div>
                                                    <span className="mt-1 truncate font-medium text-foreground">
                                                        {formatCellPrimary(
                                                            cell,
                                                        )}
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                </article>
                            ))}
                        </section>
                    </>
                )}
            </div>

            <RosterOverrideDialog
                open={overrideDialogOpen}
                onOpenChange={setOverrideDialogOpen}
                member={selectedMember}
                cell={selectedCell}
                weekStart={weekStart}
                shiftOptions={shiftOptions}
            />

            <MemberWeeklyScheduleDialog
                open={weeklyDialogOpen}
                onOpenChange={setWeeklyDialogOpen}
                member={weeklyTargetRow?.member ?? null}
                currentSchedule={
                    weeklyTargetRow?.current_member_schedule ?? null
                }
                weekStart={weekStart}
                templateOptions={templateOptions}
                defaultWeeklyDays={defaultWeeklyDays}
            />

            <RosterBulkAssignDialog
                open={bulkDialogOpen}
                onOpenChange={setBulkDialogOpen}
                members={visibleMembers}
                weekStart={weekStart}
                weekEnd={weekEnd}
                templateOptions={templateOptions}
                shiftOptions={shiftOptions}
            />

            <RosterCopyPreviousWeekDialog
                open={copyDialogOpen}
                onOpenChange={setCopyDialogOpen}
                previousWeekStart={previousWeekStart}
                weekStart={weekStart}
                activeUnitId={filters.unit_id}
            />

            <RosterImportCsvDialog
                open={importDialogOpen}
                onOpenChange={setImportDialogOpen}
                weekStart={weekStart}
                importResult={importResult}
                onClearImportResult={() => setImportResult(null)}
            />
        </>
    );
}
