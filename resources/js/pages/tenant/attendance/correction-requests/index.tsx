import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Ban,
    CheckCircle2,
    Clock,
    FileText,
    Plus,
    Search,
    XCircle,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
    cancel as cancelCorrectionRoute,
    index as correctionIndexRoute,
    store as storeCorrectionRoute,
} from '@/routes/tenant/attendance-corrections';
import type {
    ApprovalStepStatus,
    AttendanceCorrectionRequestItem,
    AttendanceCorrectionSummary,
    AttendanceCorrectionType,
    AttendanceCorrectionTypeOption,
    CurrentMemberContext,
    LeaveRequestStatus,
    ResolvedWorkflowPreview,
} from '@/types';

type Props = {
    currentMember: CurrentMemberContext | null;
    correctionRequests: AttendanceCorrectionRequestItem[];
    summary: AttendanceCorrectionSummary;
    resolvedWorkflow: ResolvedWorkflowPreview | null;
    correctionTypeOptions: AttendanceCorrectionTypeOption[];
    filters: {
        status: string;
        search: string;
    };
};

const CORRECTION_TYPE_LABELS: Record<AttendanceCorrectionType, string> = {
    missed_check_in: 'Lupa Check-In',
    missed_check_out: 'Lupa Check-Out',
    time_adjustment: 'Perbaikan Jam Masuk / Pulang',
    status_correction: 'Perbaikan Status Kehadiran',
};

const STATUS_META: Record<
    LeaveRequestStatus,
    { label: string; className: string }
> = {
    draft: {
        label: 'Draf',
        className: 'border-border bg-muted text-muted-foreground',
    },
    pending: {
        label: 'Menunggu',
        className:
            'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
    },
    approved: {
        label: 'Disetujui',
        className:
            'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
    rejected: {
        label: 'Ditolak',
        className:
            'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    },
    cancelled: {
        label: 'Dibatalkan',
        className: 'border-border bg-muted text-muted-foreground',
    },
};

const STEP_STATUS_LABELS: Record<ApprovalStepStatus, string> = {
    pending: 'Menunggu',
    approved: 'Disetujui',
    rejected: 'Ditolak',
    skipped: 'Dilewati',
    cancelled: 'Dibatalkan',
};

function formatDateLabel(dateString: string): string {
    const date = new Date(`${dateString}T00:00:00`);
    if (Number.isNaN(date.getTime())) {
        return dateString;
    }

    return new Intl.DateTimeFormat('id-ID', {
        weekday: 'short',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(date);
}

export default function AttendanceCorrectionRequestsIndexPage({
    currentMember,
    correctionRequests,
    summary,
    resolvedWorkflow,
    correctionTypeOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('attendance_corrections.create');
    const canCancel = can('attendance_corrections.update');
    const employeeLabel = useTerminology('employee', 'Pegawai');

    const [createOpen, setCreateOpen] = useState<boolean>(false);
    const [cancellingItem, setCancellingItem] =
        useState<AttendanceCorrectionRequestItem | null>(null);
    const [busyCancelId, setBusyCancelId] = useState<number | null>(null);
    const [searchText, setSearchText] = useState<string>(filters.search);
    const [statusFilter, setStatusFilter] = useState<string>(filters.status);

    const todayStr = useMemo(() => new Date().toISOString().slice(0, 10), []);

    const form = useForm<{
        attendance_date: string;
        correction_type: AttendanceCorrectionType;
        requested_check_in_time: string;
        requested_check_out_time: string;
        requested_status: string;
        reason: string;
    }>({
        attendance_date: todayStr,
        correction_type: 'missed_check_out',
        requested_check_in_time: '',
        requested_check_out_time: '17:00',
        requested_status: '__auto__',
        reason: '',
    });

    const applyFilters = (nextStatus: string, nextSearch: string) => {
        router.get(
            correctionIndexRoute.url({
                query: {
                    ...(nextStatus !== 'all' ? { status: nextStatus } : {}),
                    ...(nextSearch.trim() !== ''
                        ? { search: nextSearch.trim() }
                        : {}),
                },
            }),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            attendance_date: data.attendance_date,
            correction_type: data.correction_type,
            requested_check_in_time:
                data.requested_check_in_time.trim() !== ''
                    ? data.requested_check_in_time.trim()
                    : null,
            requested_check_out_time:
                data.requested_check_out_time.trim() !== ''
                    ? data.requested_check_out_time.trim()
                    : null,
            requested_status:
                data.requested_status !== '__auto__'
                    ? data.requested_status
                    : null,
            reason: data.reason,
        }));
        form.post(storeCorrectionRoute.url(), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('reason');
                setCreateOpen(false);
            },
        });
    };

    const handleConfirmCancel = () => {
        if (!cancellingItem) {
            return;
        }

        const targetId = cancellingItem.id;
        setBusyCancelId(targetId);
        router.patch(
            cancelCorrectionRoute.url(targetId),
            {},
            {
                preserveScroll: true,
                onSuccess: () => setCancellingItem(null),
                onFinish: () => setBusyCancelId(null),
            },
        );
    };

    return (
        <>
            <Head title="Koreksi Presensi" />

            <div className="space-y-5 p-4 md:p-6">
                <header className="flex flex-col gap-3 border-b border-border pb-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0 space-y-1">
                        <div className="flex items-center gap-2">
                            <FileText
                                className="size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="truncate text-lg font-semibold tracking-tight text-foreground md:text-xl">
                                Koreksi Presensi
                            </h1>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Ajukan perbaikan jam masuk, jam pulang, atau status
                            kehadiran melalui alur persetujuan atasan.
                        </p>
                    </div>

                    {canCreate && (
                        <Button
                            type="button"
                            disabled={!currentMember || !resolvedWorkflow}
                            onClick={() => {
                                form.clearErrors();
                                setCreateOpen(true);
                            }}
                            className="min-h-11"
                        >
                            <Plus
                                className="mr-1.5 size-4"
                                aria-hidden="true"
                            />
                            Ajukan Koreksi
                        </Button>
                    )}
                </header>

                {!currentMember && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertTitle>
                            Profil {employeeLabel} Belum Terhubung
                        </AlertTitle>
                        <AlertDescription>
                            Akun Anda belum terhubung sebagai{' '}
                            {employeeLabel.toLowerCase()} aktif pada instansi
                            ini.
                        </AlertDescription>
                    </Alert>
                )}

                {currentMember && !resolvedWorkflow && (
                    <Alert>
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertTitle>Alur Persetujuan Belum Tersedia</AlertTitle>
                        <AlertDescription>
                            Admin instansi belum mengatur alur persetujuan aktif
                            untuk koreksi presensi di unit Anda.
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Total Pengajuan
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-foreground tabular-nums">
                            {summary.total}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Menunggu Persetujuan
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-amber-700 tabular-nums dark:text-amber-300">
                            {summary.pending}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Disetujui
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-300">
                            {summary.approved}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">Ditolak</p>
                        <p className="mt-1 text-2xl font-semibold text-rose-700 tabular-nums dark:text-rose-300">
                            {summary.rejected}
                        </p>
                    </div>
                </div>

                <div className="flex flex-col gap-3 rounded-lg border border-border bg-card p-4 sm:flex-row sm:items-center">
                    <div className="relative flex-1">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <Input
                            value={searchText}
                            onChange={(e) => setSearchText(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    applyFilters(statusFilter, searchText);
                                }
                            }}
                            placeholder="Cari alasan atau tanggal koreksi..."
                            className="min-h-11 pl-9"
                        />
                    </div>
                    <Select
                        value={statusFilter}
                        onValueChange={(value) => {
                            setStatusFilter(value);
                            applyFilters(value, searchText);
                        }}
                    >
                        <SelectTrigger className="min-h-11 sm:w-48">
                            <SelectValue placeholder="Semua Status" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Semua Status</SelectItem>
                            <SelectItem value="pending">Menunggu</SelectItem>
                            <SelectItem value="approved">Disetujui</SelectItem>
                            <SelectItem value="rejected">Ditolak</SelectItem>
                            <SelectItem value="cancelled">
                                Dibatalkan
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => applyFilters(statusFilter, searchText)}
                        className="min-h-11"
                    >
                        Terapkan
                    </Button>
                </div>

                <section className="rounded-lg border border-border bg-card">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-5 py-4">
                        <div>
                            <h2 className="text-base font-semibold text-foreground">
                                Riwayat Pengajuan Koreksi Presensi
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Data presensi hanya akan diperbarui setelah
                                seluruh langkah persetujuan disetujui.
                            </p>
                        </div>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            {correctionRequests.length} entri
                        </span>
                    </div>

                    {correctionRequests.length === 0 ? (
                        <div className="px-5 py-12 text-center">
                            <FileText
                                className="mx-auto size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <p className="mt-3 text-sm font-medium text-foreground">
                                Belum ada pengajuan koreksi presensi
                            </p>
                            <p className="mx-auto mt-1 max-w-md text-xs text-muted-foreground">
                                Ajukan koreksi jika Anda lupa check-in, lupa
                                check-out, atau terdapat ketidaksesuaian jam
                                kehadiran.
                            </p>
                        </div>
                    ) : (
                        <div className="divide-y divide-border">
                            {correctionRequests.map((item) => {
                                const badge = STATUS_META[item.status];
                                return (
                                    <div
                                        key={item.id}
                                        className="space-y-3 p-4 sm:p-5"
                                    >
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <div className="space-y-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="text-sm font-semibold text-foreground tabular-nums">
                                                        {formatDateLabel(
                                                            item.attendance_date,
                                                        )}
                                                    </span>
                                                    <Badge variant="secondary">
                                                        {
                                                            CORRECTION_TYPE_LABELS[
                                                                item
                                                                    .correction_type
                                                            ]
                                                        }
                                                    </Badge>
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            badge.className
                                                        }
                                                    >
                                                        {badge.label}
                                                    </Badge>
                                                </div>
                                                <p className="text-xs text-muted-foreground tabular-nums">
                                                    {item.requested_check_in_time
                                                        ? `Usulan Masuk: ${item.requested_check_in_time}`
                                                        : 'Masuk: tetap'}
                                                    {' · '}
                                                    {item.requested_check_out_time
                                                        ? `Usulan Pulang: ${item.requested_check_out_time}`
                                                        : 'Pulang: tetap'}
                                                    {item.workflow_name
                                                        ? ` · Alur: ${item.workflow_name}`
                                                        : ''}
                                                </p>
                                            </div>

                                            {canCancel &&
                                                item.status === 'pending' && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={
                                                            busyCancelId ===
                                                            item.id
                                                        }
                                                        onClick={() =>
                                                            setCancellingItem(
                                                                item,
                                                            )
                                                        }
                                                        className="min-h-11 text-destructive hover:text-destructive"
                                                    >
                                                        <Ban
                                                            className="mr-1.5 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Batalkan
                                                    </Button>
                                                )}
                                        </div>

                                        <p className="text-sm text-foreground">
                                            {item.reason}
                                        </p>

                                        {item.approvals.length > 0 && (
                                            <div className="flex flex-wrap gap-2 pt-1">
                                                {item.approvals.map((step) => (
                                                    <div
                                                        key={step.id}
                                                        className="flex items-center gap-1.5 rounded-md border border-border bg-muted/30 px-2.5 py-1 text-xs"
                                                    >
                                                        {step.status ===
                                                        'approved' ? (
                                                            <CheckCircle2
                                                                className="size-3.5 text-emerald-600"
                                                                aria-hidden="true"
                                                            />
                                                        ) : step.status ===
                                                          'rejected' ? (
                                                            <XCircle
                                                                className="size-3.5 text-rose-600"
                                                                aria-hidden="true"
                                                            />
                                                        ) : (
                                                            <Clock
                                                                className="size-3.5 text-muted-foreground"
                                                                aria-hidden="true"
                                                            />
                                                        )}
                                                        <span className="font-medium text-foreground">
                                                            {step.step_order}.{' '}
                                                            {step.step_name}
                                                        </span>
                                                        <span className="text-muted-foreground">
                                                            (
                                                            {
                                                                STEP_STATUS_LABELS[
                                                                    step.status
                                                                ]
                                                            }
                                                            )
                                                        </span>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </section>
            </div>

            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Ajukan Koreksi Presensi</DialogTitle>
                        <DialogDescription>
                            Pengajuan akan dikirim ke alur persetujuan{' '}
                            <span className="font-medium text-foreground">
                                {resolvedWorkflow?.name ?? 'Koreksi Presensi'}
                            </span>{' '}
                            sebelum catatan kehadiran diperbarui.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSubmit} className="space-y-4">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="correction_date">
                                    Tanggal Presensi
                                </Label>
                                <Input
                                    id="correction_date"
                                    type="date"
                                    value={form.data.attendance_date}
                                    onChange={(e) =>
                                        form.setData(
                                            'attendance_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    className="min-h-11 tabular-nums"
                                />
                                <InputError
                                    message={form.errors.attendance_date}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="correction_type">
                                    Jenis Koreksi
                                </Label>
                                <Select
                                    value={form.data.correction_type}
                                    onValueChange={(value) =>
                                        form.setData(
                                            'correction_type',
                                            value as AttendanceCorrectionType,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="correction_type"
                                        className="min-h-11 w-full"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {correctionTypeOptions.map((option) => (
                                            <SelectItem
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError
                                    message={form.errors.correction_type}
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-2">
                                <Label htmlFor="correction_check_in">
                                    Usulan Jam Masuk (Opsional)
                                </Label>
                                <Input
                                    id="correction_check_in"
                                    type="time"
                                    value={form.data.requested_check_in_time}
                                    onChange={(e) =>
                                        form.setData(
                                            'requested_check_in_time',
                                            e.target.value,
                                        )
                                    }
                                    className="min-h-11 tabular-nums"
                                />
                                <InputError
                                    message={
                                        form.errors.requested_check_in_time
                                    }
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="correction_check_out">
                                    Usulan Jam Pulang (Opsional)
                                </Label>
                                <Input
                                    id="correction_check_out"
                                    type="time"
                                    value={form.data.requested_check_out_time}
                                    onChange={(e) =>
                                        form.setData(
                                            'requested_check_out_time',
                                            e.target.value,
                                        )
                                    }
                                    className="min-h-11 tabular-nums"
                                />
                                <InputError
                                    message={
                                        form.errors.requested_check_out_time
                                    }
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="correction_status">
                                Usulan Status Kehadiran (Opsional)
                            </Label>
                            <Select
                                value={form.data.requested_status}
                                onValueChange={(value) =>
                                    form.setData('requested_status', value)
                                }
                            >
                                <SelectTrigger
                                    id="correction_status"
                                    className="min-h-11 w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="__auto__">
                                        Otomatis (Hadir / sesuai jam usulan)
                                    </SelectItem>
                                    <SelectItem value="present">
                                        Hadir Tepat Waktu
                                    </SelectItem>
                                    <SelectItem value="late">
                                        Terlambat
                                    </SelectItem>
                                    <SelectItem value="early_leave">
                                        Pulang Cepat
                                    </SelectItem>
                                    <SelectItem value="leave">
                                        Izin / Cuti
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError
                                message={form.errors.requested_status}
                            />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="correction_reason">
                                Alasan Koreksi
                            </Label>
                            <textarea
                                id="correction_reason"
                                rows={3}
                                value={form.data.reason}
                                onChange={(e) =>
                                    form.setData('reason', e.target.value)
                                }
                                placeholder="Contoh: Lupa melakukan check-out karena kendala jaringan di ruang pelayanan"
                                required
                                maxLength={1000}
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground ring-offset-background placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            />
                            <InputError message={form.errors.reason} />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCreateOpen(false)}
                                className="min-h-11"
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={form.processing}
                                className="min-h-11"
                            >
                                {form.processing && (
                                    <Spinner className="mr-2 size-4" />
                                )}
                                Kirim Pengajuan Koreksi
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={cancellingItem !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setCancellingItem(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            Batalkan Pengajuan Koreksi Presensi?
                        </DialogTitle>
                        <DialogDescription>
                            Pengajuan koreksi tanggal{' '}
                            <span className="font-medium text-foreground">
                                {cancellingItem
                                    ? formatDateLabel(
                                          cancellingItem.attendance_date,
                                      )
                                    : ''}
                            </span>{' '}
                            akan dibatalkan dan dihapus dari antrean persetujuan
                            atasan.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setCancellingItem(null)}
                            className="min-h-11"
                        >
                            Kembali
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={
                                cancellingItem !== null &&
                                busyCancelId === cancellingItem.id
                            }
                            onClick={handleConfirmCancel}
                            className="min-h-11"
                        >
                            Ya, Batalkan
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
