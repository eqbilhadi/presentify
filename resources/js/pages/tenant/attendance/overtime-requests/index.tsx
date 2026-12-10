import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Ban,
    CheckCircle2,
    Clock,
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
    cancel as cancelOvertimeRoute,
    index as overtimeIndexRoute,
    store as storeOvertimeRoute,
} from '@/routes/tenant/overtime-requests';
import type {
    ApprovalStepStatus,
    CurrentMemberContext,
    LeaveRequestStatus,
    OvertimeRequestItem,
    OvertimeRequestType,
    OvertimeTypeOption,
    OvertimeWorkspaceSummary,
    ResolvedWorkflowPreview,
} from '@/types';

type Props = {
    currentMember: CurrentMemberContext | null;
    overtimeRequests: OvertimeRequestItem[];
    summary: OvertimeWorkspaceSummary;
    resolvedWorkflow: ResolvedWorkflowPreview | null;
    overtimeTypeOptions: OvertimeTypeOption[];
    filters: {
        status: string;
        search: string;
    };
};

const OVERTIME_TYPE_LABELS: Record<OvertimeRequestType, string> = {
    workday: 'Hari Kerja',
    weekend: 'Akhir Pekan',
    holiday: 'Hari Libur Nasional',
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

function formatDuration(minutes: number): string {
    if (minutes <= 0) {
        return '0 menit';
    }

    const hours = Math.floor(minutes / 60);
    const rem = minutes % 60;

    if (hours === 0) {
        return `${rem} menit`;
    }

    if (rem === 0) {
        return `${hours} jam`;
    }

    return `${hours} jam ${rem} mnt`;
}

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

function computePreviewMinutes(startTime: string, endTime: string): number {
    if (!/^\d{2}:\d{2}$/.test(startTime) || !/^\d{2}:\d{2}$/.test(endTime)) {
        return 0;
    }

    const [sh, sm] = startTime.split(':').map(Number);
    const [eh, em] = endTime.split(':').map(Number);
    const startTotal = sh * 60 + sm;
    let endTotal = eh * 60 + em;

    if (endTotal <= startTotal) {
        endTotal += 24 * 60;
    }

    return endTotal - startTotal;
}

export default function OvertimeRequestsIndexPage({
    currentMember,
    overtimeRequests,
    summary,
    resolvedWorkflow,
    overtimeTypeOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('overtimes.create');
    const canCancel = can('overtimes.update');
    const employeeLabel = useTerminology('employee', 'Pegawai');

    const [createOpen, setCreateOpen] = useState<boolean>(false);
    const [cancellingItem, setCancellingItem] =
        useState<OvertimeRequestItem | null>(null);
    const [busyCancelId, setBusyCancelId] = useState<number | null>(null);
    const [searchText, setSearchText] = useState<string>(filters.search);
    const [statusFilter, setStatusFilter] = useState<string>(filters.status);

    const todayStr = useMemo(() => new Date().toISOString().slice(0, 10), []);

    const form = useForm<{
        overtime_date: string;
        start_time: string;
        end_time: string;
        overtime_type: OvertimeRequestType;
        reason: string;
    }>({
        overtime_date: todayStr,
        start_time: '17:00',
        end_time: '19:00',
        overtime_type: 'workday',
        reason: '',
    });

    const previewMinutes = useMemo(
        () => computePreviewMinutes(form.data.start_time, form.data.end_time),
        [form.data.end_time, form.data.start_time],
    );

    const applyFilters = (nextStatus: string, nextSearch: string) => {
        router.get(
            overtimeIndexRoute.url({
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
        form.post(storeOvertimeRoute.url(), {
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
            cancelOvertimeRoute.url(targetId),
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
            <Head title="Pengajuan Lembur" />

            <div className="space-y-5 p-4 md:p-6">
                <header className="flex flex-col gap-3 border-b border-border pb-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0 space-y-1">
                        <div className="flex items-center gap-2">
                            <Clock
                                className="size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="truncate text-lg font-semibold tracking-tight text-foreground md:text-xl">
                                Pengajuan Lembur
                            </h1>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Ajukan surat perintah lembur (SPL) dan pantau status
                            persetujuan berjenjang Anda.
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
                            Ajukan Lembur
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
                            untuk pengajuan lembur di unit Anda.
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
                        <p className="text-xs text-muted-foreground">
                            Akumulasi Lembur Disetujui
                        </p>
                        <p className="mt-1 text-xl font-semibold text-foreground tabular-nums">
                            {formatDuration(summary.approved_minutes)}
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
                            placeholder="Cari alasan atau tanggal lembur..."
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
                                Riwayat Pengajuan Lembur
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Lembur yang disetujui otomatis terhubung ke
                                laporan kehadiran pada tanggal terkait.
                            </p>
                        </div>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            {overtimeRequests.length} entri
                        </span>
                    </div>

                    {overtimeRequests.length === 0 ? (
                        <div className="px-5 py-12 text-center">
                            <Clock
                                className="mx-auto size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <p className="mt-3 text-sm font-medium text-foreground">
                                Belum ada pengajuan lembur
                            </p>
                            <p className="mx-auto mt-1 max-w-md text-xs text-muted-foreground">
                                Klik tombol Ajukan Lembur untuk mencatat rencana
                                atau realisasi jam lembur Anda ke alur
                                persetujuan atasan.
                            </p>
                        </div>
                    ) : (
                        <div className="divide-y divide-border">
                            {overtimeRequests.map((item) => {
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
                                                            item.overtime_date,
                                                        )}
                                                    </span>
                                                    <Badge variant="secondary">
                                                        {
                                                            OVERTIME_TYPE_LABELS[
                                                                item
                                                                    .overtime_type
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
                                                    Pukul {item.start_time} -{' '}
                                                    {item.end_time} (
                                                    {formatDuration(
                                                        item.approved_minutes ??
                                                            item.duration_minutes,
                                                    )}
                                                    )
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
                        <DialogTitle>Ajukan Lembur Baru</DialogTitle>
                        <DialogDescription>
                            Isi tanggal, rentang jam lembur, dan rincian
                            pekerjaan untuk diajukan ke atasan.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSubmit} className="space-y-4">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="overtime_date">
                                    Tanggal Lembur
                                </Label>
                                <Input
                                    id="overtime_date"
                                    type="date"
                                    value={form.data.overtime_date}
                                    onChange={(e) =>
                                        form.setData(
                                            'overtime_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    className="min-h-11 tabular-nums"
                                />
                                <InputError
                                    message={form.errors.overtime_date}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="overtime_type">
                                    Jenis Hari Lembur
                                </Label>
                                <Select
                                    value={form.data.overtime_type}
                                    onValueChange={(value) =>
                                        form.setData(
                                            'overtime_type',
                                            value as OvertimeRequestType,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="overtime_type"
                                        className="min-h-11 w-full"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {overtimeTypeOptions.map((option) => (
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
                                    message={form.errors.overtime_type}
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-2">
                                <Label htmlFor="overtime_start_time">
                                    Jam Mulai
                                </Label>
                                <Input
                                    id="overtime_start_time"
                                    type="time"
                                    value={form.data.start_time}
                                    onChange={(e) =>
                                        form.setData(
                                            'start_time',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    className="min-h-11 tabular-nums"
                                />
                                <InputError message={form.errors.start_time} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="overtime_end_time">
                                    Jam Selesai
                                </Label>
                                <Input
                                    id="overtime_end_time"
                                    type="time"
                                    value={form.data.end_time}
                                    onChange={(e) =>
                                        form.setData('end_time', e.target.value)
                                    }
                                    required
                                    className="min-h-11 tabular-nums"
                                />
                                <InputError message={form.errors.end_time} />
                            </div>
                        </div>

                        <div className="rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground tabular-nums">
                            Estimasi durasi lembur:{' '}
                            <span className="font-semibold text-foreground">
                                {formatDuration(previewMinutes)} (
                                {previewMinutes} menit)
                            </span>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="overtime_reason">
                                Alasan & Rincian Pekerjaan Lembur
                            </Label>
                            <textarea
                                id="overtime_reason"
                                rows={3}
                                value={form.data.reason}
                                onChange={(e) =>
                                    form.setData('reason', e.target.value)
                                }
                                placeholder="Contoh: Penyelesaian rekap laporan bulanan dan sinkronisasi data pelayanan"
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
                                Kirim Pengajuan Lembur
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
                        <DialogTitle>Batalkan Pengajuan Lembur?</DialogTitle>
                        <DialogDescription>
                            Pengajuan lembur tanggal{' '}
                            <span className="font-medium text-foreground">
                                {cancellingItem
                                    ? formatDateLabel(
                                          cancellingItem.overtime_date,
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
