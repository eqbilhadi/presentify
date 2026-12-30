import { useForm } from '@inertiajs/react';
import { AlertCircle, Download, Upload } from 'lucide-react';
import { useEffect } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import {
    bulkAssign as bulkAssignRoute,
    copyPreviousWeek as copyPreviousWeekRoute,
    exportMethod as exportRosterCsvRoute,
    importMethod as importRosterCsvRoute,
} from '@/routes/tenant/schedules/roster';
import type {
    RosterImportResult,
    RosterMemberInfo,
    RosterShiftOption,
    RosterTemplateOption,
    ScheduleOverrideType,
} from '@/types';

type BulkAssignDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    members: RosterMemberInfo[];
    weekStart: string;
    weekEnd: string;
    templateOptions: RosterTemplateOption[];
    shiftOptions: RosterShiftOption[];
};

type BulkFormState = {
    mode: 'weekly_template' | 'date_override' | 'clear_override';
    member_ids: number[];
    work_schedule_id: string;
    effective_from: string;
    date_from: string;
    date_to: string;
    override_type: ScheduleOverrideType;
    shift_code: string;
    start_time: string;
    end_time: string;
    break_minutes: string;
    crosses_midnight: boolean;
    reason: string;
};

export function RosterBulkAssignDialog({
    open,
    onOpenChange,
    members,
    weekStart,
    weekEnd,
    templateOptions,
    shiftOptions,
}: BulkAssignDialogProps) {
    const form = useForm<BulkFormState>({
        mode: templateOptions.length > 0 ? 'weekly_template' : 'date_override',
        member_ids: [],
        work_schedule_id:
            templateOptions.length > 0 ? String(templateOptions[0].id) : 'none',
        effective_from: weekStart,
        date_from: weekStart,
        date_to: weekEnd,
        override_type: 'working',
        shift_code: shiftOptions[0]?.code ?? '',
        start_time: '08:00',
        end_time: '16:30',
        break_minutes: '60',
        crosses_midnight: false,
        reason: '',
    });

    const formErrors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (!open) {
            return;
        }
        form.clearErrors();
        form.setData((prev) => ({
            ...prev,
            effective_from: weekStart,
            date_from: weekStart,
            date_to: weekEnd,
            work_schedule_id:
                templateOptions.length > 0
                    ? String(templateOptions[0].id)
                    : 'none',
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, weekStart, weekEnd]);

    function toggleMember(memberId: number): void {
        const exists = form.data.member_ids.includes(memberId);
        form.setData(
            'member_ids',
            exists
                ? form.data.member_ids.filter((id) => id !== memberId)
                : [...form.data.member_ids, memberId],
        );
    }

    function handleSelectAll(): void {
        form.setData(
            'member_ids',
            members.map((item) => item.id),
        );
    }

    function handleClearAll(): void {
        form.setData('member_ids', []);
    }

    function handleSubmit(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();

        form.transform((data) => {
            if (data.mode === 'clear_override') {
                return {
                    mode: 'clear_override',
                    member_ids: data.member_ids,
                    date_from: data.date_from,
                    date_to: data.date_to,
                    week_start: weekStart,
                };
            }

            if (data.mode === 'weekly_template') {
                return {
                    mode: 'weekly_template',
                    member_ids: data.member_ids,
                    work_schedule_id:
                        data.work_schedule_id === 'none'
                            ? null
                            : Number(data.work_schedule_id),
                    effective_from: data.effective_from,
                    notes: data.reason.trim() === '' ? null : data.reason,
                    week_start: weekStart,
                };
            }

            return {
                mode: 'date_override',
                member_ids: data.member_ids,
                date_from: data.date_from,
                date_to: data.date_to,
                override_type: data.override_type,
                shift_code:
                    data.override_type === 'shift' &&
                    data.shift_code.trim() !== ''
                        ? data.shift_code.trim().toUpperCase()
                        : null,
                start_time:
                    data.override_type === 'off'
                        ? null
                        : data.start_time || null,
                end_time:
                    data.override_type === 'off' ? null : data.end_time || null,
                break_minutes:
                    data.override_type === 'off'
                        ? 0
                        : Number(data.break_minutes || 0),
                crosses_midnight:
                    data.override_type === 'off'
                        ? false
                        : data.crosses_midnight,
                reason: data.reason.trim() === '' ? null : data.reason,
                week_start: weekStart,
            };
        });

        form.post(bulkAssignRoute.url(), {
            preserveScroll: true,
            onSuccess: () => {
                form.setData('member_ids', []);
                onOpenChange(false);
            },
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Penetapan Massal (Bulk Assign)</DialogTitle>
                    <DialogDescription>
                        Tetapkan template jadwal mingguan atau roster rentang
                        tanggal ke banyak pegawai sekaligus dalam satu transaksi
                        atomik.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="bulk-mode">Mode Penetapan</Label>
                        <Select
                            value={form.data.mode}
                            onValueChange={(value) =>
                                form.setData(
                                    'mode',
                                    value as
                                        | 'weekly_template'
                                        | 'date_override'
                                        | 'clear_override',
                                )
                            }
                        >
                            <SelectTrigger id="bulk-mode">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    value="weekly_template"
                                    disabled={templateOptions.length === 0}
                                >
                                    Tetapkan Template Jadwal Mingguan
                                </SelectItem>
                                <SelectItem value="date_override">
                                    Tetapkan Roster Rentang Tanggal
                                </SelectItem>
                                <SelectItem value="clear_override">
                                    Batalkan / Reset Roster Rentang Tanggal
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            <Label className="text-xs text-muted-foreground">
                                Pilih Pegawai ({form.data.member_ids.length} /{' '}
                                {members.length} dipilih)
                            </Label>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={handleSelectAll}
                                    className="h-7 px-2 text-xs"
                                >
                                    Pilih Semua
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={handleClearAll}
                                    className="h-7 px-2 text-xs"
                                >
                                    Kosongkan
                                </Button>
                            </div>
                        </div>

                        <div className="max-h-44 divide-y divide-border overflow-y-auto rounded-md border border-border">
                            {members.map((item) => {
                                const checked = form.data.member_ids.includes(
                                    item.id,
                                );

                                return (
                                    <label
                                        key={item.id}
                                        htmlFor={`bulk-m-${item.id}`}
                                        className="flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-xs hover:bg-muted/30"
                                    >
                                        <span className="flex items-center gap-2.5">
                                            <Checkbox
                                                id={`bulk-m-${item.id}`}
                                                checked={checked}
                                                onCheckedChange={() =>
                                                    toggleMember(item.id)
                                                }
                                            />
                                            <span className="font-medium text-foreground">
                                                {item.name}
                                            </span>
                                            {item.nip ? (
                                                <span className="font-mono text-[11px] text-muted-foreground">
                                                    {item.nip}
                                                </span>
                                            ) : null}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {item.unit_name ?? '-'}
                                        </span>
                                    </label>
                                );
                            })}
                        </div>
                        <InputError message={formErrors.member_ids} />
                    </div>

                    {form.data.mode === 'clear_override' ? (
                        <div className="space-y-3">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="bulk-clear-from">
                                        Dari Tanggal
                                    </Label>
                                    <Input
                                        id="bulk-clear-from"
                                        type="date"
                                        value={form.data.date_from}
                                        onChange={(event) =>
                                            form.setData(
                                                'date_from',
                                                event.target.value,
                                            )
                                        }
                                        className="tabular-nums"
                                        required
                                    />
                                    <InputError
                                        message={formErrors.date_from}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="bulk-clear-to">
                                        Sampai Tanggal
                                    </Label>
                                    <Input
                                        id="bulk-clear-to"
                                        type="date"
                                        value={form.data.date_to}
                                        onChange={(event) =>
                                            form.setData(
                                                'date_to',
                                                event.target.value,
                                            )
                                        }
                                        className="tabular-nums"
                                        required
                                    />
                                    <InputError message={formErrors.date_to} />
                                </div>
                            </div>
                            <p className="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
                                Seluruh roster tanggal khusus (override) bagi
                                pegawai terpilih dalam rentang tanggal ini akan
                                dihapus sehingga kembali mengikuti jadwal bawaan
                                (template individu, unit, hari libur, atau
                                kebijakan).
                            </p>
                        </div>
                    ) : form.data.mode === 'weekly_template' ? (
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="bulk-tpl">
                                    Template Jadwal
                                </Label>
                                <Select
                                    value={form.data.work_schedule_id}
                                    onValueChange={(value) =>
                                        form.setData('work_schedule_id', value)
                                    }
                                >
                                    <SelectTrigger id="bulk-tpl">
                                        <SelectValue placeholder="Pilih template" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {templateOptions.map((tpl) => (
                                            <SelectItem
                                                key={tpl.id}
                                                value={String(tpl.id)}
                                            >
                                                {tpl.name} ({tpl.code})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError
                                    message={formErrors.work_schedule_id}
                                />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="bulk-eff-from">
                                    Berlaku Mulai
                                </Label>
                                <Input
                                    id="bulk-eff-from"
                                    type="date"
                                    value={form.data.effective_from}
                                    onChange={(event) =>
                                        form.setData(
                                            'effective_from',
                                            event.target.value,
                                        )
                                    }
                                    className="tabular-nums"
                                    required
                                />
                                <InputError
                                    message={formErrors.effective_from}
                                />
                            </div>
                        </div>
                    ) : (
                        <div className="space-y-3">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <div className="space-y-1.5">
                                    <Label htmlFor="bulk-date-from">
                                        Dari Tanggal
                                    </Label>
                                    <Input
                                        id="bulk-date-from"
                                        type="date"
                                        value={form.data.date_from}
                                        onChange={(event) =>
                                            form.setData(
                                                'date_from',
                                                event.target.value,
                                            )
                                        }
                                        className="tabular-nums"
                                        required
                                    />
                                    <InputError
                                        message={formErrors.date_from}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="bulk-date-to">
                                        Sampai Tanggal
                                    </Label>
                                    <Input
                                        id="bulk-date-to"
                                        type="date"
                                        value={form.data.date_to}
                                        onChange={(event) =>
                                            form.setData(
                                                'date_to',
                                                event.target.value,
                                            )
                                        }
                                        className="tabular-nums"
                                        required
                                    />
                                    <InputError message={formErrors.date_to} />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="bulk-ovr-type">
                                        Tipe Roster
                                    </Label>
                                    <Select
                                        value={form.data.override_type}
                                        onValueChange={(value) =>
                                            form.setData(
                                                'override_type',
                                                value as ScheduleOverrideType,
                                            )
                                        }
                                    >
                                        <SelectTrigger id="bulk-ovr-type">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="working">
                                                Kerja Reguler
                                            </SelectItem>
                                            <SelectItem value="shift">
                                                Shift
                                            </SelectItem>
                                            <SelectItem value="off">
                                                Libur (Off)
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            {form.data.override_type === 'shift' ? (
                                <div className="space-y-1.5">
                                    <Label htmlFor="bulk-shift">
                                        Kode Shift
                                    </Label>
                                    {shiftOptions.length > 0 ? (
                                        <Select
                                            value={form.data.shift_code}
                                            onValueChange={(code) => {
                                                const found = shiftOptions.find(
                                                    (item) =>
                                                        item.code === code,
                                                );
                                                form.setData((prev) => ({
                                                    ...prev,
                                                    shift_code: code,
                                                    start_time: found
                                                        ? found.start_time
                                                        : prev.start_time,
                                                    end_time: found
                                                        ? found.end_time
                                                        : prev.end_time,
                                                    crosses_midnight: found
                                                        ? found.crosses_midnight
                                                        : prev.crosses_midnight,
                                                }));
                                            }}
                                        >
                                            <SelectTrigger id="bulk-shift">
                                                <SelectValue placeholder="Pilih kode shift" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {shiftOptions.map((shift) => (
                                                    <SelectItem
                                                        key={shift.code}
                                                        value={shift.code}
                                                    >
                                                        {shift.code} (
                                                        {shift.start_time}-
                                                        {shift.end_time})
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    ) : (
                                        <Input
                                            id="bulk-shift"
                                            value={form.data.shift_code}
                                            onChange={(event) =>
                                                form.setData(
                                                    'shift_code',
                                                    event.target.value.toUpperCase(),
                                                )
                                            }
                                            placeholder="PAGI / MALAM"
                                            className="font-mono uppercase"
                                        />
                                    )}
                                    <InputError
                                        message={formErrors.shift_code}
                                    />
                                </div>
                            ) : null}

                            {form.data.override_type !== 'off' ? (
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="bulk-start">
                                            Jam Masuk
                                        </Label>
                                        <Input
                                            id="bulk-start"
                                            type="time"
                                            value={form.data.start_time}
                                            onChange={(event) =>
                                                form.setData(
                                                    'start_time',
                                                    event.target.value,
                                                )
                                            }
                                            className="tabular-nums"
                                        />
                                        <InputError
                                            message={formErrors.start_time}
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="bulk-end">
                                            Jam Pulang
                                        </Label>
                                        <Input
                                            id="bulk-end"
                                            type="time"
                                            value={form.data.end_time}
                                            onChange={(event) =>
                                                form.setData(
                                                    'end_time',
                                                    event.target.value,
                                                )
                                            }
                                            className="tabular-nums"
                                        />
                                        <InputError
                                            message={formErrors.end_time}
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="bulk-break">
                                            Istirahat (mnt)
                                        </Label>
                                        <Input
                                            id="bulk-break"
                                            type="number"
                                            min={0}
                                            max={360}
                                            value={form.data.break_minutes}
                                            onChange={(event) =>
                                                form.setData(
                                                    'break_minutes',
                                                    event.target.value,
                                                )
                                            }
                                            className="tabular-nums"
                                        />
                                    </div>
                                </div>
                            ) : null}
                        </div>
                    )}

                    {form.data.mode !== 'clear_override' ? (
                        <div className="space-y-1.5">
                            <Label htmlFor="bulk-reason">
                                Catatan / Alasan (Opsional)
                            </Label>
                            <Input
                                id="bulk-reason"
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                                placeholder="Catatan penetapan massal"
                            />
                        </div>
                    ) : null}

                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                            disabled={form.processing}
                            className="min-h-11 sm:min-h-9"
                        >
                            Batal
                        </Button>
                        <Button
                            type="submit"
                            variant={
                                form.data.mode === 'clear_override'
                                    ? 'destructive'
                                    : 'default'
                            }
                            disabled={
                                form.processing ||
                                form.data.member_ids.length === 0
                            }
                            className="min-h-11 sm:min-h-9"
                        >
                            {form.processing ? (
                                <Spinner className="mr-1.5 size-4" />
                            ) : null}
                            {form.data.mode === 'clear_override'
                                ? `Batalkan Roster (${form.data.member_ids.length} Pegawai)`
                                : `Terapkan ke ${form.data.member_ids.length} Pegawai`}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

type CopyPreviousWeekDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    previousWeekStart: string;
    weekStart: string;
    activeUnitId: string;
};

export function RosterCopyPreviousWeekDialog({
    open,
    onOpenChange,
    previousWeekStart,
    weekStart,
    activeUnitId,
}: CopyPreviousWeekDialogProps) {
    const form = useForm({
        week_start: weekStart,
        unit_id: activeUnitId === 'all' ? null : Number(activeUnitId),
        overwrite_existing: false,
    });

    useEffect(() => {
        if (!open) {
            return;
        }
        form.setData({
            week_start: weekStart,
            unit_id: activeUnitId === 'all' ? null : Number(activeUnitId),
            overwrite_existing: false,
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, weekStart, activeUnitId]);

    function handleSubmit(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();
        form.post(copyPreviousWeekRoute.url(), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Salin Roster Minggu Sebelumnya</DialogTitle>
                    <DialogDescription>
                        Menyalin seluruh roster tanggal khusus dari minggu{' '}
                        <strong className="font-semibold text-foreground tabular-nums">
                            {previousWeekStart}
                        </strong>{' '}
                        ke minggu{' '}
                        <strong className="font-semibold text-foreground tabular-nums">
                            {weekStart}
                        </strong>{' '}
                        untuk pegawai dalam cakupan aktif.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={handleSubmit} className="space-y-4">
                    <label
                        htmlFor="copy-overwrite"
                        className="flex cursor-pointer items-start gap-2.5 rounded-md border border-border bg-muted/20 px-3.5 py-2.5 text-sm text-foreground"
                    >
                        <Checkbox
                            id="copy-overwrite"
                            checked={form.data.overwrite_existing}
                            onCheckedChange={(checked) =>
                                form.setData(
                                    'overwrite_existing',
                                    checked === true,
                                )
                            }
                            className="mt-0.5"
                        />
                        <div>
                            <span className="font-medium">
                                Timpa roster yang sudah ada
                            </span>
                            <p className="text-xs text-muted-foreground">
                                Jika tidak dicentang, tanggal yang sudah
                                memiliki roster di minggu target tidak akan
                                ditimpa.
                            </p>
                        </div>
                    </label>

                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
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
                            Salin Roster
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

type ImportCsvDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    weekStart: string;
    importResult: RosterImportResult | null;
    onClearImportResult: () => void;
};

export function RosterImportCsvDialog({
    open,
    onOpenChange,
    weekStart,
    importResult,
    onClearImportResult,
}: ImportCsvDialogProps) {
    const form = useForm<{ file: File | null; week_start: string }>({
        file: null,
        week_start: weekStart,
    });

    const formErrors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (!open) {
            return;
        }
        form.clearErrors();
        form.setData('week_start', weekStart);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, weekStart]);

    function handleSubmit(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();
        onClearImportResult();

        form.post(importRosterCsvRoute.url(), {
            forceFormData: true,
            preserveScroll: true,
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Impor Roster Mingguan (CSV)</DialogTitle>
                    <DialogDescription>
                        Unggah berkas CSV berkolom <code>nip</code>,{' '}
                        <code>schedule_date</code>, dan{' '}
                        <code>override_type</code> (<code>working</code> /{' '}
                        <code>shift</code> / <code>off</code>). Jika ada satu
                        baris tidak valid, seluruh impor dibatalkan agar data
                        tetap konsisten.
                    </DialogDescription>
                </DialogHeader>

                <div className="flex items-center justify-between rounded-md border border-border bg-muted/20 px-3.5 py-2.5 text-xs">
                    <span className="text-muted-foreground">
                        Butuh format kolom yang sesuai?
                    </span>
                    <Button asChild variant="outline" size="sm" className="h-8">
                        <a
                            href={exportRosterCsvRoute.url({
                                query: { template: 1, week_start: weekStart },
                            })}
                        >
                            <Download
                                className="mr-1.5 size-3.5"
                                aria-hidden="true"
                            />
                            Unduh Template CSV
                        </a>
                    </Button>
                </div>

                {importResult && importResult.errors.length > 0 ? (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertTitle>
                            Impor dibatalkan ({importResult.errors.length} baris
                            bermasalah)
                        </AlertTitle>
                        <AlertDescription>
                            <ul className="mt-1.5 max-h-40 space-y-1 overflow-y-auto text-xs">
                                {importResult.errors.map((err, idx) => (
                                    <li
                                        key={`${err.row}-${idx}`}
                                        className="tabular-nums"
                                    >
                                        <strong>Baris #{err.row}:</strong>{' '}
                                        {err.message}
                                    </li>
                                ))}
                            </ul>
                        </AlertDescription>
                    </Alert>
                ) : null}

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="roster-csv-file">Berkas CSV</Label>
                        <Input
                            id="roster-csv-file"
                            type="file"
                            accept=".csv,.txt,text/csv"
                            onChange={(event) => {
                                const file = event.target.files?.[0] ?? null;
                                form.setData('file', file);
                            }}
                            required
                        />
                        <InputError message={formErrors.file} />
                    </div>

                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                            disabled={form.processing}
                            className="min-h-11 sm:min-h-9"
                        >
                            Tutup
                        </Button>
                        <Button
                            type="submit"
                            disabled={form.processing || !form.data.file}
                            className="min-h-11 sm:min-h-9"
                        >
                            {form.processing ? (
                                <Spinner className="mr-1.5 size-4" />
                            ) : (
                                <Upload
                                    className="mr-1.5 size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Unggah & Impor
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
