import { Head, router, useForm } from '@inertiajs/react';
import {
    BarChart2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Columns3,
    Download,
    FileSpreadsheet,
    Pencil,
    Plus,
    RotateCcw,
    Search,
    ShieldAlert,
} from 'lucide-react';
import { useState } from 'react';
import {
    FRAUD_REVIEW_STATUS_META,
    FRAUD_RISK_LEVEL_META,
    FraudAssessmentDialog,
} from '@/components/attendance/fraud-assessment-dialog';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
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
import { usePermission } from '@/hooks/use-permission';
import { override as overrideAttendanceRoute } from '@/routes/tenant/attendance';
import {
    exportMethod as exportReportRoute,
    index as reportsIndexRoute,
} from '@/routes/tenant/attendance/reports';
import type {
    AttendanceReportColumnOption,
    AttendanceReportMemberOption,
    AttendanceReportPagination,
    AttendanceReportRecord,
    AttendanceReportSummary,
    AttendanceReportUnitOption,
    AttendanceStatus,
    AttendanceUnitBreakdownItem,
    PolicyOptionItem,
} from '@/types';

type Props = {
    records: AttendanceReportRecord[];
    pagination: AttendanceReportPagination;
    summary: AttendanceReportSummary;
    unitBreakdown: AttendanceUnitBreakdownItem[];
    unitOptions: AttendanceReportUnitOption[];
    memberOptions: AttendanceReportMemberOption[];
    statusOptions: PolicyOptionItem[];
    methodOptions: PolicyOptionItem[];
    availableColumns: AttendanceReportColumnOption[];
    selectedColumns: string[];
    filters: {
        date_from: string;
        date_to: string;
        unit_id: string;
        member_id: string;
        status: string;
        method: string;
        search: string;
    };
};

const STATUS_BADGE_MAP: Record<AttendanceStatus, string> = {
    present:
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    late: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
    early_leave:
        'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300',
    absent: 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    leave: 'border-violet-200 bg-violet-50 text-violet-800 dark:border-violet-800 dark:bg-violet-950/60 dark:text-violet-300',
    holiday: 'border-border bg-muted text-muted-foreground',
};

function renderCellValue(
    record: AttendanceReportRecord,
    columnKey: string,
    onInspectFraud: (record: AttendanceReportRecord) => void,
): React.ReactNode {
    switch (columnKey) {
        case 'attendance_date':
            return (
                <span className="tabular-nums">{record.attendance_date}</span>
            );
        case 'member_name':
            return <span className="font-medium">{record.member_name}</span>;
        case 'member_nip':
            return (
                <span className="tabular-nums">{record.member_nip ?? '-'}</span>
            );
        case 'unit_name':
            return record.unit_name;
        case 'policy_name':
            return record.policy_name;
        case 'status':
            return (
                <div className="inline-flex items-center gap-1.5">
                    <Badge
                        variant="outline"
                        className={STATUS_BADGE_MAP[record.status]}
                    >
                        {record.status_label}
                    </Badge>
                    {record.is_overridden && (
                        <Badge
                            variant="secondary"
                            title={
                                record.override_reason ?? 'Dikoreksi oleh admin'
                            }
                            className="text-[10px]"
                        >
                            Koreksi
                        </Badge>
                    )}
                </div>
            );
        case 'check_in_at':
            return (
                <span className="tabular-nums">
                    {record.check_in_at ?? '-'}
                </span>
            );
        case 'check_out_at':
            return (
                <span className="tabular-nums">
                    {record.check_out_at ?? '-'}
                </span>
            );
        case 'check_in_method':
            return record.check_in_method_label;
        case 'late_minutes':
            return (
                <span className="tabular-nums">
                    {record.late_minutes} menit
                </span>
            );
        case 'early_leave_minutes':
            return (
                <span className="tabular-nums">
                    {record.early_leave_minutes} menit
                </span>
            );
        case 'worked_minutes':
            return (
                <span className="tabular-nums">
                    {record.worked_minutes} menit
                </span>
            );
        case 'overtime_minutes':
            return (
                <span className="tabular-nums">
                    {record.overtime_minutes ?? 0} menit
                </span>
            );
        case 'fraud_score': {
            const assessment = record.fraud_assessment;
            if (assessment) {
                const riskMeta = FRAUD_RISK_LEVEL_META[assessment.risk_level];
                const reviewMeta =
                    FRAUD_REVIEW_STATUS_META[assessment.review_status];

                return (
                    <button
                        type="button"
                        onClick={() => onInspectFraud(record)}
                        aria-label={`Lihat rincian skor risiko ${record.member_name} (${record.attendance_date})`}
                        className="inline-flex cursor-pointer items-center gap-1.5 rounded-md text-left transition-opacity hover:opacity-85 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <Badge
                            variant="outline"
                            className={`tabular-nums ${riskMeta.className}`}
                        >
                            {assessment.risk_score.toFixed(1)} ·{' '}
                            {riskMeta.label}
                        </Badge>
                        {assessment.review_status !== 'pending' && (
                            <Badge
                                variant="outline"
                                className={`text-[10px] ${reviewMeta.className}`}
                            >
                                {reviewMeta.shortLabel}
                            </Badge>
                        )}
                    </button>
                );
            }

            if (record.fraud_score !== null) {
                return (
                    <Badge variant="outline" className="tabular-nums">
                        {record.fraud_score.toFixed(1)}
                    </Badge>
                );
            }

            return <span className="text-muted-foreground">-</span>;
        }
        case 'is_offline_sync':
            return record.is_offline_sync ? 'Ya' : 'Tidak';
        case 'notes':
            return record.notes ?? '-';
        default:
            return '-';
    }
}

type OverrideFormState = {
    attendance_id: number | null;
    member_id: string;
    attendance_date: string;
    status: AttendanceStatus;
    check_in_time: string;
    check_out_time: string;
    clear_check_in: boolean;
    clear_check_out: boolean;
    notes: string;
    reason: string;
};

function todayDateInput(): string {
    return new Date().toISOString().slice(0, 10);
}

export default function AttendanceReportsIndex({
    records,
    pagination,
    summary,
    unitBreakdown,
    unitOptions,
    memberOptions,
    statusOptions,
    methodOptions,
    availableColumns,
    selectedColumns: initialSelectedColumns,
    filters,
}: Props) {
    const { can } = usePermission();
    const canExport = can('attendance_reports.export');
    const canOverride = can('attendance.override');

    const [dateFrom, setDateFrom] = useState(filters.date_from);
    const [dateTo, setDateTo] = useState(filters.date_to);
    const [search, setSearch] = useState(filters.search);
    const [selectedColumns, setSelectedColumns] = useState<string[]>(
        initialSelectedColumns,
    );
    const [showColumnsPanel, setShowColumnsPanel] = useState(false);

    const [overrideDialogOpen, setOverrideDialogOpen] = useState(false);
    const [overridingRecord, setOverridingRecord] =
        useState<AttendanceReportRecord | null>(null);
    const [fraudDialogOpen, setFraudDialogOpen] = useState(false);
    const [inspectingFraudRecordId, setInspectingFraudRecordId] = useState<
        number | null
    >(null);
    const inspectingFraudRecord =
        inspectingFraudRecordId !== null
            ? (records.find((item) => item.id === inspectingFraudRecordId) ??
              null)
            : null;

    function openFraudInspectionDialog(record: AttendanceReportRecord) {
        if (!record.fraud_assessment) {
            return;
        }
        setInspectingFraudRecordId(record.id);
        setFraudDialogOpen(true);
    }
    const overrideForm = useForm<OverrideFormState>({
        attendance_id: null,
        member_id: memberOptions[0] ? String(memberOptions[0].id) : '',
        attendance_date: todayDateInput(),
        status: 'present',
        check_in_time: '',
        check_out_time: '',
        clear_check_in: false,
        clear_check_out: false,
        notes: '',
        reason: '',
    });

    function openRecordOverrideDialog(record: AttendanceReportRecord) {
        setOverridingRecord(record);
        overrideForm.clearErrors();
        overrideForm.setData({
            attendance_id: record.id,
            member_id: String(record.member_id),
            attendance_date: record.attendance_date,
            status: record.status,
            check_in_time: record.check_in_at
                ? record.check_in_at.slice(0, 5)
                : '',
            check_out_time: record.check_out_at
                ? record.check_out_at.slice(0, 5)
                : '',
            clear_check_in: false,
            clear_check_out: false,
            notes: record.notes ?? '',
            reason: '',
        });
        setOverrideDialogOpen(true);
    }

    function openManualOverrideDialog() {
        setOverridingRecord(null);
        overrideForm.clearErrors();
        overrideForm.setData({
            attendance_id: null,
            member_id: memberOptions[0] ? String(memberOptions[0].id) : '',
            attendance_date: todayDateInput(),
            status: 'present',
            check_in_time: '08:00',
            check_out_time: '17:00',
            clear_check_in: false,
            clear_check_out: false,
            notes: '',
            reason: '',
        });
        setOverrideDialogOpen(true);
    }

    function submitOverrideForm(event: React.FormEvent) {
        event.preventDefault();

        overrideForm.transform((data) => ({
            attendance_id: data.attendance_id,
            member_id:
                data.attendance_id !== null
                    ? undefined
                    : data.member_id !== ''
                      ? Number(data.member_id)
                      : undefined,
            attendance_date:
                data.attendance_id !== null ? undefined : data.attendance_date,
            status: data.status,
            check_in_time: data.clear_check_in
                ? null
                : data.check_in_time.trim() !== ''
                  ? data.check_in_time
                  : null,
            check_out_time: data.clear_check_out
                ? null
                : data.check_out_time.trim() !== ''
                  ? data.check_out_time
                  : null,
            clear_check_in: data.clear_check_in,
            clear_check_out: data.clear_check_out,
            notes: data.notes.trim() !== '' ? data.notes.trim() : null,
            reason: data.reason.trim(),
        }));

        overrideForm.post(overrideAttendanceRoute.url(), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setOverrideDialogOpen(false),
        });
    }

    const hasActiveFilters =
        filters.date_from !== '' ||
        filters.date_to !== '' ||
        filters.unit_id !== '' ||
        filters.member_id !== '' ||
        filters.status !== 'all' ||
        filters.method !== 'all' ||
        filters.search !== '';

    const buildQuery = (overrides: {
        date_from?: string;
        date_to?: string;
        unit_id?: string;
        member_id?: string;
        status?: string;
        method?: string;
        search?: string;
        page?: number;
        columns?: string[];
        format?: 'csv' | 'pdf';
    }) => {
        const nextStatus = overrides.status ?? filters.status;
        const nextMethod = overrides.method ?? filters.method;
        const nextUnitId = overrides.unit_id ?? filters.unit_id;
        const nextMemberId = overrides.member_id ?? filters.member_id;

        return {
            date_from: (overrides.date_from ?? dateFrom) || undefined,
            date_to: (overrides.date_to ?? dateTo) || undefined,
            unit_id:
                nextUnitId && nextUnitId !== 'all' ? nextUnitId : undefined,
            member_id:
                nextMemberId && nextMemberId !== 'all'
                    ? nextMemberId
                    : undefined,
            status: nextStatus !== 'all' ? nextStatus : undefined,
            method: nextMethod !== 'all' ? nextMethod : undefined,
            search: (overrides.search ?? search) || undefined,
            columns: overrides.columns ?? selectedColumns,
            format: overrides.format,
            page:
                overrides.page && overrides.page > 1
                    ? overrides.page
                    : undefined,
        };
    };

    const navigateFilters = (overrides: {
        date_from?: string;
        date_to?: string;
        unit_id?: string;
        member_id?: string;
        status?: string;
        method?: string;
        search?: string;
        page?: number;
        columns?: string[];
    }) => {
        router.get(
            reportsIndexRoute.url({
                query: buildQuery(overrides),
            }),
            {},
            {
                preserveState: true,
                replace: true,
            },
        );
    };

    const toggleColumn = (key: string) => {
        setSelectedColumns((prev) => {
            if (prev.includes(key)) {
                if (prev.length === 1) {
                    return prev;
                }
                return prev.filter((item) => item !== key);
            }
            return availableColumns
                .map((col) => col.key)
                .filter((colKey) => prev.includes(colKey) || colKey === key);
        });
    };

    const resetFilters = () => {
        setDateFrom('');
        setDateTo('');
        setSearch('');
        router.get(reportsIndexRoute.url(), {}, { replace: true });
    };

    const columnLabels = Object.fromEntries(
        availableColumns.map((col) => [col.key, col.label]),
    );

    const csvExportUrl = exportReportRoute.url({
        query: buildQuery({ format: 'csv', page: undefined }),
    });
    const pdfExportUrl = exportReportRoute.url({
        query: buildQuery({ format: 'pdf', page: undefined }),
    });

    return (
        <>
            <Head title="Laporan Kehadiran Kustom" />

            <div className="space-y-6 p-4 md:p-6">
                <header className="flex flex-col gap-4 border-b border-border pb-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <div className="flex items-center gap-2">
                            <BarChart2
                                className="size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="text-2xl font-semibold tracking-tight">
                                Laporan Kehadiran Kustom
                            </h1>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Agregasi presensi pegawai per unit kerja dengan
                            pemilihan kolom dinamis serta ekspor CSV dan PDF.
                        </p>
                    </div>

                    <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-nowrap lg:justify-end">
                        {canOverride && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={openManualOverrideDialog}
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                <Plus className="size-4" aria-hidden="true" />
                                Koreksi Manual
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setShowColumnsPanel((prev) => !prev)}
                            className="min-h-11 whitespace-nowrap sm:min-h-9"
                        >
                            <Columns3 className="size-4" aria-hidden="true" />
                            Kolom ({selectedColumns.length})
                        </Button>

                        {canExport && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        type="button"
                                        size="sm"
                                        className="min-h-11 whitespace-nowrap sm:min-h-9"
                                    >
                                        <Download
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Ekspor
                                        <ChevronDown
                                            className="ml-1.5 size-3.5 opacity-80"
                                            aria-hidden="true"
                                        />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem asChild>
                                        <a href={pdfExportUrl} download>
                                            <Download
                                                className="mr-2 size-4"
                                                aria-hidden="true"
                                            />
                                            Ekspor PDF
                                        </a>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <a href={csvExportUrl} download>
                                            <FileSpreadsheet
                                                className="mr-2 size-4"
                                                aria-hidden="true"
                                            />
                                            Ekspor CSV
                                        </a>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </div>
                </header>

                {showColumnsPanel && (
                    <div className="rounded-lg border bg-card p-4">
                        <div className="mb-3 flex items-center justify-between">
                            <p className="text-xs font-medium">
                                Pilih Kolom yang Ditampilkan &amp; Diekspor
                                (minimal 1 kolom)
                            </p>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => setShowColumnsPanel(false)}
                            >
                                Tutup
                            </Button>
                        </div>
                        <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-5">
                            {availableColumns.map((col) => {
                                const checked = selectedColumns.includes(
                                    col.key,
                                );
                                return (
                                    <label
                                        key={col.key}
                                        className="flex cursor-pointer items-center gap-2 rounded-md border px-2.5 py-2 text-xs hover:bg-muted/30"
                                    >
                                        <Checkbox
                                            checked={checked}
                                            onCheckedChange={() =>
                                                toggleColumn(col.key)
                                            }
                                        />
                                        <span>{col.label}</span>
                                    </label>
                                );
                            })}
                        </div>
                    </div>
                )}

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Total Catatan Presensi
                        </p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {summary.total_records}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Rasio Tepat Waktu
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-300">
                            {summary.on_time_rate}%
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Terlambat ({summary.total_late_minutes} mnt)
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-amber-700 tabular-nums dark:text-amber-300">
                            {summary.late_count}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Izin / Cuti &amp; Alpa
                        </p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {summary.leave_count + summary.absent_count}
                        </p>
                    </div>
                </div>

                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        navigateFilters({ page: 1 });
                    }}
                    className="grid grid-cols-1 gap-3 rounded-lg border bg-card p-3.5 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <div className="space-y-1">
                        <Label htmlFor="report-date-from" className="text-xs">
                            Dari Tanggal
                        </Label>
                        <Input
                            id="report-date-from"
                            type="date"
                            value={dateFrom}
                            onChange={(event) =>
                                setDateFrom(event.target.value)
                            }
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="report-date-to" className="text-xs">
                            Sampai Tanggal
                        </Label>
                        <Input
                            id="report-date-to"
                            type="date"
                            value={dateTo}
                            onChange={(event) => setDateTo(event.target.value)}
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="report-unit" className="text-xs">
                            Unit Kerja
                        </Label>
                        <Select
                            value={filters.unit_id || 'all'}
                            onValueChange={(value) =>
                                navigateFilters({ unit_id: value, page: 1 })
                            }
                        >
                            <SelectTrigger id="report-unit" className="w-full">
                                <SelectValue placeholder="Semua unit" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Semua Unit</SelectItem>
                                {unitOptions.map((unit) => (
                                    <SelectItem
                                        key={unit.id}
                                        value={String(unit.id)}
                                    >
                                        {'\u00A0'.repeat(unit.depth * 3)}
                                        {unit.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="report-member" className="text-xs">
                            Pegawai
                        </Label>
                        <Select
                            value={filters.member_id || 'all'}
                            onValueChange={(value) =>
                                navigateFilters({ member_id: value, page: 1 })
                            }
                        >
                            <SelectTrigger
                                id="report-member"
                                className="w-full"
                            >
                                <SelectValue placeholder="Semua pegawai" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Pegawai
                                </SelectItem>
                                {memberOptions.map((member) => (
                                    <SelectItem
                                        key={member.id}
                                        value={String(member.id)}
                                    >
                                        {member.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="report-status" className="text-xs">
                            Status Kehadiran
                        </Label>
                        <Select
                            value={filters.status}
                            onValueChange={(value) =>
                                navigateFilters({ status: value, page: 1 })
                            }
                        >
                            <SelectTrigger
                                id="report-status"
                                className="w-full"
                            >
                                <SelectValue placeholder="Semua status" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Status
                                </SelectItem>
                                {statusOptions.map((option) => (
                                    <SelectItem
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="report-method" className="text-xs">
                            Metode Presensi
                        </Label>
                        <Select
                            value={filters.method}
                            onValueChange={(value) =>
                                navigateFilters({ method: value, page: 1 })
                            }
                        >
                            <SelectTrigger
                                id="report-method"
                                className="w-full"
                            >
                                <SelectValue placeholder="Semua metode" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Metode
                                </SelectItem>
                                {methodOptions.map((option) => (
                                    <SelectItem
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="space-y-1 lg:col-span-2">
                        <Label htmlFor="report-search" className="text-xs">
                            Cari Pegawai / Catatan
                        </Label>
                        <div className="flex items-center gap-2">
                            <div className="relative flex-1">
                                <Search
                                    className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <Input
                                    id="report-search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder="Nama pegawai, NIP, atau catatan..."
                                    className="pl-8"
                                />
                            </div>
                            <Button type="submit" variant="outline" size="sm">
                                Terapkan
                            </Button>
                            {hasActiveFilters && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    onClick={resetFilters}
                                    aria-label="Reset filter laporan"
                                    title="Reset filter"
                                >
                                    <RotateCcw
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                            )}
                        </div>
                    </div>
                </form>

                {unitBreakdown.length > 0 && (
                    <div className="overflow-hidden rounded-lg border bg-card">
                        <div className="border-b bg-muted/40 px-4 py-2.5 text-xs font-medium">
                            Agregasi Kehadiran per Unit Kerja
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-2.5 font-medium">
                                            Unit Kerja
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Total
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Hadir
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Terlambat
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Izin/Alpa
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Akumulasi Telat
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-medium">
                                            Tepat Waktu
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {unitBreakdown.map((item) => (
                                        <tr
                                            key={
                                                item.unit_id ??
                                                'unassigned-unit'
                                            }
                                        >
                                            <td className="px-4 py-2.5 font-medium">
                                                {item.unit_name}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {item.total}
                                            </td>
                                            <td className="px-4 py-2.5 text-right text-emerald-700 tabular-nums dark:text-emerald-300">
                                                {item.present}
                                            </td>
                                            <td className="px-4 py-2.5 text-right text-amber-700 tabular-nums dark:text-amber-300">
                                                {item.late}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {item.leave_or_absent}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {item.total_late_minutes} menit
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-medium tabular-nums">
                                                {item.on_time_rate}%
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {records.length === 0 ? (
                    <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                        <BarChart2
                            className="size-8 text-muted-foreground/60"
                            aria-hidden="true"
                        />
                        <h2 className="mt-3 text-sm font-medium">
                            {hasActiveFilters
                                ? 'Tidak ada data kehadiran yang sesuai filter'
                                : 'Belum ada data catatan kehadiran'}
                        </h2>
                        <p className="mt-1 max-w-md text-xs text-muted-foreground">
                            Catatan presensi pegawai (`att_attendances`) akan
                            diagregasikan dan dapat diekspor ke CSV maupun PDF
                            di halaman ini.
                        </p>
                        {hasActiveFilters && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="mt-4"
                                onClick={resetFilters}
                            >
                                Reset Filter
                            </Button>
                        )}
                    </div>
                ) : (
                    <>
                        <div className="overflow-x-auto rounded-lg border bg-card">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-muted/40 text-xs text-muted-foreground">
                                    <tr>
                                        {selectedColumns.map((colKey) => (
                                            <th
                                                key={colKey}
                                                className="px-4 py-3 font-medium whitespace-nowrap"
                                            >
                                                {columnLabels[colKey] ?? colKey}
                                            </th>
                                        ))}
                                        {canOverride && (
                                            <th className="px-4 py-3 text-right font-medium whitespace-nowrap">
                                                Aksi
                                            </th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {records.map((record) => (
                                        <tr
                                            key={record.id}
                                            className="hover:bg-muted/20"
                                        >
                                            {selectedColumns.map((colKey) => (
                                                <td
                                                    key={colKey}
                                                    className="px-4 py-3 text-xs whitespace-nowrap"
                                                >
                                                    {renderCellValue(
                                                        record,
                                                        colKey,
                                                        openFraudInspectionDialog,
                                                    )}
                                                </td>
                                            ))}
                                            {canOverride && (
                                                <td className="px-4 py-3 text-right whitespace-nowrap">
                                                    <div className="inline-flex items-center justify-end gap-1.5">
                                                        {record.fraud_assessment && (
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                onClick={() =>
                                                                    openFraudInspectionDialog(
                                                                        record,
                                                                    )
                                                                }
                                                                aria-label={`Tinjau skor risiko ${record.member_name} (${record.attendance_date})`}
                                                            >
                                                                <ShieldAlert
                                                                    className="size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                                Tinjau
                                                            </Button>
                                                        )}
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openRecordOverrideDialog(
                                                                    record,
                                                                )
                                                            }
                                                            aria-label={`Koreksi presensi ${record.member_name} (${record.attendance_date})`}
                                                        >
                                                            <Pencil
                                                                className="size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            Koreksi
                                                        </Button>
                                                    </div>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="flex flex-col items-center justify-between gap-3 rounded-lg border bg-card px-4 py-3 text-xs sm:flex-row">
                            <span className="text-muted-foreground tabular-nums">
                                Menampilkan {pagination.from ?? 0} s.d.{' '}
                                {pagination.to ?? 0} dari {pagination.total}{' '}
                                catatan kehadiran
                            </span>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={pagination.current_page <= 1}
                                    onClick={() =>
                                        navigateFilters({
                                            page: pagination.current_page - 1,
                                        })
                                    }
                                >
                                    <ChevronLeft
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Sebelumnya
                                </Button>
                                <span className="px-2 tabular-nums">
                                    Halaman {pagination.current_page} dari{' '}
                                    {pagination.last_page}
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={
                                        pagination.current_page >=
                                        pagination.last_page
                                    }
                                    onClick={() =>
                                        navigateFilters({
                                            page: pagination.current_page + 1,
                                        })
                                    }
                                >
                                    Berikutnya
                                    <ChevronRight
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                            </div>
                        </div>
                    </>
                )}
            </div>

            <Dialog
                open={overrideDialogOpen}
                onOpenChange={(open) => {
                    if (!overrideForm.processing) {
                        setOverrideDialogOpen(open);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Koreksi Presensi (Override)</DialogTitle>
                        <DialogDescription>
                            {overridingRecord
                                ? `Koreksi manual kehadiran ${overridingRecord.member_name} pada tanggal ${overridingRecord.attendance_date}.`
                                : 'Catat atau perbaiki kehadiran pegawai secara manual dengan alasan teraudit.'}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitOverrideForm} className="space-y-4">
                        {!overridingRecord && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="override-member">
                                        Pegawai
                                    </Label>
                                    <Select
                                        value={overrideForm.data.member_id}
                                        onValueChange={(value) =>
                                            overrideForm.setData(
                                                'member_id',
                                                value,
                                            )
                                        }
                                    >
                                        <SelectTrigger
                                            id="override-member"
                                            className="w-full"
                                        >
                                            <SelectValue placeholder="Pilih pegawai" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {memberOptions.map((member) => (
                                                <SelectItem
                                                    key={member.id}
                                                    value={String(member.id)}
                                                >
                                                    {member.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError
                                        message={overrideForm.errors.member_id}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="override-date">
                                        Tanggal Presensi
                                    </Label>
                                    <Input
                                        id="override-date"
                                        type="date"
                                        value={
                                            overrideForm.data.attendance_date
                                        }
                                        onChange={(event) =>
                                            overrideForm.setData(
                                                'attendance_date',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={
                                            overrideForm.errors.attendance_date
                                        }
                                    />
                                </div>
                            </div>
                        )}

                        <div className="space-y-2">
                            <Label htmlFor="override-status">
                                Status Kehadiran
                            </Label>
                            <Select
                                value={overrideForm.data.status}
                                onValueChange={(value) =>
                                    overrideForm.setData(
                                        'status',
                                        value as AttendanceStatus,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="override-status"
                                    className="w-full"
                                >
                                    <SelectValue placeholder="Pilih status" />
                                </SelectTrigger>
                                <SelectContent>
                                    {statusOptions.map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={overrideForm.errors.status} />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="override-check-in">
                                    Jam Masuk (Opsional)
                                </Label>
                                <Input
                                    id="override-check-in"
                                    type="time"
                                    value={overrideForm.data.check_in_time}
                                    disabled={overrideForm.data.clear_check_in}
                                    onChange={(event) =>
                                        overrideForm.setData(
                                            'check_in_time',
                                            event.target.value,
                                        )
                                    }
                                    className="tabular-nums"
                                />
                                {overridingRecord?.check_in_at && (
                                    <label className="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
                                        <Checkbox
                                            checked={
                                                overrideForm.data.clear_check_in
                                            }
                                            onCheckedChange={(checked) =>
                                                overrideForm.setData(
                                                    'clear_check_in',
                                                    checked === true,
                                                )
                                            }
                                        />
                                        Kosongkan jam masuk
                                    </label>
                                )}
                                <InputError
                                    message={overrideForm.errors.check_in_time}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="override-check-out">
                                    Jam Pulang (Opsional)
                                </Label>
                                <Input
                                    id="override-check-out"
                                    type="time"
                                    value={overrideForm.data.check_out_time}
                                    disabled={overrideForm.data.clear_check_out}
                                    onChange={(event) =>
                                        overrideForm.setData(
                                            'check_out_time',
                                            event.target.value,
                                        )
                                    }
                                    className="tabular-nums"
                                />
                                {overridingRecord?.check_out_at && (
                                    <label className="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
                                        <Checkbox
                                            checked={
                                                overrideForm.data
                                                    .clear_check_out
                                            }
                                            onCheckedChange={(checked) =>
                                                overrideForm.setData(
                                                    'clear_check_out',
                                                    checked === true,
                                                )
                                            }
                                        />
                                        Kosongkan jam pulang
                                    </label>
                                )}
                                <InputError
                                    message={overrideForm.errors.check_out_time}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="override-reason">
                                Alasan Koreksi *
                            </Label>
                            <Input
                                id="override-reason"
                                value={overrideForm.data.reason}
                                onChange={(event) =>
                                    overrideForm.setData(
                                        'reason',
                                        event.target.value,
                                    )
                                }
                                placeholder="Contoh: Kiosk lobi bermasalah saat jam masuk pagi"
                                minLength={5}
                                maxLength={500}
                                required
                                autoFocus
                            />
                            <InputError message={overrideForm.errors.reason} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="override-notes">
                                Catatan Kehadiran (Opsional)
                            </Label>
                            <Input
                                id="override-notes"
                                value={overrideForm.data.notes}
                                onChange={(event) =>
                                    overrideForm.setData(
                                        'notes',
                                        event.target.value,
                                    )
                                }
                                placeholder="Catatan tambahan untuk riwayat pegawai"
                                maxLength={500}
                            />
                            <InputError message={overrideForm.errors.notes} />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setOverrideDialogOpen(false)}
                                disabled={overrideForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={overrideForm.processing}
                            >
                                {overrideForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                Simpan Koreksi
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <FraudAssessmentDialog
                record={inspectingFraudRecord}
                open={fraudDialogOpen && inspectingFraudRecord !== null}
                onOpenChange={(nextOpen) => {
                    setFraudDialogOpen(nextOpen);
                    if (!nextOpen) {
                        setInspectingFraudRecordId(null);
                    }
                }}
                canReview={canOverride}
            />
        </>
    );
}
