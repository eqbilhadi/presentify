import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Calendar,
    Pencil,
    Plus,
    Repeat,
    Search,
    Trash2,
    X,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { useTerminology } from '@/hooks/use-terminology';
import {
    destroy as destroyHolidayRoute,
    index as holidaysIndexRoute,
    store as storeHolidayRoute,
    update as updateHolidayRoute,
} from '@/routes/tenant/holidays';
import type {
    HolidayItem,
    HolidaySummary,
    HolidayType,
    MemberUnitOption,
} from '@/types';

type Props = {
    holidays: HolidayItem[];
    summary: HolidaySummary;
    yearOptions: number[];
    unitOptions: MemberUnitOption[];
    filters: {
        year: number;
        type: string;
        unit_id: string;
        search: string;
    };
};

type HolidayFormState = {
    name: string;
    holiday_date: string;
    holiday_type: HolidayType;
    is_recurring: boolean;
    unit_id: string;
    notes: string;
};

const HOLIDAY_TYPE_LABELS: Record<HolidayType, string> = {
    national: 'Libur Nasional',
    joint_leave: 'Cuti Bersama',
    company: 'Libur Instansi',
};

function getTypeBadgeClass(type: HolidayType): string {
    switch (type) {
        case 'national':
            return 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
        case 'joint_leave':
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'company':
            return 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300';
    }
}

function formatDateParts(dateString: string): {
    formatted: string;
    weekday: string;
} {
    const [year, month, day] = dateString.split('-').map(Number);
    if (!year || !month || !day) {
        return { formatted: dateString, weekday: '-' };
    }

    const utcDate = new Date(Date.UTC(year, month - 1, day));

    return {
        formatted: new Intl.DateTimeFormat('id-ID', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            timeZone: 'UTC',
        }).format(utcDate),
        weekday: new Intl.DateTimeFormat('id-ID', {
            weekday: 'long',
            timeZone: 'UTC',
        }).format(utcDate),
    };
}

export default function HolidaysIndex({
    holidays,
    summary,
    yearOptions,
    unitOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('holidays.create');
    const canUpdate = can('holidays.update');
    const canDelete = can('holidays.delete');

    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const employeeLabel = useTerminology('employee', 'Pegawai');

    const [selectedYear, setSelectedYear] = useState(String(filters.year));
    const [typeFilter, setTypeFilter] = useState(filters.type || 'all');
    const [unitFilter, setUnitFilter] = useState(filters.unit_id || 'all');
    const [search, setSearch] = useState(filters.search);
    const [isFiltering, setIsFiltering] = useState(false);

    const [actionError, setActionError] = useState<string | null>(null);
    const [formDialogOpen, setFormDialogOpen] = useState(false);
    const [editingHoliday, setEditingHoliday] = useState<HolidayItem | null>(
        null,
    );
    const [deletingHoliday, setDeletingHoliday] = useState<HolidayItem | null>(
        null,
    );
    const [deleting, setDeleting] = useState(false);

    const buildInitialForm = (
        holiday: HolidayItem | null,
    ): HolidayFormState => ({
        name: holiday?.name ?? '',
        holiday_date: holiday?.holiday_date ?? `${filters.year}-01-01`,
        holiday_type: holiday?.holiday_type ?? 'national',
        is_recurring: holiday?.is_recurring ?? false,
        unit_id:
            holiday?.unit_id !== null && holiday?.unit_id !== undefined
                ? String(holiday.unit_id)
                : 'global',
        notes: holiday?.notes ?? '',
    });

    const form = useForm<HolidayFormState>(buildInitialForm(null));
    const formErrors = form.errors as Record<string, string | undefined>;

    const hasActiveSecondaryFilters =
        filters.type !== 'all' ||
        filters.unit_id !== 'all' ||
        filters.search !== '';

    function applyFilters(
        nextYear: string,
        nextType: string,
        nextUnit: string,
        nextSearch: string,
    ): void {
        const query: Record<string, string> = {
            year: nextYear,
        };
        if (nextType !== 'all') {
            query.type = nextType;
        }
        if (nextUnit !== 'all') {
            query.unit_id = nextUnit;
        }
        if (nextSearch.trim() !== '') {
            query.search = nextSearch.trim();
        }

        router.get(
            holidaysIndexRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsFiltering(true),
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleResetFilters(): void {
        setTypeFilter('all');
        setUnitFilter('all');
        setSearch('');
        applyFilters(selectedYear, 'all', 'all', '');
    }

    function openCreateDialog(): void {
        setEditingHoliday(null);
        setActionError(null);
        form.clearErrors();
        form.setData(buildInitialForm(null));
        setFormDialogOpen(true);
    }

    function openEditDialog(holiday: HolidayItem): void {
        setEditingHoliday(holiday);
        setActionError(null);
        form.clearErrors();
        form.setData(buildInitialForm(holiday));
        setFormDialogOpen(true);
    }

    function handleSubmitForm(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();

        form.transform((data) => ({
            name: data.name,
            holiday_date: data.holiday_date,
            holiday_type: data.holiday_type,
            is_recurring: data.is_recurring,
            unit_id: data.unit_id === 'global' ? null : Number(data.unit_id),
            notes: data.notes.trim() === '' ? null : data.notes,
        }));

        if (editingHoliday) {
            form.put(updateHolidayRoute.url(editingHoliday.id), {
                preserveScroll: true,
                onSuccess: () => setFormDialogOpen(false),
            });

            return;
        }

        form.post(storeHolidayRoute.url(), {
            preserveScroll: true,
            onSuccess: () => setFormDialogOpen(false),
        });
    }

    function confirmDeleteHoliday(): void {
        if (!deletingHoliday || deleting) {
            return;
        }

        setDeleting(true);
        setActionError(null);
        router.delete(destroyHolidayRoute.url(deletingHoliday.id), {
            preserveScroll: true,
            onSuccess: () => setDeletingHoliday(null),
            onError: (errors) => {
                setActionError(
                    (errors.holiday as string | undefined) ??
                        'Gagal menghapus hari libur.',
                );
                setDeletingHoliday(null);
            },
            onFinish: () => setDeleting(false),
        });
    }

    return (
        <>
            <Head title="Kalender Hari Libur" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b border-border pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                            Kalender Hari Libur
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Kelola hari libur nasional, cuti bersama, dan libur
                            instansi agar {employeeLabel.toLowerCase()} tidak
                            ditandai alpa otomatis pada hari libur.
                        </p>
                    </div>

                    {canCreate ? (
                        <Button
                            type="button"
                            size="sm"
                            onClick={openCreateDialog}
                            className="min-h-11 shrink-0 whitespace-nowrap sm:min-h-9"
                        >
                            <Plus
                                className="mr-1.5 size-4"
                                aria-hidden="true"
                            />
                            Tambah Hari Libur
                        </Button>
                    ) : null}
                </header>

                <section
                    aria-label="Ringkasan Kalender Hari Libur"
                    className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                >
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Total Tahun {filters.year}
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.total}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Libur Nasional
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.national_count}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Cuti Bersama
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.joint_leave_count}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Khusus Instansi
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.company_count}
                        </p>
                    </div>
                </section>

                {actionError ? (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertTitle>Aksi tidak dapat dilanjutkan</AlertTitle>
                        <AlertDescription>{actionError}</AlertDescription>
                    </Alert>
                ) : null}

                <section
                    aria-label="Filter Kalender Hari Libur"
                    className="rounded-lg border border-border bg-card p-4"
                >
                    <form
                        className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12 lg:items-end"
                        onSubmit={(event) => {
                            event.preventDefault();
                            applyFilters(
                                selectedYear,
                                typeFilter,
                                unitFilter,
                                search,
                            );
                        }}
                    >
                        <div className="space-y-1.5 lg:col-span-2">
                            <Label
                                htmlFor="holiday-year-filter"
                                className="text-xs text-muted-foreground"
                            >
                                Tahun
                            </Label>
                            <Select
                                value={selectedYear}
                                onValueChange={(value) => {
                                    setSelectedYear(value);
                                    applyFilters(
                                        value,
                                        typeFilter,
                                        unitFilter,
                                        search,
                                    );
                                }}
                            >
                                <SelectTrigger
                                    id="holiday-year-filter"
                                    className="min-h-11 tabular-nums sm:min-h-9"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {yearOptions.map((yearOption) => (
                                        <SelectItem
                                            key={yearOption}
                                            value={String(yearOption)}
                                        >
                                            {yearOption}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5 lg:col-span-2">
                            <Label
                                htmlFor="holiday-type-filter"
                                className="text-xs text-muted-foreground"
                            >
                                Jenis
                            </Label>
                            <Select
                                value={typeFilter}
                                onValueChange={(value) => {
                                    setTypeFilter(value);
                                    applyFilters(
                                        selectedYear,
                                        value,
                                        unitFilter,
                                        search,
                                    );
                                }}
                            >
                                <SelectTrigger
                                    id="holiday-type-filter"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <SelectValue placeholder="Semua Jenis" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua Jenis
                                    </SelectItem>
                                    <SelectItem value="national">
                                        Libur Nasional
                                    </SelectItem>
                                    <SelectItem value="joint_leave">
                                        Cuti Bersama
                                    </SelectItem>
                                    <SelectItem value="company">
                                        Libur Instansi
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5 lg:col-span-3">
                            <Label
                                htmlFor="holiday-unit-filter"
                                className="text-xs text-muted-foreground"
                            >
                                Cakupan {unitLabel}
                            </Label>
                            <Select
                                value={unitFilter}
                                onValueChange={(value) => {
                                    setUnitFilter(value);
                                    applyFilters(
                                        selectedYear,
                                        typeFilter,
                                        value,
                                        search,
                                    );
                                }}
                            >
                                <SelectTrigger
                                    id="holiday-unit-filter"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <SelectValue placeholder="Semua Cakupan" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua Cakupan
                                    </SelectItem>
                                    <SelectItem value="global">
                                        Global Instansi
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

                        <div className="space-y-1.5 lg:col-span-3">
                            <Label
                                htmlFor="holiday-search"
                                className="text-xs text-muted-foreground"
                            >
                                Cari Hari Libur
                            </Label>
                            <div className="relative">
                                <Search
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <Input
                                    id="holiday-search"
                                    type="search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder="Nama hari libur atau catatan..."
                                    className="min-h-11 pl-9 sm:min-h-9"
                                />
                            </div>
                        </div>

                        <div className="flex items-center gap-2 lg:col-span-2">
                            <Button
                                type="submit"
                                variant="secondary"
                                disabled={isFiltering}
                                className="min-h-11 flex-1 sm:min-h-9"
                            >
                                {isFiltering ? (
                                    <Spinner className="mr-1.5 size-4" />
                                ) : null}
                                Terapkan
                            </Button>
                            {hasActiveSecondaryFilters ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    onClick={handleResetFilters}
                                    disabled={isFiltering}
                                    aria-label="Reset filter"
                                    title="Reset filter"
                                    className="size-11 shrink-0 sm:size-9"
                                >
                                    <X className="size-4" aria-hidden="true" />
                                </Button>
                            ) : null}
                        </div>
                    </form>
                </section>

                {holidays.length === 0 ? (
                    <section className="rounded-lg border border-dashed border-border bg-card px-6 py-12 text-center">
                        <Calendar
                            className="mx-auto size-8 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <h2 className="mt-3 text-base font-semibold text-foreground">
                            {summary.total === 0
                                ? `Belum ada hari libur terdaftar untuk tahun ${filters.year}`
                                : 'Tidak ada hari libur yang cocok dengan filter'}
                        </h2>
                        <p className="mx-auto mt-1.5 max-w-md text-sm text-muted-foreground">
                            {summary.total === 0
                                ? 'Tambahkan tanggal merah nasional, cuti bersama, atau hari libur instansi agar evaluasi presensi dan dashboard harian akurat.'
                                : 'Ubah jenis libur, cakupan unit, atau kata kunci pencarian untuk melihat daftar hari libur lainnya.'}
                        </p>
                        <div className="mt-5 flex justify-center gap-2">
                            {summary.total === 0 && canCreate ? (
                                <Button
                                    type="button"
                                    onClick={openCreateDialog}
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <Plus
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Tambah Hari Libur
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={handleResetFilters}
                                    className="min-h-11 sm:min-h-9"
                                >
                                    Reset Filter
                                </Button>
                            )}
                        </div>
                    </section>
                ) : (
                    <section
                        aria-label="Daftar Kronologis Hari Libur"
                        className="rounded-lg border border-border bg-card"
                    >
                        <div className="hidden overflow-x-auto md:block">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">
                                            Tanggal
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Nama Hari Libur
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Jenis
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Cakupan
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Pengulangan
                                        </th>
                                        {canUpdate || canDelete ? (
                                            <th className="px-4 py-3 text-right font-medium">
                                                Aksi
                                            </th>
                                        ) : null}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border">
                                    {holidays.map((holiday) => {
                                        const dateParts = formatDateParts(
                                            holiday.effective_date,
                                        );

                                        return (
                                            <tr
                                                key={holiday.id}
                                                className="transition-colors hover:bg-muted/20"
                                            >
                                                <td className="px-4 py-3 whitespace-nowrap tabular-nums">
                                                    <div className="font-medium text-foreground">
                                                        {dateParts.formatted}
                                                    </div>
                                                    <div className="text-[11px] text-muted-foreground">
                                                        {dateParts.weekday}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <div className="font-medium text-foreground">
                                                        {holiday.name}
                                                    </div>
                                                    {holiday.notes ? (
                                                        <p className="mt-0.5 text-[11px] text-muted-foreground">
                                                            {holiday.notes}
                                                        </p>
                                                    ) : null}
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <Badge
                                                        variant="outline"
                                                        className={getTypeBadgeClass(
                                                            holiday.holiday_type,
                                                        )}
                                                    >
                                                        {
                                                            HOLIDAY_TYPE_LABELS[
                                                                holiday
                                                                    .holiday_type
                                                            ]
                                                        }
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap text-foreground">
                                                    {holiday.unit
                                                        ? holiday.unit.name
                                                        : 'Global Instansi'}
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    {holiday.is_recurring ? (
                                                        <span className="inline-flex items-center gap-1 text-foreground">
                                                            <Repeat
                                                                className="size-3.5 text-muted-foreground"
                                                                aria-hidden="true"
                                                            />
                                                            Tahunan
                                                        </span>
                                                    ) : (
                                                        <span className="text-muted-foreground">
                                                            Sekali
                                                        </span>
                                                    )}
                                                </td>
                                                {canUpdate || canDelete ? (
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        <div className="inline-flex items-center gap-1.5">
                                                            {canUpdate ? (
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="icon"
                                                                    onClick={() =>
                                                                        openEditDialog(
                                                                            holiday,
                                                                        )
                                                                    }
                                                                    aria-label={`Ubah ${holiday.name}`}
                                                                    title={`Ubah ${holiday.name}`}
                                                                    className="size-8"
                                                                >
                                                                    <Pencil
                                                                        className="size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Button>
                                                            ) : null}
                                                            {canDelete ? (
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="icon"
                                                                    onClick={() =>
                                                                        setDeletingHoliday(
                                                                            holiday,
                                                                        )
                                                                    }
                                                                    aria-label={`Hapus ${holiday.name}`}
                                                                    title={`Hapus ${holiday.name}`}
                                                                    className="size-8 text-destructive hover:text-destructive"
                                                                >
                                                                    <Trash2
                                                                        className="size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Button>
                                                            ) : null}
                                                        </div>
                                                    </td>
                                                ) : null}
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>

                        <div className="divide-y divide-border md:hidden">
                            {holidays.map((holiday) => {
                                const dateParts = formatDateParts(
                                    holiday.effective_date,
                                );

                                return (
                                    <article
                                        key={holiday.id}
                                        className="space-y-2.5 p-4 text-xs"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="space-y-0.5">
                                                <p className="font-semibold text-foreground">
                                                    {holiday.name}
                                                </p>
                                                <p className="text-muted-foreground tabular-nums">
                                                    {dateParts.weekday},{' '}
                                                    {dateParts.formatted}
                                                </p>
                                            </div>
                                            <Badge
                                                variant="outline"
                                                className={getTypeBadgeClass(
                                                    holiday.holiday_type,
                                                )}
                                            >
                                                {
                                                    HOLIDAY_TYPE_LABELS[
                                                        holiday.holiday_type
                                                    ]
                                                }
                                            </Badge>
                                        </div>

                                        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-muted-foreground">
                                            <span>
                                                Cakupan:{' '}
                                                <strong className="font-medium text-foreground">
                                                    {holiday.unit
                                                        ? holiday.unit.name
                                                        : 'Global Instansi'}
                                                </strong>
                                            </span>
                                            <span>
                                                {holiday.is_recurring
                                                    ? 'Berulang setiap tahun'
                                                    : 'Hanya tahun ini'}
                                            </span>
                                        </div>

                                        {holiday.notes ? (
                                            <p className="text-muted-foreground">
                                                {holiday.notes}
                                            </p>
                                        ) : null}

                                        {canUpdate || canDelete ? (
                                            <div className="flex items-center gap-2 pt-1">
                                                {canUpdate ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            openEditDialog(
                                                                holiday,
                                                            )
                                                        }
                                                        className="min-h-11 flex-1"
                                                    >
                                                        <Pencil
                                                            className="mr-1.5 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Ubah
                                                    </Button>
                                                ) : null}
                                                {canDelete ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setDeletingHoliday(
                                                                holiday,
                                                            )
                                                        }
                                                        className="min-h-11 flex-1 text-destructive hover:text-destructive"
                                                    >
                                                        <Trash2
                                                            className="mr-1.5 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Hapus
                                                    </Button>
                                                ) : null}
                                            </div>
                                        ) : null}
                                    </article>
                                );
                            })}
                        </div>
                    </section>
                )}
            </div>

            <Dialog open={formDialogOpen} onOpenChange={setFormDialogOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {editingHoliday
                                ? 'Ubah Hari Libur'
                                : 'Tambah Hari Libur'}
                        </DialogTitle>
                        <DialogDescription>
                            Tanggal libur berlaku otomatis pada evaluasi
                            presensi dan penandaan alpa, kecuali pegawai
                            memiliki roster kerja khusus pada tanggal tersebut.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSubmitForm} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="hol-name">Nama Hari Libur</Label>
                            <Input
                                id="hol-name"
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                                placeholder="Contoh: Hari Kemerdekaan RI"
                                required
                            />
                            <InputError message={formErrors.name} />
                        </div>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="hol-date">Tanggal</Label>
                                <Input
                                    id="hol-date"
                                    type="date"
                                    value={form.data.holiday_date}
                                    onChange={(event) =>
                                        form.setData(
                                            'holiday_date',
                                            event.target.value,
                                        )
                                    }
                                    className="tabular-nums"
                                    required
                                />
                                <InputError message={formErrors.holiday_date} />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="hol-type">Jenis Libur</Label>
                                <Select
                                    value={form.data.holiday_type}
                                    onValueChange={(value) =>
                                        form.setData(
                                            'holiday_type',
                                            value as HolidayType,
                                        )
                                    }
                                >
                                    <SelectTrigger id="hol-type">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="national">
                                            Libur Nasional
                                        </SelectItem>
                                        <SelectItem value="joint_leave">
                                            Cuti Bersama
                                        </SelectItem>
                                        <SelectItem value="company">
                                            Libur Instansi
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError message={formErrors.holiday_type} />
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="hol-unit">
                                Cakupan {unitLabel} (Opsional)
                            </Label>
                            <Select
                                value={form.data.unit_id}
                                onValueChange={(value) =>
                                    form.setData('unit_id', value)
                                }
                            >
                                <SelectTrigger id="hol-unit">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="global">
                                        Global Instansi (Semua {unitLabel})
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
                            <InputError message={formErrors.unit_id} />
                        </div>

                        <label
                            htmlFor="hol-recurring"
                            className="flex cursor-pointer items-center gap-2.5 rounded-md border border-border bg-muted/20 px-3.5 py-2.5 text-sm text-foreground"
                        >
                            <Checkbox
                                id="hol-recurring"
                                checked={form.data.is_recurring}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'is_recurring',
                                        checked === true,
                                    )
                                }
                            />
                            <div>
                                <span className="font-medium">
                                    Berulang setiap tahun
                                </span>
                                <p className="text-xs text-muted-foreground">
                                    Cocok untuk tanggal tetap seperti 1 Januari
                                    atau 17 Agustus.
                                </p>
                            </div>
                        </label>

                        <div className="space-y-1.5">
                            <Label htmlFor="hol-notes">
                                Catatan (Opsional)
                            </Label>
                            <Input
                                id="hol-notes"
                                value={form.data.notes}
                                onChange={(event) =>
                                    form.setData('notes', event.target.value)
                                }
                                placeholder="Keterangan SKB atau ketentuan khusus unit"
                            />
                            <InputError message={formErrors.notes} />
                        </div>

                        <DialogFooter className="gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setFormDialogOpen(false)}
                                disabled={form.processing}
                                className="min-h-11 sm:min-h-9"
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={form.processing}
                                className="min-h-11 sm:min-h-9"
                            >
                                {form.processing ? (
                                    <Spinner className="mr-1.5 size-4" />
                                ) : null}
                                {editingHoliday
                                    ? 'Simpan Perubahan'
                                    : 'Simpan Hari Libur'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deletingHoliday !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeletingHoliday(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Hapus Hari Libur?</DialogTitle>
                        <DialogDescription>
                            Hari libur{' '}
                            <strong className="font-semibold text-foreground">
                                {deletingHoliday?.name}
                            </strong>{' '}
                            ({deletingHoliday?.holiday_date}) akan dihapus dari
                            kalender instansi.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingHoliday(null)}
                            disabled={deleting}
                            className="min-h-11 sm:min-h-9"
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmDeleteHoliday}
                            disabled={deleting}
                            className="min-h-11 sm:min-h-9"
                        >
                            {deleting ? (
                                <Spinner className="mr-1.5 size-4" />
                            ) : null}
                            Hapus Hari Libur
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
