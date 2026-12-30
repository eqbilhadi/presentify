import { router, useForm } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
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
    destroy as destroyOverrideRoute,
    upsert as upsertOverrideRoute,
} from '@/routes/tenant/schedules/roster/overrides';
import type {
    ResolvedDayScheduleItem,
    RosterMemberInfo,
    RosterShiftOption,
    ScheduleOverrideType,
} from '@/types';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    member: RosterMemberInfo | null;
    cell: ResolvedDayScheduleItem | null;
    weekStart: string;
    shiftOptions: RosterShiftOption[];
};

type OverrideFormState = {
    member_id: number;
    schedule_date: string;
    override_type: ScheduleOverrideType;
    shift_code: string;
    start_time: string;
    end_time: string;
    break_minutes: string;
    crosses_midnight: boolean;
    reason: string;
    week_start: string;
};

function formatLongDate(dateString: string): string {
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

export function RosterOverrideDialog({
    open,
    onOpenChange,
    member,
    cell,
    weekStart,
    shiftOptions,
}: Props) {
    const [resetting, setResetting] = useState(false);

    const form = useForm<OverrideFormState>({
        member_id: member?.id ?? 0,
        schedule_date: cell?.date ?? '',
        override_type: 'working',
        shift_code: '',
        start_time: '08:00',
        end_time: '16:30',
        break_minutes: '60',
        crosses_midnight: false,
        reason: '',
        week_start: weekStart,
    });

    const formErrors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (!open || !member || !cell) {
            return;
        }

        const initialType: ScheduleOverrideType = !cell.is_working_day
            ? 'off'
            : cell.work_pattern === 'shift'
              ? 'shift'
              : 'working';

        form.clearErrors();
        form.setData({
            member_id: member.id,
            schedule_date: cell.date,
            override_type: initialType,
            shift_code: cell.shift_code ?? '',
            start_time: cell.start_time ?? '08:00',
            end_time: cell.end_time ?? '16:30',
            break_minutes: String(cell.break_minutes ?? 60),
            crosses_midnight: cell.crosses_midnight,
            reason: cell.override_reason ?? '',
            week_start: weekStart,
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, member?.id, cell?.date, weekStart]);

    function handleSelectShift(code: string): void {
        if (code === '__custom__') {
            form.setData('shift_code', '');

            return;
        }

        const match = shiftOptions.find((item) => item.code === code);
        form.setData((prev) => ({
            ...prev,
            shift_code: code,
            start_time: match ? match.start_time : prev.start_time,
            end_time: match ? match.end_time : prev.end_time,
            crosses_midnight: match
                ? match.crosses_midnight
                : prev.crosses_midnight,
        }));
    }

    function handleSubmit(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();

        form.transform((data) => ({
            member_id: data.member_id,
            schedule_date: data.schedule_date,
            override_type: data.override_type,
            shift_code:
                data.override_type === 'shift' && data.shift_code.trim() !== ''
                    ? data.shift_code.trim().toUpperCase()
                    : null,
            start_time:
                data.override_type === 'off'
                    ? null
                    : data.start_time.trim() || null,
            end_time:
                data.override_type === 'off'
                    ? null
                    : data.end_time.trim() || null,
            break_minutes:
                data.override_type === 'off'
                    ? 0
                    : Number(data.break_minutes || 0),
            crosses_midnight:
                data.override_type === 'off' ? false : data.crosses_midnight,
            reason: data.reason.trim() === '' ? null : data.reason.trim(),
            week_start: data.week_start,
        }));

        form.post(upsertOverrideRoute.url(), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    }

    function handleResetOverride(): void {
        if (!cell?.override_id || resetting) {
            return;
        }

        setResetting(true);
        router.delete(
            destroyOverrideRoute.url(cell.override_id, {
                query: { week_start: weekStart },
            }),
            {
                preserveScroll: true,
                onSuccess: () => onOpenChange(false),
                onFinish: () => setResetting(false),
            },
        );
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Atur Roster Tanggal</DialogTitle>
                    <DialogDescription>
                        {member ? (
                            <>
                                <strong className="font-semibold text-foreground">
                                    {member.name}
                                </strong>
                                {cell ? ` (${formatLongDate(cell.date)})` : ''}
                            </>
                        ) : (
                            'Sesuaikan jadwal kerja atau libur khusus pada tanggal ini.'
                        )}
                    </DialogDescription>
                </DialogHeader>

                {cell?.is_holiday ? (
                    <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200">
                        Tanggal ini tercatat sebagai hari libur (
                        <strong>{cell.holiday_name ?? 'Hari Libur'}</strong>).
                        Menyimpan roster bertipe <strong>Kerja Reguler</strong>{' '}
                        atau <strong>Shift</strong> akan menimpa hari libur
                        khusus untuk pegawai ini.
                    </div>
                ) : null}

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="ovr-type">Tipe Roster</Label>
                        <Select
                            value={form.data.override_type}
                            onValueChange={(value) => {
                                const nextType = value as ScheduleOverrideType;
                                form.setData('override_type', nextType);
                                if (
                                    nextType === 'shift' &&
                                    form.data.shift_code === '' &&
                                    shiftOptions.length > 0
                                ) {
                                    handleSelectShift(shiftOptions[0].code);
                                }
                            }}
                        >
                            <SelectTrigger id="ovr-type">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="working">
                                    Kerja Reguler (Jam Khusus)
                                </SelectItem>
                                <SelectItem value="shift">
                                    Shift Khusus
                                </SelectItem>
                                <SelectItem value="off">Libur (Off)</SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError message={formErrors.override_type} />
                    </div>

                    {form.data.override_type === 'shift' ? (
                        <div className="space-y-1.5">
                            <Label htmlFor="ovr-shift">Kode Shift</Label>
                            {shiftOptions.length > 0 ? (
                                <Select
                                    value={
                                        shiftOptions.some(
                                            (item) =>
                                                item.code ===
                                                form.data.shift_code,
                                        )
                                            ? form.data.shift_code
                                            : '__custom__'
                                    }
                                    onValueChange={handleSelectShift}
                                >
                                    <SelectTrigger id="ovr-shift">
                                        <SelectValue placeholder="Pilih shift" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {shiftOptions.map((shift) => (
                                            <SelectItem
                                                key={shift.code}
                                                value={shift.code}
                                            >
                                                {shift.code} ({shift.start_time}
                                                -{shift.end_time}
                                                {shift.crosses_midnight
                                                    ? ' +1'
                                                    : ''}
                                                )
                                            </SelectItem>
                                        ))}
                                        <SelectItem value="__custom__">
                                            Jam shift kustom
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            ) : (
                                <Input
                                    id="ovr-shift"
                                    value={form.data.shift_code}
                                    onChange={(event) =>
                                        form.setData(
                                            'shift_code',
                                            event.target.value.toUpperCase(),
                                        )
                                    }
                                    placeholder="Contoh: PAGI / MALAM"
                                    className="font-mono uppercase"
                                />
                            )}
                            <InputError message={formErrors.shift_code} />
                        </div>
                    ) : null}

                    {form.data.override_type !== 'off' ? (
                        <>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <div className="space-y-1.5">
                                    <Label htmlFor="ovr-start">Jam Masuk</Label>
                                    <Input
                                        id="ovr-start"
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
                                    <Label htmlFor="ovr-end">Jam Pulang</Label>
                                    <Input
                                        id="ovr-end"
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
                                    <InputError message={formErrors.end_time} />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="ovr-break">
                                        Istirahat (mnt)
                                    </Label>
                                    <Input
                                        id="ovr-break"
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
                                    <InputError
                                        message={formErrors.break_minutes}
                                    />
                                </div>
                            </div>

                            <label
                                htmlFor="ovr-midnight"
                                className="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground"
                            >
                                <Checkbox
                                    id="ovr-midnight"
                                    checked={form.data.crosses_midnight}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'crosses_midnight',
                                            checked === true,
                                        )
                                    }
                                />
                                <span>
                                    Shift lintas tengah malam (pulang keesokan
                                    hari)
                                </span>
                            </label>
                        </>
                    ) : (
                        <p className="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
                            Pegawai akan dijadwalkan libur (off) pada tanggal
                            ini dan tidak ditandai alpa otomatis.
                        </p>
                    )}

                    <div className="space-y-1.5">
                        <Label htmlFor="ovr-reason">
                            Alasan / Catatan (Opsional)
                        </Label>
                        <Input
                            id="ovr-reason"
                            value={form.data.reason}
                            onChange={(event) =>
                                form.setData('reason', event.target.value)
                            }
                            placeholder="Contoh: Piket akhir pekan, tukar shift"
                        />
                        <InputError message={formErrors.reason} />
                    </div>

                    <DialogFooter className="flex-col gap-2 sm:flex-row sm:justify-between">
                        <div>
                            {cell?.override_id !== null &&
                            cell?.override_id !== undefined ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={handleResetOverride}
                                    disabled={resetting || form.processing}
                                    className="min-h-11 w-full text-destructive hover:text-destructive sm:min-h-9 sm:w-auto"
                                >
                                    {resetting ? (
                                        <Spinner className="mr-1.5 size-4" />
                                    ) : (
                                        <RotateCcw
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                    )}
                                    Reset ke Jadwal Bawaan
                                </Button>
                            ) : null}
                        </div>

                        <div className="flex flex-col-reverse gap-2 sm:flex-row">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                                disabled={form.processing || resetting}
                                className="min-h-11 sm:min-h-9"
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={form.processing || resetting}
                                className="min-h-11 sm:min-h-9"
                            >
                                {form.processing ? (
                                    <Spinner className="mr-1.5 size-4" />
                                ) : null}
                                Simpan Roster
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
