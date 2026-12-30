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
    destroy as destroyMemberScheduleRoute,
    store as assignMemberScheduleRoute,
} from '@/routes/tenant/schedules/roster/member-schedule';
import type {
    CurrentMemberScheduleInfo,
    DayIsoKey,
    RosterMemberInfo,
    RosterTemplateOption,
    ScheduleDayMode,
    WeeklyDayConfig,
    WeeklyDaysMap,
} from '@/types';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    member: RosterMemberInfo | null;
    currentSchedule: CurrentMemberScheduleInfo | null;
    weekStart: string;
    templateOptions: RosterTemplateOption[];
    defaultWeeklyDays: WeeklyDaysMap;
};

type CustomDayDraft = {
    mode: ScheduleDayMode;
    start_time: string;
    end_time: string;
    break_minutes: string;
    crosses_midnight: boolean;
    shift_code: string;
    earliest_check_in: string;
    latest_check_in: string;
    required_daily_minutes: string;
};

type WeeklyAssignFormState = {
    assignment_kind: 'template' | 'custom';
    work_schedule_id: string;
    effective_from: string;
    effective_to: string;
    notes: string;
    days: Record<DayIsoKey, CustomDayDraft>;
};

const DAYS: Array<{ key: DayIsoKey; label: string }> = [
    { key: '1', label: 'Senin' },
    { key: '2', label: 'Selasa' },
    { key: '3', label: 'Rabu' },
    { key: '4', label: 'Kamis' },
    { key: '5', label: 'Jumat' },
    { key: '6', label: 'Sabtu' },
    { key: '7', label: 'Minggu' },
];

function toDraft(config: WeeklyDayConfig | undefined): CustomDayDraft {
    return {
        mode: config?.mode ?? 'off',
        start_time: config?.start_time ?? '08:00',
        end_time: config?.end_time ?? '16:30',
        break_minutes: String(config?.break_minutes ?? 60),
        crosses_midnight: config?.crosses_midnight ?? false,
        shift_code: config?.shift_code ?? '',
        earliest_check_in: config?.earliest_check_in ?? '07:00',
        latest_check_in: config?.latest_check_in ?? '10:00',
        required_daily_minutes: String(config?.required_daily_minutes ?? 480),
    };
}

function buildDraftMap(
    source: WeeklyDaysMap,
): Record<DayIsoKey, CustomDayDraft> {
    return {
        '1': toDraft(source['1']),
        '2': toDraft(source['2']),
        '3': toDraft(source['3']),
        '4': toDraft(source['4']),
        '5': toDraft(source['5']),
        '6': toDraft(source['6']),
        '7': toDraft(source['7']),
    };
}

export function MemberWeeklyScheduleDialog({
    open,
    onOpenChange,
    member,
    currentSchedule,
    weekStart,
    templateOptions,
    defaultWeeklyDays,
}: Props) {
    const [canceling, setCanceling] = useState(false);

    const form = useForm<WeeklyAssignFormState>({
        assignment_kind: 'template',
        work_schedule_id:
            templateOptions.length > 0 ? String(templateOptions[0].id) : 'none',
        effective_from: weekStart,
        effective_to: '',
        notes: '',
        days: buildDraftMap(defaultWeeklyDays),
    });

    const formErrors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (!open || !member) {
            return;
        }

        const hasCustom = Boolean(currentSchedule?.has_custom_days);
        const fallbackTemplateId =
            currentSchedule?.work_schedule_id !== null &&
            currentSchedule?.work_schedule_id !== undefined
                ? String(currentSchedule.work_schedule_id)
                : templateOptions.length > 0
                  ? String(templateOptions[0].id)
                  : 'none';

        form.clearErrors();
        form.setData({
            assignment_kind:
                hasCustom || templateOptions.length === 0
                    ? 'custom'
                    : 'template',
            work_schedule_id: fallbackTemplateId,
            effective_from: weekStart,
            effective_to: '',
            notes: currentSchedule?.notes ?? '',
            days: buildDraftMap(
                currentSchedule?.custom_weekly_days_json ?? defaultWeeklyDays,
            ),
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, member?.id, weekStart]);

    function updateDay<K extends keyof CustomDayDraft>(
        dayKey: DayIsoKey,
        field: K,
        value: CustomDayDraft[K],
    ): void {
        form.setData('days', {
            ...form.data.days,
            [dayKey]: {
                ...form.data.days[dayKey],
                [field]: value,
            },
        });
    }

    function handleSubmit(event: React.FormEvent<HTMLFormElement>): void {
        event.preventDefault();
        if (!member) {
            return;
        }

        form.transform((data) => {
            const customPayload: Record<
                DayIsoKey,
                Record<string, unknown>
            > | null =
                data.assignment_kind === 'custom'
                    ? DAYS.reduce(
                          (acc, { key }) => {
                              const d = data.days[key];
                              acc[key] =
                                  d.mode === 'off'
                                      ? { is_working_day: false, mode: 'off' }
                                      : d.mode === 'flexi'
                                        ? {
                                              is_working_day: true,
                                              mode: 'flexi',
                                              earliest_check_in:
                                                  d.earliest_check_in || null,
                                              latest_check_in:
                                                  d.latest_check_in || null,
                                              required_daily_minutes: Number(
                                                  d.required_daily_minutes ||
                                                      480,
                                              ),
                                          }
                                        : {
                                              is_working_day: true,
                                              mode: d.mode,
                                              shift_code:
                                                  d.mode === 'shift' &&
                                                  d.shift_code.trim() !== ''
                                                      ? d.shift_code
                                                            .trim()
                                                            .toUpperCase()
                                                      : null,
                                              start_time: d.start_time || null,
                                              end_time: d.end_time || null,
                                              break_minutes: Number(
                                                  d.break_minutes || 0,
                                              ),
                                              crosses_midnight:
                                                  d.crosses_midnight,
                                          };

                              return acc;
                          },
                          {} as Record<DayIsoKey, Record<string, unknown>>,
                      )
                    : null;

            return {
                member_id: member.id,
                work_schedule_id:
                    data.assignment_kind === 'template' &&
                    data.work_schedule_id !== 'none'
                        ? Number(data.work_schedule_id)
                        : null,
                custom_weekly_days_json: customPayload,
                effective_from: data.effective_from,
                effective_to:
                    data.effective_to.trim() === '' ? null : data.effective_to,
                notes: data.notes.trim() === '' ? null : data.notes.trim(),
                week_start: weekStart,
            };
        });

        form.post(assignMemberScheduleRoute.url(), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    }

    function handleCancelCurrentSchedule(): void {
        if (!currentSchedule || canceling) {
            return;
        }

        setCanceling(true);
        router.delete(
            destroyMemberScheduleRoute.url(currentSchedule.id, {
                query: { week_start: weekStart },
            }),
            {
                preserveScroll: true,
                onSuccess: () => onOpenChange(false),
                onFinish: () => setCanceling(false),
            },
        );
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>Atur Jadwal Mingguan Pegawai</DialogTitle>
                    <DialogDescription>
                        {member ? (
                            <>
                                Tetapkan jadwal mingguan untuk{' '}
                                <strong className="font-semibold text-foreground">
                                    {member.name}
                                </strong>
                                . Jadwal terbuka sebelumnya akan ditutup
                                otomatis satu hari sebelum tanggal mulai berlaku
                                baru.
                            </>
                        ) : (
                            'Tetapkan template atau jadwal mingguan kustom untuk pegawai.'
                        )}
                    </DialogDescription>
                </DialogHeader>

                {currentSchedule ? (
                    <div className="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
                        Penetapan aktif saat ini:{' '}
                        <strong className="font-medium text-foreground">
                            {currentSchedule.work_schedule_name ??
                                'Jadwal Kustom 7 Hari'}
                        </strong>{' '}
                        (berlaku mulai{' '}
                        <span className="tabular-nums">
                            {currentSchedule.effective_from}
                        </span>
                        {currentSchedule.effective_to
                            ? ` s.d. ${currentSchedule.effective_to}`
                            : ''}
                        ). Membatalkan penetapan ini akan mengembalikan pegawai
                        ke jadwal sebelumnya atau jadwal bawaan unit/instansi.
                    </div>
                ) : null}

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="mws-kind">Sumber Jadwal</Label>
                            <Select
                                value={form.data.assignment_kind}
                                onValueChange={(value) =>
                                    form.setData(
                                        'assignment_kind',
                                        value as 'template' | 'custom',
                                    )
                                }
                            >
                                <SelectTrigger id="mws-kind">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        value="template"
                                        disabled={templateOptions.length === 0}
                                    >
                                        Gunakan Template Jadwal
                                    </SelectItem>
                                    <SelectItem value="custom">
                                        Jadwal Kustom 7 Hari
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="mws-from">Berlaku Mulai</Label>
                            <Input
                                id="mws-from"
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
                            <InputError message={formErrors.effective_from} />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="mws-to">Berakhir (Opsional)</Label>
                            <Input
                                id="mws-to"
                                type="date"
                                value={form.data.effective_to}
                                onChange={(event) =>
                                    form.setData(
                                        'effective_to',
                                        event.target.value,
                                    )
                                }
                                className="tabular-nums"
                            />
                            <InputError message={formErrors.effective_to} />
                        </div>
                    </div>

                    {form.data.assignment_kind === 'template' ? (
                        <div className="space-y-1.5">
                            <Label htmlFor="mws-template">
                                Pilih Template Jadwal
                            </Label>
                            <Select
                                value={form.data.work_schedule_id}
                                onValueChange={(value) =>
                                    form.setData('work_schedule_id', value)
                                }
                            >
                                <SelectTrigger id="mws-template">
                                    <SelectValue placeholder="Pilih template jadwal" />
                                </SelectTrigger>
                                <SelectContent>
                                    {templateOptions.map((tpl) => (
                                        <SelectItem
                                            key={tpl.id}
                                            value={String(tpl.id)}
                                        >
                                            {tpl.name} ({tpl.code})
                                            {tpl.is_default ? ' - Default' : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={formErrors.work_schedule_id} />
                        </div>
                    ) : (
                        <div className="divide-y divide-border rounded-lg border border-border">
                            {DAYS.map(({ key, label }) => {
                                const day = form.data.days[key];

                                return (
                                    <div
                                        key={key}
                                        className="grid grid-cols-1 gap-2.5 p-3 sm:grid-cols-12 sm:items-end"
                                    >
                                        <div className="text-xs font-medium text-foreground sm:col-span-2">
                                            {label}
                                        </div>
                                        <div className="sm:col-span-3">
                                            <Select
                                                value={day.mode}
                                                onValueChange={(val) =>
                                                    updateDay(
                                                        key,
                                                        'mode',
                                                        val as ScheduleDayMode,
                                                    )
                                                }
                                            >
                                                <SelectTrigger
                                                    aria-label={`Mode hari ${label}`}
                                                    className="h-8 text-xs"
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
                                            <div className="text-xs text-muted-foreground sm:col-span-7">
                                                Libur mingguan
                                            </div>
                                        ) : day.mode === 'flexi' ? (
                                            <div className="grid grid-cols-3 gap-2 sm:col-span-7">
                                                <Input
                                                    aria-label={`Awal flexi ${label}`}
                                                    type="time"
                                                    value={
                                                        day.earliest_check_in
                                                    }
                                                    onChange={(event) =>
                                                        updateDay(
                                                            key,
                                                            'earliest_check_in',
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="h-8 text-xs tabular-nums"
                                                />
                                                <Input
                                                    aria-label={`Akhir flexi ${label}`}
                                                    type="time"
                                                    value={day.latest_check_in}
                                                    onChange={(event) =>
                                                        updateDay(
                                                            key,
                                                            'latest_check_in',
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="h-8 text-xs tabular-nums"
                                                />
                                                <Input
                                                    aria-label={`Menit wajib ${label}`}
                                                    type="number"
                                                    min={60}
                                                    max={960}
                                                    value={
                                                        day.required_daily_minutes
                                                    }
                                                    onChange={(event) =>
                                                        updateDay(
                                                            key,
                                                            'required_daily_minutes',
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="h-8 text-xs tabular-nums"
                                                />
                                            </div>
                                        ) : (
                                            <div className="grid grid-cols-3 gap-2 sm:col-span-7">
                                                <Input
                                                    aria-label={`Jam masuk ${label}`}
                                                    type="time"
                                                    value={day.start_time}
                                                    onChange={(event) =>
                                                        updateDay(
                                                            key,
                                                            'start_time',
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="h-8 text-xs tabular-nums"
                                                />
                                                <Input
                                                    aria-label={`Jam pulang ${label}`}
                                                    type="time"
                                                    value={day.end_time}
                                                    onChange={(event) =>
                                                        updateDay(
                                                            key,
                                                            'end_time',
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="h-8 text-xs tabular-nums"
                                                />
                                                <label
                                                    htmlFor={`mws-mid-${key}`}
                                                    className="flex cursor-pointer items-center gap-1.5 text-[11px] text-muted-foreground"
                                                >
                                                    <Checkbox
                                                        id={`mws-mid-${key}`}
                                                        checked={
                                                            day.crosses_midnight
                                                        }
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            updateDay(
                                                                key,
                                                                'crosses_midnight',
                                                                checked ===
                                                                    true,
                                                            )
                                                        }
                                                    />
                                                    <span>Lintas hari</span>
                                                </label>
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}

                    <div className="space-y-1.5">
                        <Label htmlFor="mws-notes">Catatan (Opsional)</Label>
                        <Input
                            id="mws-notes"
                            value={form.data.notes}
                            onChange={(event) =>
                                form.setData('notes', event.target.value)
                            }
                            placeholder="Contoh: Penyesuaian jam layanan semester genap"
                        />
                        <InputError message={formErrors.notes} />
                    </div>

                    <DialogFooter className="flex-col gap-2 sm:flex-row sm:justify-between">
                        <div>
                            {currentSchedule ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={handleCancelCurrentSchedule}
                                    disabled={canceling || form.processing}
                                    className="min-h-11 w-full text-destructive hover:text-destructive sm:min-h-9 sm:w-auto"
                                >
                                    {canceling ? (
                                        <Spinner className="mr-1.5 size-4" />
                                    ) : (
                                        <RotateCcw
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                    )}
                                    Batalkan Jadwal Mingguan
                                </Button>
                            ) : null}
                        </div>

                        <div className="flex flex-col-reverse gap-2 sm:flex-row">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                                disabled={form.processing || canceling}
                                className="min-h-11 sm:min-h-9"
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={form.processing || canceling}
                                className="min-h-11 sm:min-h-9"
                            >
                                {form.processing ? (
                                    <Spinner className="mr-1.5 size-4" />
                                ) : null}
                                Simpan Jadwal Mingguan
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
