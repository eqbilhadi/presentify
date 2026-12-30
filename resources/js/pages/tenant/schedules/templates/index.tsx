import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Copy,
    Pencil,
    Plus,
    Power,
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
    destroy as destroyTemplateRoute,
    index as templatesIndexRoute,
    store as storeTemplateRoute,
    toggleStatus as toggleTemplateStatusRoute,
    update as updateTemplateRoute,
} from '@/routes/tenant/schedules/templates';
import type {
    DayIsoKey,
    MemberUnitOption,
    ScheduleDayMode,
    WeeklyDayConfig,
    WeeklyDaysMap,
    WorkScheduleItem,
    WorkSchedulePolicyOption,
    WorkScheduleSummary,
} from '@/types';

type Props = {
    templates: WorkScheduleItem[];
    summary: WorkScheduleSummary;
    unitOptions: MemberUnitOption[];
    policyOptions: WorkSchedulePolicyOption[];
    defaultWeeklyDays: WeeklyDaysMap;
    filters: {
        search: string;
        status: string;
        unit_id: string;
    };
};

type DayDraft = {
    mode: ScheduleDayMode;
    start_time: string;
    end_time: string;
    break_minutes: string;
    crosses_midnight: boolean;
    shift_code: string;
    earliest_check_in: string;
    latest_check_in: string;
    required_daily_minutes: string;
    late_tolerance_minutes: string;
};

type TemplateFormState = {
    name: string;
    code: string;
    description: string;
    unit_id: string;
    policy_id: string;
    is_default: boolean;
    is_active: boolean;
    days: Record<DayIsoKey, DayDraft>;
};

const DAYS: Array<{ key: DayIsoKey; short: string; label: string }> = [
    { key: '1', short: 'Sen', label: 'Senin' },
    { key: '2', short: 'Sel', label: 'Selasa' },
    { key: '3', short: 'Rab', label: 'Rabu' },
    { key: '4', short: 'Kam', label: 'Kamis' },
    { key: '5', short: 'Jum', label: 'Jumat' },
    { key: '6', short: 'Sab', label: 'Sabtu' },
    { key: '7', short: 'Min', label: 'Minggu' },
];

const MODE_LABELS: Record<ScheduleDayMode, string> = {
    fixed: 'Jam Tetap',
    shift: 'Shift',
    flexi: 'Flexi-Time',
    off: 'Libur',
};

function toDayDraft(config: WeeklyDayConfig | undefined): DayDraft {
    const mode: ScheduleDayMode = config?.mode ?? 'off';

    return {
        mode,
        start_time: config?.start_time ?? '08:00',
        end_time: config?.end_time ?? '16:30',
        break_minutes: String(config?.break_minutes ?? 60),
        crosses_midnight: config?.crosses_midnight ?? false,
        shift_code: config?.shift_code ?? '',
        earliest_check_in: config?.earliest_check_in ?? '07:00',
        latest_check_in: config?.latest_check_in ?? '10:00',
        required_daily_minutes: String(config?.required_daily_minutes ?? 480),
        late_tolerance_minutes:
            config?.late_tolerance_minutes !== null &&
            config?.late_tolerance_minutes !== undefined
                ? String(config.late_tolerance_minutes)
                : '',
    };
}

function buildDaysDraft(source: WeeklyDaysMap): Record<DayIsoKey, DayDraft> {
    return {
        '1': toDayDraft(source['1']),
        '2': toDayDraft(source['2']),
        '3': toDayDraft(source['3']),
        '4': toDayDraft(source['4']),
        '5': toDayDraft(source['5']),
        '6': toDayDraft(source['6']),
        '7': toDayDraft(source['7']),
    };
}

function formatDayBadgeSummary(config: WeeklyDayConfig | undefined): string {
    if (!config || !config.is_working_day || config.mode === 'off') {
        return 'Libur';
    }

    if (config.mode === 'shift') {
        if (config.shift_code && config.start_time && config.end_time) {
            return `${config.shift_code} (${config.start_time}-${config.end_time})`;
        }

        if (config.shift_code) {
            return `Shift ${config.shift_code}`;
        }

        return `${config.start_time ?? '08:00'}-${config.end_time ?? '16:00'}`;
    }

    if (config.mode === 'flexi') {
        return `Flexi ${config.required_daily_minutes ?? 480}m`;
    }

    return `${config.start_time ?? '08:00'}-${config.end_time ?? '16:30'}${config.crosses_midnight ? ' (+1)' : ''}`;
}

function serializeDaysPayload(
    days: Record<DayIsoKey, DayDraft>,
): Record<DayIsoKey, Record<string, unknown>> {
    const output = {} as Record<DayIsoKey, Record<string, unknown>>;

    for (const { key } of DAYS) {
        const draft = days[key];
        const tolerance =
            draft.late_tolerance_minutes.trim() !== ''
                ? Number(draft.late_tolerance_minutes)
                : null;

        if (draft.mode === 'off') {
            output[key] = {
                is_working_day: false,
                mode: 'off',
                start_time: null,
                end_time: null,
                break_minutes: 0,
                crosses_midnight: false,
                shift_code: null,
                earliest_check_in: null,
                latest_check_in: null,
                required_daily_minutes: 0,
                late_tolerance_minutes: null,
            };

            continue;
        }

        if (draft.mode === 'flexi') {
            output[key] = {
                is_working_day: true,
                mode: 'flexi',
                start_time: null,
                end_time: null,
                break_minutes: 0,
                crosses_midnight: false,
                shift_code: null,
                earliest_check_in: draft.earliest_check_in || null,
                latest_check_in: draft.latest_check_in || null,
                required_daily_minutes: Number(
                    draft.required_daily_minutes || 480,
                ),
                late_tolerance_minutes: tolerance,
            };

            continue;
        }

        if (draft.mode === 'shift') {
            output[key] = {
                is_working_day: true,
                mode: 'shift',
                shift_code:
                    draft.shift_code.trim() !== ''
                        ? draft.shift_code.trim().toUpperCase()
                        : null,
                start_time:
                    draft.start_time.trim() !== '' ? draft.start_time : null,
                end_time: draft.end_time.trim() !== '' ? draft.end_time : null,
                break_minutes: Number(draft.break_minutes || 0),
                crosses_midnight: draft.crosses_midnight,
                earliest_check_in: null,
                latest_check_in: null,
                required_daily_minutes: null,
                late_tolerance_minutes: tolerance,
            };

            continue;
        }

        output[key] = {
            is_working_day: true,
            mode: 'fixed',
            start_time: draft.start_time || null,
            end_time: draft.end_time || null,
            break_minutes: Number(draft.break_minutes || 0),
            crosses_midnight: draft.crosses_midnight,
            shift_code: null,
            earliest_check_in: null,
            latest_check_in: null,
            required_daily_minutes: null,
            late_tolerance_minutes: tolerance,
        };
    }

    return output;
}

export default function WorkScheduleTemplatesIndex({
    templates,
    summary,
    unitOptions,
    policyOptions,
    defaultWeeklyDays,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('schedule_templates.create');
    const canUpdate = can('schedule_templates.update');
    const canDelete = can('schedule_templates.delete');

    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const employeeLabel = useTerminology('employee', 'Pegawai');

    const [search, setSearch] = useState(filters.search);
    const [statusFilter, setStatusFilter] = useState(filters.status || 'all');
    const [unitFilter, setUnitFilter] = useState(filters.unit_id || 'all');
    const [isFiltering, setIsFiltering] = useState(false);

    const [actionError, setActionError] = useState<string | null>(null);
    const [togglingId, setTogglingId] = useState<number | null>(null);

    const [formDialogOpen, setFormDialogOpen] = useState(false);
    const [editingTemplate, setEditingTemplate] =
        useState<WorkScheduleItem | null>(null);

    const [deletingTemplate, setDeletingTemplate] =
        useState<WorkScheduleItem | null>(null);
    const [deleting, setDeleting] = useState(false);

    const buildInitialForm = (
        template: WorkScheduleItem | null,
    ): TemplateFormState => ({
        name: template?.name ?? '',
        code: template?.code ?? '',
        description: template?.description ?? '',
        unit_id:
            template?.unit_id !== null && template?.unit_id !== undefined
                ? String(template.unit_id)
                : 'none',
        policy_id:
            template?.policy_id !== null && template?.policy_id !== undefined
                ? String(template.policy_id)
                : 'none',
        is_default: template?.is_default ?? false,
        is_active: template?.is_active ?? true,
        days: buildDaysDraft(template?.weekly_days_json ?? defaultWeeklyDays),
    });

    const form = useForm<TemplateFormState>(buildInitialForm(null));
    const formErrors = form.errors as Record<string, string | undefined>;

    const selectedPolicy = policyOptions.find(
        (policy) => String(policy.id) === form.data.policy_id,
    );
    const availableShifts = selectedPolicy?.shifts ?? [];

    const hasActiveFilters =
        filters.search !== '' ||
        filters.status !== 'all' ||
        filters.unit_id !== 'all';

    function applyFilters(
        nextSearch: string,
        nextStatus: string,
        nextUnitId: string,
    ): void {
        const query: Record<string, string> = {};
        if (nextSearch.trim() !== '') {
            query.search = nextSearch.trim();
        }
        if (nextStatus !== 'all') {
            query.status = nextStatus;
        }
        if (nextUnitId !== 'all') {
            query.unit_id = nextUnitId;
        }

        router.get(
            templatesIndexRoute.url({ query }),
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
        setSearch('');
        setStatusFilter('all');
        setUnitFilter('all');
        applyFilters('', 'all', 'all');
    }

    function openCreateDialog(): void {
        setEditingTemplate(null);
        setActionError(null);
        form.clearErrors();
        form.setData(buildInitialForm(null));
        setFormDialogOpen(true);
    }

    function openEditDialog(template: WorkScheduleItem): void {
        setEditingTemplate(template);
        setActionError(null);
        form.clearErrors();
        form.setData(buildInitialForm(template));
        setFormDialogOpen(true);
    }

    function updateDayField<K extends keyof DayDraft>(
        dayKey: DayIsoKey,
        field: K,
        value: DayDraft[K],
    ): void {
        form.setData('days', {
            ...form.data.days,
            [dayKey]: {
                ...form.data.days[dayKey],
                [field]: value,
            },
        });
    }

    function handleDayModeChange(
        dayKey: DayIsoKey,
        nextMode: ScheduleDayMode,
    ): void {
        const current = form.data.days[dayKey];
        const nextDay: DayDraft = {
            ...current,
            mode: nextMode,
        };

        if (
            nextMode === 'shift' &&
            nextDay.shift_code === '' &&
            availableShifts.length > 0
        ) {
            const firstShift = availableShifts[0];
            nextDay.shift_code = firstShift.code;
            nextDay.start_time = firstShift.start_time;
            nextDay.end_time = firstShift.end_time;
            nextDay.crosses_midnight = firstShift.crosses_midnight;
        }

        form.setData('days', {
            ...form.data.days,
            [dayKey]: nextDay,
        });
    }

    function handleSelectShiftOption(
        dayKey: DayIsoKey,
        shiftCode: string,
    ): void {
        const shift = availableShifts.find((item) => item.code === shiftCode);
        const current = form.data.days[dayKey];

        form.setData('days', {
            ...form.data.days,
            [dayKey]: {
                ...current,
                shift_code: shiftCode === '__manual__' ? '' : shiftCode,
                start_time: shift ? shift.start_time : current.start_time,
                end_time: shift ? shift.end_time : current.end_time,
                crosses_midnight: shift
                    ? shift.crosses_midnight
                    : current.crosses_midnight,
            },
        });
    }

    function handleCopyMondayToWeekdays(): void {
        const monday = form.data.days['1'];
        form.setData('days', {
            ...form.data.days,
            '2': { ...monday },
            '3': { ...monday },
            '4': { ...monday },
            '5': { ...monday },
        });
    }

    function handleApplyShortFridayPreset(): void {
        form.setData('days', buildDaysDraft(defaultWeeklyDays));
    }

    function handleApplySixDayPreset(): void {
        const workDay: DayDraft = {
            mode: 'fixed',
            start_time: '08:00',
            end_time: '16:00',
            break_minutes: '60',
            crosses_midnight: false,
            shift_code: '',
            earliest_check_in: '07:00',
            latest_check_in: '10:00',
            required_daily_minutes: '420',
            late_tolerance_minutes: '',
        };
        const offDay: DayDraft = {
            ...workDay,
            mode: 'off',
            break_minutes: '0',
        };

        form.setData('days', {
            '1': { ...workDay },
            '2': { ...workDay },
            '3': { ...workDay },
            '4': { ...workDay },
            '5': { ...workDay },
            '6': { ...workDay, end_time: '14:00', break_minutes: '0' },
            '7': { ...offDay },
        });
    }

    function handleSubmitForm(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();

        form.transform((data) => ({
            name: data.name,
            code: data.code.toUpperCase(),
            description:
                data.description.trim() === '' ? null : data.description,
            unit_id: data.unit_id === 'none' ? null : Number(data.unit_id),
            policy_id:
                data.policy_id === 'none' ? null : Number(data.policy_id),
            is_default: data.unit_id === 'none' ? data.is_default : false,
            is_active: data.is_active,
            weekly_days_json: serializeDaysPayload(data.days),
        }));

        if (editingTemplate) {
            form.put(updateTemplateRoute.url(editingTemplate.id), {
                preserveScroll: true,
                onSuccess: () => setFormDialogOpen(false),
            });

            return;
        }

        form.post(storeTemplateRoute.url(), {
            preserveScroll: true,
            onSuccess: () => setFormDialogOpen(false),
        });
    }

    function handleToggleStatus(template: WorkScheduleItem): void {
        if (!canUpdate || togglingId !== null) {
            return;
        }

        setActionError(null);
        setTogglingId(template.id);
        router.patch(
            toggleTemplateStatusRoute.url(template.id),
            {},
            {
                preserveScroll: true,
                onError: (errors) => {
                    setActionError(
                        (errors.is_active as string | undefined) ??
                            (errors.template as string | undefined) ??
                            'Gagal mengubah status template jadwal.',
                    );
                },
                onFinish: () => setTogglingId(null),
            },
        );
    }

    function confirmDeleteTemplate(): void {
        if (!deletingTemplate || deleting) {
            return;
        }

        setDeleting(true);
        setActionError(null);
        router.delete(destroyTemplateRoute.url(deletingTemplate.id), {
            preserveScroll: true,
            onSuccess: () => setDeletingTemplate(null),
            onError: (errors) => {
                setActionError(
                    (errors.template as string | undefined) ??
                        'Template jadwal tidak dapat dihapus.',
                );
                setDeletingTemplate(null);
            },
            onFinish: () => setDeleting(false),
        });
    }

    function getDayErrors(dayKey: DayIsoKey): string[] {
        const prefix = `weekly_days_json.${dayKey}`;

        return Object.entries(formErrors)
            .filter(
                ([field, message]) =>
                    (field === prefix || field.startsWith(`${prefix}.`)) &&
                    typeof message === 'string' &&
                    message.length > 0,
            )
            .map(([, message]) => message as string);
    }

    return (
        <>
            <Head title="Template Jadwal Mingguan" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b border-border pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                            Template Jadwal Mingguan
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Atur pola jam kerja Senin sampai Minggu yang dapat
                            dipakai ulang per {unitLabel.toLowerCase()} atau
                            ditugaskan ke {employeeLabel.toLowerCase()}.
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
                            Tambah Template Jadwal
                        </Button>
                    ) : null}
                </header>

                <section
                    aria-label="Ringkasan Template Jadwal"
                    className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                >
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Total Template
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.total}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Template Aktif
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.active}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Default Global
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.default_count}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-4 py-3.5">
                        <p className="text-xs text-muted-foreground">
                            Khusus {unitLabel}
                        </p>
                        <p className="mt-1 text-2xl font-semibold tracking-tight text-foreground tabular-nums">
                            {summary.unit_scoped}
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
                    aria-label="Filter Template Jadwal"
                    className="flex flex-col gap-3 rounded-lg border border-border bg-card p-4 sm:flex-row sm:items-end"
                >
                    <form
                        className="flex flex-1 flex-col gap-3 sm:flex-row sm:items-end"
                        onSubmit={(event) => {
                            event.preventDefault();
                            applyFilters(search, statusFilter, unitFilter);
                        }}
                    >
                        <div className="flex-1 space-y-1.5">
                            <Label
                                htmlFor="template-search"
                                className="text-xs text-muted-foreground"
                            >
                                Cari Nama atau Kode
                            </Label>
                            <div className="relative">
                                <Search
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <Input
                                    id="template-search"
                                    type="search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder="Cari nama template, kode, atau unit..."
                                    className="min-h-11 pl-9 sm:min-h-9"
                                />
                            </div>
                        </div>

                        <div className="w-full space-y-1.5 sm:w-44">
                            <Label
                                htmlFor="template-status-filter"
                                className="text-xs text-muted-foreground"
                            >
                                Status
                            </Label>
                            <Select
                                value={statusFilter}
                                onValueChange={(value) => {
                                    setStatusFilter(value);
                                    applyFilters(search, value, unitFilter);
                                }}
                            >
                                <SelectTrigger
                                    id="template-status-filter"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <SelectValue placeholder="Semua Status" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua Status
                                    </SelectItem>
                                    <SelectItem value="active">
                                        Aktif
                                    </SelectItem>
                                    <SelectItem value="inactive">
                                        Nonaktif
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="w-full space-y-1.5 sm:w-56">
                            <Label
                                htmlFor="template-unit-filter"
                                className="text-xs text-muted-foreground"
                            >
                                Cakupan {unitLabel}
                            </Label>
                            <Select
                                value={unitFilter}
                                onValueChange={(value) => {
                                    setUnitFilter(value);
                                    applyFilters(search, statusFilter, value);
                                }}
                            >
                                <SelectTrigger
                                    id="template-unit-filter"
                                    className="min-h-11 sm:min-h-9"
                                >
                                    <SelectValue placeholder="Semua Cakupan" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua Cakupan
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

                        <div className="flex items-center gap-2">
                            <Button
                                type="submit"
                                variant="secondary"
                                disabled={isFiltering}
                                className="min-h-11 sm:min-h-9"
                            >
                                {isFiltering ? (
                                    <Spinner className="mr-1.5 size-4" />
                                ) : null}
                                Terapkan
                            </Button>
                            {hasActiveFilters ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={handleResetFilters}
                                    disabled={isFiltering}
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
                </section>

                {templates.length === 0 ? (
                    <section className="rounded-lg border border-dashed border-border bg-card px-6 py-12 text-center">
                        <h2 className="text-base font-semibold text-foreground">
                            {summary.total === 0
                                ? 'Belum ada template jadwal mingguan'
                                : 'Tidak ada template yang cocok dengan filter'}
                        </h2>
                        <p className="mx-auto mt-1.5 max-w-md text-sm text-muted-foreground">
                            {summary.total === 0
                                ? `Buat template jadwal mingguan untuk membedakan jam kerja per hari (misalnya Jumat pulang lebih awal atau jadwal 6 hari) sebelum menugaskannya ke ${employeeLabel.toLowerCase()}.`
                                : 'Ubah kata kunci pencarian, filter status, atau cakupan unit untuk menampilkan template lainnya.'}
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
                                    Buat Template Pertama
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
                        aria-label="Daftar Template Jadwal Mingguan"
                        className="space-y-3"
                    >
                        {templates.map((template) => {
                            const deleteBlockedReason = template.is_default
                                ? 'Template default global tidak dapat dihapus.'
                                : template.assigned_members_count > 0
                                  ? `Masih digunakan oleh ${template.assigned_members_count} penugasan.`
                                  : null;

                            return (
                                <article
                                    key={template.id}
                                    className="rounded-lg border border-border bg-card p-4 transition-colors hover:border-border/80"
                                >
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div className="min-w-0 space-y-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <h2 className="text-sm font-semibold text-foreground">
                                                    {template.name}
                                                </h2>
                                                <span className="rounded border border-border bg-muted/40 px-1.5 py-0.5 font-mono text-[11px] text-muted-foreground">
                                                    {template.code}
                                                </span>
                                                {template.is_default ? (
                                                    <Badge variant="default">
                                                        Default Global
                                                    </Badge>
                                                ) : null}
                                                <Badge
                                                    variant={
                                                        template.is_active
                                                            ? 'secondary'
                                                            : 'outline'
                                                    }
                                                >
                                                    {template.is_active
                                                        ? 'Aktif'
                                                        : 'Nonaktif'}
                                                </Badge>
                                            </div>

                                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
                                                <span>
                                                    Cakupan:{' '}
                                                    <strong className="font-medium text-foreground">
                                                        {template.unit
                                                            ? template.unit.name
                                                            : 'Global Instansi'}
                                                    </strong>
                                                </span>
                                                <span>
                                                    Kebijakan:{' '}
                                                    <strong className="font-medium text-foreground">
                                                        {template.policy
                                                            ? template.policy
                                                                  .name
                                                            : 'Otomatis (Kebijakan Unit/Default)'}
                                                    </strong>
                                                </span>
                                                <span className="tabular-nums">
                                                    Penugasan:{' '}
                                                    <strong className="font-medium text-foreground">
                                                        {
                                                            template.assigned_members_count
                                                        }
                                                    </strong>
                                                </span>
                                            </div>

                                            {template.description ? (
                                                <p className="text-xs text-muted-foreground">
                                                    {template.description}
                                                </p>
                                            ) : null}
                                        </div>

                                        {canUpdate || canDelete ? (
                                            <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                                {canUpdate ? (
                                                    <>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openEditDialog(
                                                                    template,
                                                                )
                                                            }
                                                            className="min-h-11 sm:min-h-8"
                                                        >
                                                            <Pencil
                                                                className="mr-1.5 size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            Ubah
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="icon"
                                                            disabled={
                                                                togglingId ===
                                                                    template.id ||
                                                                (template.is_default &&
                                                                    template.is_active)
                                                            }
                                                            onClick={() =>
                                                                handleToggleStatus(
                                                                    template,
                                                                )
                                                            }
                                                            aria-label={
                                                                template.is_active
                                                                    ? `Nonaktifkan ${template.name}`
                                                                    : `Aktifkan ${template.name}`
                                                            }
                                                            title={
                                                                template.is_default &&
                                                                template.is_active
                                                                    ? 'Template default global tidak dapat dinonaktifkan'
                                                                    : template.is_active
                                                                      ? 'Nonaktifkan template'
                                                                      : 'Aktifkan template'
                                                            }
                                                            className="size-11 sm:size-8"
                                                        >
                                                            {togglingId ===
                                                            template.id ? (
                                                                <Spinner className="size-3.5" />
                                                            ) : (
                                                                <Power
                                                                    className="size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            )}
                                                        </Button>
                                                    </>
                                                ) : null}

                                                {canDelete ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="icon"
                                                        disabled={
                                                            deleteBlockedReason !==
                                                            null
                                                        }
                                                        onClick={() =>
                                                            setDeletingTemplate(
                                                                template,
                                                            )
                                                        }
                                                        aria-label={`Hapus ${template.name}`}
                                                        title={
                                                            deleteBlockedReason ??
                                                            `Hapus ${template.name}`
                                                        }
                                                        className="size-11 text-destructive hover:text-destructive sm:size-8"
                                                    >
                                                        <Trash2
                                                            className="size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                    </Button>
                                                ) : null}
                                            </div>
                                        ) : null}
                                    </div>

                                    <div className="mt-3 grid grid-cols-2 gap-1.5 border-t border-border pt-3 sm:grid-cols-4 lg:grid-cols-7">
                                        {DAYS.map(({ key, short }) => {
                                            const dayConfig =
                                                template.weekly_days_json[key];
                                            const isWorking =
                                                dayConfig?.is_working_day &&
                                                dayConfig?.mode !== 'off';

                                            return (
                                                <div
                                                    key={key}
                                                    className={`rounded-md border px-2.5 py-2 text-xs tabular-nums ${
                                                        isWorking
                                                            ? 'border-border bg-background text-foreground'
                                                            : 'border-border/60 bg-muted/30 text-muted-foreground'
                                                    }`}
                                                >
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="font-medium">
                                                            {short}
                                                        </span>
                                                        <span className="text-[10px] text-muted-foreground">
                                                            {dayConfig
                                                                ? MODE_LABELS[
                                                                      dayConfig
                                                                          .mode
                                                                  ]
                                                                : 'Libur'}
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 truncate font-medium">
                                                        {formatDayBadgeSummary(
                                                            dayConfig,
                                                        )}
                                                    </p>
                                                </div>
                                            );
                                        })}
                                    </div>
                                </article>
                            );
                        })}
                    </section>
                )}
            </div>

            <Dialog open={formDialogOpen} onOpenChange={setFormDialogOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-4xl">
                    <DialogHeader>
                        <DialogTitle>
                            {editingTemplate
                                ? 'Ubah Template Jadwal Mingguan'
                                : 'Tambah Template Jadwal Mingguan'}
                        </DialogTitle>
                        <DialogDescription>
                            Tentukan konfigurasi jadwal harian Senin sampai
                            Minggu. Setiap hari dapat memakai jam masuk/pulang,
                            shift, flexi-time, atau status libur berbeda.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSubmitForm} className="space-y-5">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="ws-name">Nama Template</Label>
                                <Input
                                    id="ws-name"
                                    value={form.data.name}
                                    onChange={(event) =>
                                        form.setData('name', event.target.value)
                                    }
                                    placeholder="Contoh: Reguler 5 Hari (Jumat Pendek)"
                                    required
                                />
                                <InputError message={formErrors.name} />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="ws-code">Kode Unik</Label>
                                <Input
                                    id="ws-code"
                                    value={form.data.code}
                                    onChange={(event) =>
                                        form.setData(
                                            'code',
                                            event.target.value.toUpperCase(),
                                        )
                                    }
                                    placeholder="Contoh: REG-5D-JP"
                                    className="font-mono uppercase"
                                    required
                                />
                                <InputError message={formErrors.code} />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="ws-unit">
                                    Cakupan {unitLabel}
                                </Label>
                                <Select
                                    value={form.data.unit_id}
                                    onValueChange={(value) => {
                                        form.setData('unit_id', value);
                                        if (value !== 'none') {
                                            form.setData('is_default', false);
                                        }
                                    }}
                                >
                                    <SelectTrigger id="ws-unit">
                                        <SelectValue placeholder="Pilih cakupan unit" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">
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

                            <div className="space-y-1.5">
                                <Label htmlFor="ws-policy">
                                    Kebijakan Presensi Pendamping (Opsional)
                                </Label>
                                <Select
                                    value={form.data.policy_id}
                                    onValueChange={(value) =>
                                        form.setData('policy_id', value)
                                    }
                                >
                                    <SelectTrigger id="ws-policy">
                                        <SelectValue placeholder="Otomatis ikuti kebijakan pegawai" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">
                                            Otomatis ikuti kebijakan
                                            unit/default
                                        </SelectItem>
                                        {policyOptions.map((policy) => (
                                            <SelectItem
                                                key={policy.id}
                                                value={String(policy.id)}
                                            >
                                                {policy.name}
                                                {policy.is_default
                                                    ? ' (Default)'
                                                    : ''}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={formErrors.policy_id} />
                            </div>

                            <div className="space-y-1.5 sm:col-span-2">
                                <Label htmlFor="ws-description">
                                    Deskripsi (Opsional)
                                </Label>
                                <Input
                                    id="ws-description"
                                    value={form.data.description}
                                    onChange={(event) =>
                                        form.setData(
                                            'description',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Keterangan singkat penggunaan template ini"
                                />
                                <InputError message={formErrors.description} />
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-6 rounded-md border border-border bg-muted/20 px-3.5 py-2.5">
                            <label
                                htmlFor="ws-is-active"
                                className="flex cursor-pointer items-center gap-2 text-sm text-foreground"
                            >
                                <Checkbox
                                    id="ws-is-active"
                                    checked={form.data.is_active}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'is_active',
                                            checked === true,
                                        )
                                    }
                                />
                                <span>Template aktif</span>
                            </label>

                            <label
                                htmlFor="ws-is-default"
                                className={`flex items-center gap-2 text-sm ${
                                    form.data.unit_id !== 'none'
                                        ? 'cursor-not-allowed text-muted-foreground'
                                        : 'cursor-pointer text-foreground'
                                }`}
                            >
                                <Checkbox
                                    id="ws-is-default"
                                    checked={form.data.is_default}
                                    disabled={form.data.unit_id !== 'none'}
                                    onCheckedChange={(checked) => {
                                        const nextDefault = checked === true;
                                        form.setData('is_default', nextDefault);
                                        if (nextDefault) {
                                            form.setData('is_active', true);
                                        }
                                    }}
                                />
                                <span>Jadikan default global instansi</span>
                            </label>
                        </div>
                        <InputError message={formErrors.is_default} />
                        <InputError message={formErrors.is_active} />

                        <div className="space-y-3">
                            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <h3 className="text-sm font-semibold text-foreground">
                                        Editor Jadwal 7 Hari (Senin sampai
                                        Minggu)
                                    </h3>
                                    <p className="text-xs text-muted-foreground">
                                        Atur mode dan jam kerja masing-masing
                                        hari secara independen.
                                    </p>
                                </div>

                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={handleCopyMondayToWeekdays}
                                        className="min-h-9 text-xs"
                                    >
                                        <Copy
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                        Salin Senin ke Sel-Jum
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={handleApplyShortFridayPreset}
                                        className="min-h-9 text-xs"
                                    >
                                        5 Hari (Jumat Pendek)
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={handleApplySixDayPreset}
                                        className="min-h-9 text-xs"
                                    >
                                        6 Hari Kerja
                                    </Button>
                                </div>
                            </div>

                            <InputError message={formErrors.weekly_days_json} />

                            <div className="divide-y divide-border rounded-lg border border-border">
                                {DAYS.map(({ key, label }) => {
                                    const day = form.data.days[key];
                                    const dayErrors = getDayErrors(key);

                                    return (
                                        <div
                                            key={key}
                                            className="space-y-2.5 p-3.5"
                                        >
                                            <div className="grid grid-cols-1 gap-3 lg:grid-cols-12 lg:items-end">
                                                <div className="lg:col-span-2">
                                                    <span className="text-sm font-medium text-foreground">
                                                        {label}
                                                    </span>
                                                </div>

                                                <div className="space-y-1 lg:col-span-2">
                                                    <Label
                                                        htmlFor={`day-${key}-mode`}
                                                        className="text-xs text-muted-foreground"
                                                    >
                                                        Mode
                                                    </Label>
                                                    <Select
                                                        value={day.mode}
                                                        onValueChange={(val) =>
                                                            handleDayModeChange(
                                                                key,
                                                                val as ScheduleDayMode,
                                                            )
                                                        }
                                                    >
                                                        <SelectTrigger
                                                            id={`day-${key}-mode`}
                                                            className="h-9 text-xs"
                                                        >
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="fixed">
                                                                Jam Tetap
                                                            </SelectItem>
                                                            <SelectItem value="shift">
                                                                Shift
                                                            </SelectItem>
                                                            <SelectItem value="flexi">
                                                                Flexi-Time
                                                            </SelectItem>
                                                            <SelectItem value="off">
                                                                Libur
                                                            </SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                </div>

                                                {day.mode === 'off' ? (
                                                    <div className="flex items-center lg:col-span-8">
                                                        <p className="text-xs text-muted-foreground">
                                                            Hari libur mingguan.
                                                            Pegawai tidak
                                                            ditandai alpa pada
                                                            hari ini.
                                                        </p>
                                                    </div>
                                                ) : null}

                                                {day.mode === 'fixed' ? (
                                                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:col-span-8">
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-start`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Masuk
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-start`}
                                                                type="time"
                                                                value={
                                                                    day.start_time
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'start_time',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-end`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Pulang
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-end`}
                                                                type="time"
                                                                value={
                                                                    day.end_time
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'end_time',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-break`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Istirahat (mnt)
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-break`}
                                                                type="number"
                                                                min={0}
                                                                max={360}
                                                                value={
                                                                    day.break_minutes
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'break_minutes',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-tol`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Toleransi (mnt)
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-tol`}
                                                                type="number"
                                                                min={0}
                                                                max={240}
                                                                placeholder="Default"
                                                                value={
                                                                    day.late_tolerance_minutes
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'late_tolerance_minutes',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <label
                                                            htmlFor={`day-${key}-midnight`}
                                                            className="col-span-2 flex cursor-pointer items-center gap-2 text-xs text-muted-foreground sm:col-span-4"
                                                        >
                                                            <Checkbox
                                                                id={`day-${key}-midnight`}
                                                                checked={
                                                                    day.crosses_midnight
                                                                }
                                                                onCheckedChange={(
                                                                    checked,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'crosses_midnight',
                                                                        checked ===
                                                                            true,
                                                                    )
                                                                }
                                                            />
                                                            <span>
                                                                Lintas tengah
                                                                malam (pulang
                                                                keesokan hari)
                                                            </span>
                                                        </label>
                                                    </div>
                                                ) : null}

                                                {day.mode === 'shift' ? (
                                                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:col-span-8">
                                                        <div className="space-y-1 sm:col-span-2">
                                                            <Label
                                                                htmlFor={`day-${key}-shift`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Kode Shift
                                                            </Label>
                                                            {availableShifts.length >
                                                            0 ? (
                                                                <Select
                                                                    value={
                                                                        availableShifts.some(
                                                                            (
                                                                                s,
                                                                            ) =>
                                                                                s.code ===
                                                                                day.shift_code,
                                                                        )
                                                                            ? day.shift_code
                                                                            : '__manual__'
                                                                    }
                                                                    onValueChange={(
                                                                        val,
                                                                    ) =>
                                                                        handleSelectShiftOption(
                                                                            key,
                                                                            val,
                                                                        )
                                                                    }
                                                                >
                                                                    <SelectTrigger
                                                                        id={`day-${key}-shift`}
                                                                        className="h-9 text-xs"
                                                                    >
                                                                        <SelectValue placeholder="Pilih shift kebijakan" />
                                                                    </SelectTrigger>
                                                                    <SelectContent>
                                                                        {availableShifts.map(
                                                                            (
                                                                                shift,
                                                                            ) => (
                                                                                <SelectItem
                                                                                    key={
                                                                                        shift.code
                                                                                    }
                                                                                    value={
                                                                                        shift.code
                                                                                    }
                                                                                >
                                                                                    {
                                                                                        shift.code
                                                                                    }{' '}
                                                                                    (
                                                                                    {
                                                                                        shift.start_time
                                                                                    }
                                                                                    -
                                                                                    {
                                                                                        shift.end_time
                                                                                    }
                                                                                    )
                                                                                </SelectItem>
                                                                            ),
                                                                        )}
                                                                        <SelectItem value="__manual__">
                                                                            Isi
                                                                            jam
                                                                            kustom
                                                                        </SelectItem>
                                                                    </SelectContent>
                                                                </Select>
                                                            ) : (
                                                                <Input
                                                                    id={`day-${key}-shift`}
                                                                    value={
                                                                        day.shift_code
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        updateDayField(
                                                                            key,
                                                                            'shift_code',
                                                                            event.target.value.toUpperCase(),
                                                                        )
                                                                    }
                                                                    placeholder="PAGI / MALAM"
                                                                    className="h-9 font-mono text-xs uppercase"
                                                                />
                                                            )}
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-shift-start`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Masuk
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-shift-start`}
                                                                type="time"
                                                                value={
                                                                    day.start_time
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'start_time',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-shift-end`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Pulang
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-shift-end`}
                                                                type="time"
                                                                value={
                                                                    day.end_time
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'end_time',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-shift-break`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Istirahat (mnt)
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-shift-break`}
                                                                type="number"
                                                                min={0}
                                                                max={360}
                                                                value={
                                                                    day.break_minutes
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'break_minutes',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-shift-tol`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Toleransi (mnt)
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-shift-tol`}
                                                                type="number"
                                                                min={0}
                                                                max={240}
                                                                placeholder="Default"
                                                                value={
                                                                    day.late_tolerance_minutes
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'late_tolerance_minutes',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <label
                                                            htmlFor={`day-${key}-shift-midnight`}
                                                            className="col-span-2 flex cursor-pointer items-center gap-2 pt-4 text-xs text-muted-foreground"
                                                        >
                                                            <Checkbox
                                                                id={`day-${key}-shift-midnight`}
                                                                checked={
                                                                    day.crosses_midnight
                                                                }
                                                                onCheckedChange={(
                                                                    checked,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'crosses_midnight',
                                                                        checked ===
                                                                            true,
                                                                    )
                                                                }
                                                            />
                                                            <span>
                                                                Lintas tengah
                                                                malam
                                                            </span>
                                                        </label>
                                                    </div>
                                                ) : null}

                                                {day.mode === 'flexi' ? (
                                                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:col-span-8">
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-earliest`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Check-in Awal
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-earliest`}
                                                                type="time"
                                                                value={
                                                                    day.earliest_check_in
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'earliest_check_in',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-latest`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Check-in Akhir
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-latest`}
                                                                type="time"
                                                                value={
                                                                    day.latest_check_in
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'latest_check_in',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-req-min`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Wajib (mnt/hari)
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-req-min`}
                                                                type="number"
                                                                min={60}
                                                                max={960}
                                                                value={
                                                                    day.required_daily_minutes
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'required_daily_minutes',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                        <div className="space-y-1">
                                                            <Label
                                                                htmlFor={`day-${key}-flexi-tol`}
                                                                className="text-xs text-muted-foreground"
                                                            >
                                                                Toleransi (mnt)
                                                            </Label>
                                                            <Input
                                                                id={`day-${key}-flexi-tol`}
                                                                type="number"
                                                                min={0}
                                                                max={240}
                                                                placeholder="Default"
                                                                value={
                                                                    day.late_tolerance_minutes
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateDayField(
                                                                        key,
                                                                        'late_tolerance_minutes',
                                                                        event
                                                                            .target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-9 text-xs tabular-nums"
                                                            />
                                                        </div>
                                                    </div>
                                                ) : null}
                                            </div>

                                            {dayErrors.length > 0 ? (
                                                <div className="space-y-0.5">
                                                    {dayErrors.map(
                                                        (message) => (
                                                            <InputError
                                                                key={message}
                                                                message={
                                                                    message
                                                                }
                                                            />
                                                        ),
                                                    )}
                                                </div>
                                            ) : null}
                                        </div>
                                    );
                                })}
                            </div>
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
                                {editingTemplate
                                    ? 'Simpan Perubahan'
                                    : 'Simpan Template'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deletingTemplate !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeletingTemplate(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Hapus Template Jadwal?</DialogTitle>
                        <DialogDescription>
                            Template{' '}
                            <strong className="font-semibold text-foreground">
                                {deletingTemplate?.name}
                            </strong>{' '}
                            ({deletingTemplate?.code}) akan dihapus secara
                            permanen. Aksi ini tidak dapat dibatalkan.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingTemplate(null)}
                            disabled={deleting}
                            className="min-h-11 sm:min-h-9"
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmDeleteTemplate}
                            disabled={deleting}
                            className="min-h-11 sm:min-h-9"
                        >
                            {deleting ? (
                                <Spinner className="mr-1.5 size-4" />
                            ) : null}
                            Hapus Template
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
