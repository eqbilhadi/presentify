import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Calendar,
    FileText,
    GitBranch,
    Plus,
    Search,
    Trash2,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    DynamicFormRenderer,
    filterCustomFieldsByRequestType,
    type DynamicFormValues,
} from '@/components/attendance/dynamic-form-renderer';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import {
    cancel as cancelLeaveRequestRoute,
    index as leaveRequestsIndexRoute,
    store as storeLeaveRequestRoute,
} from '@/routes/tenant/leave-requests';
import type {
    ActivePolicyLeaveContext,
    ApprovalStepStatus,
    CurrentMemberContext,
    LeaveRequestItem,
    LeaveRequestStatus,
    LeaveRequestType,
    LeaveRequestTypeOption,
    LeaveWorkspaceSummary,
    ResolvedWorkflowPreview,
} from '@/types';

type Props = {
    currentMember: CurrentMemberContext | null;
    leaveRequests: LeaveRequestItem[];
    summary: LeaveWorkspaceSummary;
    activePolicy: ActivePolicyLeaveContext | null;
    resolvedWorkflow: ResolvedWorkflowPreview | null;
    requestTypeOptions: LeaveRequestTypeOption[];
    filters: {
        status: string;
        search: string;
    };
};

const REQUEST_TYPE_LABELS: Record<LeaveRequestType, string> = {
    leave: 'Cuti',
    sick: 'Izin Sakit',
    official_travel: 'Dinas Luar',
    permit: 'Izin Penting',
};

const STATUS_BADGES: Record<
    LeaveRequestStatus,
    { label: string; className: string }
> = {
    draft: {
        label: 'Draf',
        className: 'border-border bg-muted text-muted-foreground',
    },
    pending: {
        label: 'Menunggu Persetujuan',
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

export default function LeaveRequestsIndex({
    currentMember,
    leaveRequests,
    summary,
    activePolicy,
    resolvedWorkflow,
    requestTypeOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('leaves.create');
    const canCancel = can('leaves.update');

    const [search, setSearch] = useState(filters.search);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [detailRequest, setDetailRequest] = useState<LeaveRequestItem | null>(
        null,
    );
    const [cancellingId, setCancellingId] = useState<number | null>(null);

    const form = useForm<{
        request_type: LeaveRequestType;
        start_date: string;
        end_date: string;
        reason: string;
        custom_data: DynamicFormValues;
    }>({
        request_type: 'leave',
        start_date: new Date().toISOString().slice(0, 10),
        end_date: new Date().toISOString().slice(0, 10),
        reason: '',
        custom_data: {},
    });

    const visibleCustomFields = useMemo(
        () =>
            filterCustomFieldsByRequestType(
                activePolicy?.custom_fields_schema ?? [],
                form.data.request_type,
            ),
        [activePolicy, form.data.request_type],
    );

    const formErrors = form.errors as Record<string, string | undefined>;
    const customFieldErrors: Record<string, string | undefined> = {};
    for (const [key, message] of Object.entries(formErrors)) {
        if (key.startsWith('custom_data.')) {
            customFieldErrors[key.slice('custom_data.'.length)] = message;
        }
    }

    const applyFilters = (next: { status?: string; search?: string }) => {
        router.get(
            leaveRequestsIndexRoute.url({
                query: {
                    status:
                        (next.status ?? filters.status) === 'all'
                            ? undefined
                            : (next.status ?? filters.status),
                    search: (next.search ?? search) || undefined,
                },
            }),
            {},
            {
                preserveState: true,
                replace: true,
            },
        );
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        const visibleKeys = new Set(
            visibleCustomFields.map((field) => field.key),
        );

        form.transform((data) => {
            const scopedCustomData: DynamicFormValues = {};
            for (const [key, value] of Object.entries(data.custom_data)) {
                if (visibleKeys.has(key)) {
                    scopedCustomData[key] = value;
                }
            }

            return {
                ...data,
                custom_data: scopedCustomData,
            };
        });

        form.post(storeLeaveRequestRoute.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setDialogOpen(false);
                form.reset();
            },
        });
    };

    const handleCancel = (leaveRequest: LeaveRequestItem) => {
        setCancellingId(leaveRequest.id);
        router.patch(
            cancelLeaveRequestRoute.url(leaveRequest.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setCancellingId(null);
                    setDetailRequest(null);
                },
            },
        );
    };

    return (
        <>
            <Head title="Pengajuan Izin & Cuti" />

            <div className="space-y-6 p-4 md:p-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1">
                        <div className="flex items-center gap-2">
                            <FileText
                                className="size-5 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="text-xl font-semibold tracking-tight">
                                Pengajuan Izin &amp; Cuti
                            </h1>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Ajukan izin, sakit, cuti, atau dinas luar sesuai
                            skema formulir kebijakan aktif dan pantau progres
                            persetujuan berjenjang.
                        </p>
                    </div>

                    {canCreate && currentMember && resolvedWorkflow && (
                        <Button
                            type="button"
                            onClick={() => {
                                form.clearErrors();
                                setDialogOpen(true);
                            }}
                        >
                            <Plus className="size-4" aria-hidden="true" />
                            Ajukan Izin / Cuti
                        </Button>
                    )}
                </div>

                {!currentMember && (
                    <Alert>
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>
                            Akun Anda belum terhubung sebagai pegawai aktif di
                            instansi ini, sehingga pengajuan izin belum
                            tersedia.
                        </AlertDescription>
                    </Alert>
                )}

                {currentMember && !resolvedWorkflow && (
                    <Alert>
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>
                            Belum ada alur persetujuan aktif yang dipetakan
                            untuk unit kerja Anda. Hubungi admin instansi untuk
                            mengaktifkan Alur Persetujuan.
                        </AlertDescription>
                    </Alert>
                )}

                {currentMember && resolvedWorkflow && (
                    <div className="flex flex-wrap items-center gap-2 rounded-lg border bg-card px-4 py-3 text-xs">
                        <GitBranch
                            className="size-4 text-primary"
                            aria-hidden="true"
                        />
                        <span className="font-medium">Alur Persetujuan:</span>
                        <span>{resolvedWorkflow.name}</span>
                        <span className="text-muted-foreground">
                            (
                            {resolvedWorkflow.steps
                                .map((step) => `${step.step}. ${step.name}`)
                                .join(' -> ')}
                            )
                        </span>
                    </div>
                )}

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Total Pengajuan
                        </p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {summary.total}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Menunggu Persetujuan
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-amber-700 tabular-nums dark:text-amber-300">
                            {summary.pending}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Disetujui
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-300">
                            {summary.approved}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">Ditolak</p>
                        <p className="mt-1 text-2xl font-semibold text-rose-700 tabular-nums dark:text-rose-300">
                            {summary.rejected}
                        </p>
                    </div>
                </div>

                <div className="flex flex-col gap-3 rounded-lg border bg-card p-3 sm:flex-row sm:items-center sm:justify-between">
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            applyFilters({ search });
                        }}
                        className="flex flex-1 items-center gap-2"
                    >
                        <div className="relative w-full sm:max-w-xs">
                            <Search
                                className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Input
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Cari alasan atau jenis pengajuan..."
                                aria-label="Cari riwayat pengajuan"
                                className="pl-8"
                            />
                        </div>
                        <Button type="submit" variant="outline" size="sm">
                            Cari
                        </Button>
                    </form>

                    <Select
                        value={filters.status}
                        onValueChange={(value) =>
                            applyFilters({ status: value })
                        }
                    >
                        <SelectTrigger
                            className="w-full sm:w-48"
                            aria-label="Filter status pengajuan"
                        >
                            <SelectValue placeholder="Semua status" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Semua Status</SelectItem>
                            <SelectItem value="pending">
                                Menunggu Persetujuan
                            </SelectItem>
                            <SelectItem value="approved">Disetujui</SelectItem>
                            <SelectItem value="rejected">Ditolak</SelectItem>
                            <SelectItem value="cancelled">
                                Dibatalkan
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                {leaveRequests.length === 0 ? (
                    <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                        <Calendar
                            className="size-8 text-muted-foreground/60"
                            aria-hidden="true"
                        />
                        <h2 className="mt-3 text-sm font-medium">
                            Belum ada pengajuan izin atau cuti
                        </h2>
                        <p className="mt-1 max-w-md text-xs text-muted-foreground">
                            Buat pengajuan baru untuk memulai alur persetujuan
                            berjenjang sesuai unit kerja Anda.
                        </p>
                        {canCreate && currentMember && resolvedWorkflow && (
                            <Button
                                type="button"
                                size="sm"
                                className="mt-4"
                                onClick={() => setDialogOpen(true)}
                            >
                                <Plus className="size-4" aria-hidden="true" />
                                Ajukan Izin / Cuti
                            </Button>
                        )}
                    </div>
                ) : (
                    <div className="space-y-3">
                        {leaveRequests.map((leave) => {
                            const statusBadge = STATUS_BADGES[leave.status];

                            return (
                                <div
                                    key={leave.id}
                                    className="rounded-lg border bg-card p-4"
                                >
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div className="space-y-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge variant="outline">
                                                    {
                                                        REQUEST_TYPE_LABELS[
                                                        leave.request_type
                                                        ]
                                                    }
                                                </Badge>
                                                <span className="text-sm font-medium tabular-nums">
                                                    {leave.start_date} s.d.{' '}
                                                    {leave.end_date} (
                                                    {leave.total_days} hari)
                                                </span>
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        statusBadge.className
                                                    }
                                                >
                                                    {statusBadge.label}
                                                </Badge>
                                            </div>
                                            <p className="text-sm text-muted-foreground">
                                                {leave.reason}
                                            </p>
                                        </div>

                                        <div className="flex items-center gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    setDetailRequest(leave)
                                                }
                                            >
                                                Lihat Jejak Langkah
                                            </Button>
                                            {canCancel &&
                                                leave.status === 'pending' && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            handleCancel(leave)
                                                        }
                                                        disabled={
                                                            cancellingId ===
                                                            leave.id
                                                        }
                                                    >
                                                        {cancellingId ===
                                                            leave.id ? (
                                                            <Spinner
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                        ) : (
                                                            <Trash2
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                        )}
                                                        Batalkan
                                                    </Button>
                                                )}
                                        </div>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            <Dialog
                open={dialogOpen}
                onOpenChange={(open) => {
                    if (!open && !form.processing) {
                        setDialogOpen(false);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                    <DialogHeader>
                        <DialogTitle>Buat Pengajuan Izin / Cuti</DialogTitle>
                        <DialogDescription>
                            Lengkapi periode pengajuan dan isian tambahan yang
                            disyaratkan kebijakan instansi.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSubmit} className="space-y-4">
                        {formErrors.workflow && (
                            <Alert variant="destructive">
                                <AlertCircle
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <AlertDescription>
                                    {formErrors.workflow}
                                </AlertDescription>
                            </Alert>
                        )}

                        <div className="space-y-1.5">
                            <Label htmlFor="leave-request-type">
                                Jenis Pengajuan
                            </Label>
                            <Select
                                value={form.data.request_type}
                                onValueChange={(value) =>
                                    form.setData(
                                        'request_type',
                                        value as LeaveRequestType,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="leave-request-type"
                                    className="w-full"
                                >
                                    <SelectValue placeholder="Pilih jenis pengajuan" />
                                </SelectTrigger>
                                <SelectContent>
                                    {requestTypeOptions.map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={form.errors.request_type} />
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="leave-start-date">
                                    Tanggal Mulai
                                </Label>
                                <Input
                                    id="leave-start-date"
                                    type="date"
                                    value={form.data.start_date}
                                    onChange={(event) =>
                                        form.setData(
                                            'start_date',
                                            event.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError message={form.errors.start_date} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="leave-end-date">
                                    Tanggal Selesai
                                </Label>
                                <Input
                                    id="leave-end-date"
                                    type="date"
                                    value={form.data.end_date}
                                    onChange={(event) =>
                                        form.setData(
                                            'end_date',
                                            event.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError message={form.errors.end_date} />
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="leave-reason">
                                Alasan / Keperluan
                            </Label>
                            <textarea
                                id="leave-reason"
                                rows={3}
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                                placeholder="Jelaskan keperluan izin, sakit, atau dinas luar..."
                                required
                                className="flex min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                            <InputError message={form.errors.reason} />
                        </div>

                        {activePolicy && visibleCustomFields.length > 0 && (
                            <div className="space-y-3 rounded-md border p-3.5">
                                <p className="text-xs font-medium text-muted-foreground">
                                    Isian Tambahan Kebijakan:{' '}
                                    <span className="text-foreground">
                                        {activePolicy.name}
                                    </span>
                                </p>
                                <DynamicFormRenderer
                                    fields={visibleCustomFields}
                                    values={form.data.custom_data}
                                    errors={customFieldErrors}
                                    disabled={form.processing}
                                    onChange={(key, value) =>
                                        form.setData('custom_data', {
                                            ...form.data.custom_data,
                                            [key]: value,
                                        })
                                    }
                                />
                            </div>
                        )}

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDialogOpen(false)}
                                disabled={form.processing}
                            >
                                Batal
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                Kirim Pengajuan
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={detailRequest !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDetailRequest(null);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                    {detailRequest && (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    Jejak Persetujuan{' '}
                                    {
                                        REQUEST_TYPE_LABELS[
                                        detailRequest.request_type
                                        ]
                                    }
                                </DialogTitle>
                                <DialogDescription className="tabular-nums">
                                    {detailRequest.start_date} s.d.{' '}
                                    {detailRequest.end_date} (
                                    {detailRequest.total_days} hari)
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-3">
                                {detailRequest.approvals.map((step) => (
                                    <div
                                        key={step.id}
                                        className="flex items-start justify-between gap-2 rounded-md border bg-muted/20 px-3 py-2.5 text-xs"
                                    >
                                        <div>
                                            <div className="font-medium">
                                                <span className="tabular-nums">
                                                    #{step.step_order}
                                                </span>{' '}
                                                {step.step_name}
                                            </div>
                                            <div className="mt-0.5 text-muted-foreground">
                                                {step.acted_by_member_name
                                                    ? `Oleh ${step.acted_by_member_name}${step.delegation_from_name ? ` (Plt. ${step.delegation_from_name})` : ''}`
                                                    : step.assigned_member_name
                                                        ? `Target: ${step.assigned_member_name}`
                                                        : step.approver_role_name
                                                            ? `Peran: ${step.approver_role_name}`
                                                            : 'Menunggu penanggung jawab'}
                                            </div>
                                            {step.decision_notes && (
                                                <p className="mt-1 text-foreground">
                                                    {step.decision_notes}
                                                </p>
                                            )}
                                        </div>
                                        <Badge variant="outline">
                                            {STEP_STATUS_LABELS[step.status]}
                                        </Badge>
                                    </div>
                                ))}
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setDetailRequest(null)}
                                >
                                    Tutup
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
