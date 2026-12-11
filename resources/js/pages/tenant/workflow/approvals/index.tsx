import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    CheckCircle2,
    CheckSquare,
    Clock,
    FileText,
    Search,
    UserCheck,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';
import {
    LeaveOcrDetailsCard,
    LeaveOcrStatusBadge,
} from '@/components/attendance/leave-ocr-summary';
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
    index as approvalsIndexRoute,
    decide as decideApprovalRoute,
} from '@/routes/tenant/approvals';
import type {
    ActiveDelegationSummary,
    ApprovalInboxItem,
    ApprovalInboxSummary,
    ApprovalRequestType,
    ApprovalStepStatus,
    CurrentMemberContext,
    LeaveRequestStatus,
    LeaveRequestTypeOption,
} from '@/types';

type Props = {
    currentMember: CurrentMemberContext | null;
    items: ApprovalInboxItem[];
    summary: ApprovalInboxSummary;
    activeDelegations: ActiveDelegationSummary[];
    requestTypeOptions: LeaveRequestTypeOption[];
    filters: {
        tab: 'pending' | 'history';
        search: string;
        request_type: string;
    };
};

const REQUEST_TYPE_LABELS: Record<ApprovalRequestType, string> = {
    leave: 'Cuti',
    sick: 'Izin Sakit',
    official_travel: 'Dinas Luar',
    permit: 'Izin Penting',
    overtime: 'Pengajuan Lembur',
    attendance_correction: 'Koreksi Presensi',
};

const LEAVE_STATUS_CONFIG: Record<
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

function formatDateTime(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return parsed.toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function formatCustomFieldValue(
    value: string | number | boolean | null | undefined,
): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    if (typeof value === 'boolean') {
        return value ? 'Ya' : 'Tidak';
    }

    return String(value);
}

export default function ApprovalInboxIndex({
    currentMember,
    items,
    summary,
    activeDelegations,
    requestTypeOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canDecide = can('approvals.update');

    const [search, setSearch] = useState(filters.search);
    const [selectedItem, setSelectedItem] = useState<ApprovalInboxItem | null>(
        null,
    );

    const decisionForm = useForm<{
        action: 'approve' | 'reject';
        decision_notes: string;
    }>({
        action: 'approve',
        decision_notes: '',
    });

    const decisionFormErrors = decisionForm.errors as Record<
        string,
        string | undefined
    >;

    const navigateFilters = (next: {
        tab?: 'pending' | 'history';
        search?: string;
        request_type?: string;
    }) => {
        router.get(
            approvalsIndexRoute.url({
                query: {
                    tab: next.tab ?? filters.tab,
                    search: (next.search ?? search) || undefined,
                    request_type:
                        (next.request_type ?? filters.request_type) === 'all'
                            ? undefined
                            : (next.request_type ?? filters.request_type),
                },
            }),
            {},
            {
                preserveState: true,
                replace: true,
            },
        );
    };

    const handleSearchSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        navigateFilters({ search });
    };

    const openReviewDialog = (item: ApprovalInboxItem) => {
        decisionForm.clearErrors();
        decisionForm.setData({
            action: 'approve',
            decision_notes: '',
        });
        setSelectedItem(item);
    };

    const submitDecision = (action: 'approve' | 'reject') => {
        if (!selectedItem) {
            return;
        }

        decisionForm.transform((data) => ({
            ...data,
            action,
        }));

        decisionForm.post(decideApprovalRoute.url(selectedItem.id), {
            preserveScroll: true,
            onSuccess: () => {
                setSelectedItem(null);
                decisionForm.reset();
            },
        });
    };

    return (
        <>
            <Head title="Kotak Persetujuan" />

            <div className="space-y-6 p-4 md:p-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1">
                        <div className="flex items-center gap-2">
                            <CheckSquare
                                className="size-5 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="text-xl font-semibold tracking-tight">
                                Kotak Persetujuan
                            </h1>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Tinjau dan putuskan pengajuan izin atau cuti pegawai
                            sesuai wewenang unit kerja maupun delegasi Plt. yang
                            aktif.
                        </p>
                    </div>
                </div>

                {!currentMember && (
                    <Alert>
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>
                            Akun Anda belum terhubung dengan data pegawai aktif
                            di instansi ini, sehingga antrean persetujuan belum
                            dapat dipetakan.
                        </AlertDescription>
                    </Alert>
                )}

                {activeDelegations.length > 0 && (
                    <div className="rounded-lg border border-sky-200 bg-sky-50/70 p-3 text-xs dark:border-sky-800 dark:bg-sky-950/30">
                        <div className="flex flex-wrap items-center gap-2 font-medium text-sky-900 dark:text-sky-200">
                            <UserCheck className="size-4" aria-hidden="true" />
                            <span>
                                Anda sedang memegang wewenang delegasi Plt.
                                aktif:
                            </span>
                            {activeDelegations.map((delegation) => (
                                <Badge
                                    key={delegation.id}
                                    variant="outline"
                                    className="border-sky-300 bg-background/80 text-sky-900 dark:border-sky-700 dark:text-sky-200"
                                >
                                    {delegation.from_member_name} (
                                    {delegation.unit_name})
                                </Badge>
                            ))}
                        </div>
                    </div>
                )}

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Menunggu Keputusan
                        </p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {summary.pending_count}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Via Delegasi Plt.
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-sky-700 tabular-nums dark:text-sky-300">
                            {summary.delegated_pending_count}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Disetujui Oleh Saya
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-300">
                            {summary.approved_by_me}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Ditolak Oleh Saya
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-rose-700 tabular-nums dark:text-rose-300">
                            {summary.rejected_by_me}
                        </p>
                    </div>
                </div>

                <div className="flex flex-col gap-3 rounded-lg border bg-card p-3 sm:flex-row sm:items-center sm:justify-between">
                    <div
                        className="inline-flex rounded-md border bg-muted/40 p-0.5"
                        role="tablist"
                        aria-label="Filter kotak persetujuan"
                    >
                        <button
                            type="button"
                            role="tab"
                            aria-selected={filters.tab === 'pending'}
                            onClick={() => navigateFilters({ tab: 'pending' })}
                            className={`rounded-sm px-3 py-1.5 text-xs font-medium transition-colors ${
                                filters.tab === 'pending'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Menunggu Tindakan ({summary.pending_count})
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={filters.tab === 'history'}
                            onClick={() => navigateFilters({ tab: 'history' })}
                            className={`rounded-sm px-3 py-1.5 text-xs font-medium transition-colors ${
                                filters.tab === 'history'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Riwayat Keputusan (
                            {summary.approved_by_me + summary.rejected_by_me})
                        </button>
                    </div>

                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <form
                            onSubmit={handleSearchSubmit}
                            className="flex items-center gap-2"
                        >
                            <div className="relative w-full sm:w-56">
                                <Search
                                    className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <Input
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder="Cari pemohon atau unit..."
                                    aria-label="Cari pengajuan"
                                    className="pl-8"
                                />
                            </div>
                            <Button type="submit" variant="outline" size="sm">
                                Cari
                            </Button>
                        </form>

                        <Select
                            value={filters.request_type}
                            onValueChange={(value) =>
                                navigateFilters({ request_type: value })
                            }
                        >
                            <SelectTrigger
                                className="w-full sm:w-44"
                                aria-label="Filter jenis pengajuan"
                            >
                                <SelectValue placeholder="Semua jenis" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Semua Jenis</SelectItem>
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
                    </div>
                </div>

                {items.length === 0 ? (
                    <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                        <CheckSquare
                            className="size-8 text-muted-foreground/60"
                            aria-hidden="true"
                        />
                        <h2 className="mt-3 text-sm font-medium">
                            {filters.tab === 'pending'
                                ? 'Tidak ada antrean persetujuan saat ini'
                                : 'Belum ada riwayat keputusan persetujuan'}
                        </h2>
                        <p className="mt-1 max-w-md text-xs text-muted-foreground">
                            {filters.tab === 'pending'
                                ? 'Semua pengajuan pada wewenang unit dan delegasi Anda telah selesai ditindaklanjuti.'
                                : 'Keputusan persetujuan atau penolakan yang Anda proses akan tercatat di halaman ini.'}
                        </p>
                    </div>
                ) : (
                    <>
                        <div className="hidden overflow-hidden rounded-lg border bg-card md:block">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-muted/40 text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">
                                            Pemohon &amp; Unit
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Jenis &amp; Periode
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Langkah Persetujuan
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Status
                                        </th>
                                        <th className="px-4 py-3 text-right font-medium">
                                            Aksi
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {items.map((item) => {
                                        const leave = item.leave_request;
                                        const leaveStatus =
                                            LEAVE_STATUS_CONFIG[leave.status];

                                        return (
                                            <tr
                                                key={item.id}
                                                className="hover:bg-muted/20"
                                            >
                                                <td className="px-4 py-3 align-top">
                                                    <div className="font-medium">
                                                        {leave.member.name}
                                                    </div>
                                                    <div className="mt-0.5 text-xs text-muted-foreground">
                                                        {leave.unit?.name ??
                                                            'Tanpa Unit'}
                                                        {leave.member.position
                                                            ? ` - ${leave.member.position}`
                                                            : ''}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="flex items-center gap-2">
                                                        <Badge variant="outline">
                                                            {
                                                                REQUEST_TYPE_LABELS[
                                                                    leave
                                                                        .request_type
                                                                ]
                                                            }
                                                        </Badge>
                                                        <span className="text-xs font-medium tabular-nums">
                                                            {leave.total_days}{' '}
                                                            hari
                                                        </span>
                                                    </div>
                                                    <div className="mt-1 text-xs text-muted-foreground tabular-nums">
                                                        {leave.start_date} s.d.{' '}
                                                        {leave.end_date}
                                                    </div>
                                                    {(item.approvable_kind ===
                                                        'leave' ||
                                                        !item.approvable_kind) &&
                                                        (leave.has_attachment ||
                                                            leave.ocr_payload) && (
                                                            <div className="mt-1.5">
                                                                <LeaveOcrStatusBadge
                                                                    ocrPayload={
                                                                        leave.ocr_payload
                                                                    }
                                                                    hasAttachment={
                                                                        leave.has_attachment
                                                                    }
                                                                />
                                                            </div>
                                                        )}
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="font-medium">
                                                        {item.step_name}
                                                    </div>
                                                    <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                                                        <span className="tabular-nums">
                                                            Langkah{' '}
                                                            {item.step_order}/
                                                            {item.total_steps}
                                                        </span>
                                                        {item.via_delegation && (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300"
                                                            >
                                                                Via Delegasi
                                                                Plt.{' '}
                                                                {item.delegation_from_name ??
                                                                    ''}
                                                            </Badge>
                                                        )}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            leaveStatus.className
                                                        }
                                                    >
                                                        {leaveStatus.label}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 text-right align-top">
                                                    <Button
                                                        type="button"
                                                        variant={
                                                            item.can_act &&
                                                            canDecide
                                                                ? 'default'
                                                                : 'outline'
                                                        }
                                                        size="sm"
                                                        onClick={() =>
                                                            openReviewDialog(
                                                                item,
                                                            )
                                                        }
                                                    >
                                                        {item.can_act &&
                                                        canDecide
                                                            ? 'Tinjau & Putuskan'
                                                            : 'Detail'}
                                                    </Button>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>

                        <div className="space-y-3 md:hidden">
                            {items.map((item) => {
                                const leave = item.leave_request;
                                const leaveStatus =
                                    LEAVE_STATUS_CONFIG[leave.status];

                                return (
                                    <div
                                        key={item.id}
                                        className="rounded-lg border bg-card p-4"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <div className="font-medium">
                                                    {leave.member.name}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {leave.unit?.name ??
                                                        'Tanpa Unit'}
                                                </div>
                                            </div>
                                            <Badge
                                                variant="outline"
                                                className={
                                                    leaveStatus.className
                                                }
                                            >
                                                {leaveStatus.label}
                                            </Badge>
                                        </div>

                                        <div className="mt-3 space-y-1 text-xs text-muted-foreground">
                                            <div>
                                                <span className="font-medium text-foreground">
                                                    {
                                                        REQUEST_TYPE_LABELS[
                                                            leave.request_type
                                                        ]
                                                    }
                                                </span>{' '}
                                                <span className="tabular-nums">
                                                    ({leave.total_days} hari:{' '}
                                                    {leave.start_date} s.d.{' '}
                                                    {leave.end_date})
                                                </span>
                                            </div>
                                            <div>
                                                Langkah {item.step_order}/
                                                {item.total_steps}:{' '}
                                                {item.step_name}
                                            </div>
                                            {(item.approvable_kind ===
                                                'leave' ||
                                                !item.approvable_kind) &&
                                                (leave.has_attachment ||
                                                    leave.ocr_payload) && (
                                                    <div className="pt-1">
                                                        <LeaveOcrStatusBadge
                                                            ocrPayload={
                                                                leave.ocr_payload
                                                            }
                                                            hasAttachment={
                                                                leave.has_attachment
                                                            }
                                                        />
                                                    </div>
                                                )}
                                        </div>

                                        <div className="mt-3 flex items-center justify-between gap-2 border-t pt-3">
                                            {item.via_delegation ? (
                                                <Badge
                                                    variant="outline"
                                                    className="border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300"
                                                >
                                                    Via Delegasi Plt.
                                                </Badge>
                                            ) : (
                                                <span />
                                            )}
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant={
                                                    item.can_act && canDecide
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                onClick={() =>
                                                    openReviewDialog(item)
                                                }
                                            >
                                                {item.can_act && canDecide
                                                    ? 'Tinjau & Putuskan'
                                                    : 'Detail'}
                                            </Button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </>
                )}
            </div>

            <Dialog
                open={selectedItem !== null}
                onOpenChange={(open) => {
                    if (!open && !decisionForm.processing) {
                        setSelectedItem(null);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    {selectedItem && (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    Tinjau Pengajuan:{' '}
                                    {selectedItem.leave_request.member.name}
                                </DialogTitle>
                                <DialogDescription>
                                    {selectedItem.step_name} (Langkah{' '}
                                    {selectedItem.step_order} dari{' '}
                                    {selectedItem.total_steps})
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-4">
                                {decisionFormErrors.decision && (
                                    <Alert variant="destructive">
                                        <AlertCircle
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        <AlertDescription>
                                            {decisionFormErrors.decision}
                                        </AlertDescription>
                                    </Alert>
                                )}

                                {selectedItem.via_delegation && (
                                    <div className="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200">
                                        Anda bertindak sebagai Pelaksana Tugas
                                        (Plt.) atas delegasi aktif dari{' '}
                                        <span className="font-medium">
                                            {selectedItem.delegation_from_name}
                                        </span>
                                        .
                                    </div>
                                )}

                                <div className="grid grid-cols-1 gap-3 rounded-md border bg-muted/20 p-3 text-xs sm:grid-cols-2">
                                    <div>
                                        <span className="text-muted-foreground">
                                            Jenis Pengajuan
                                        </span>
                                        <p className="mt-0.5 font-medium">
                                            {
                                                REQUEST_TYPE_LABELS[
                                                    selectedItem.leave_request
                                                        .request_type
                                                ]
                                            }
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            Rentang Tanggal
                                        </span>
                                        <p className="mt-0.5 font-medium tabular-nums">
                                            {
                                                selectedItem.leave_request
                                                    .start_date
                                            }{' '}
                                            s.d.{' '}
                                            {
                                                selectedItem.leave_request
                                                    .end_date
                                            }{' '}
                                            (
                                            {
                                                selectedItem.leave_request
                                                    .total_days
                                            }{' '}
                                            hari)
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            Unit Kerja
                                        </span>
                                        <p className="mt-0.5 font-medium">
                                            {selectedItem.leave_request.unit
                                                ?.name ?? 'Tanpa Unit'}
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            Alur Persetujuan
                                        </span>
                                        <p className="mt-0.5 font-medium">
                                            {selectedItem.leave_request
                                                .workflow_name ?? '-'}
                                        </p>
                                    </div>
                                    <div className="sm:col-span-2">
                                        <span className="text-muted-foreground">
                                            Keterangan Pemohon
                                        </span>
                                        <p className="mt-0.5 whitespace-pre-line text-foreground">
                                            {selectedItem.leave_request
                                                .reason ?? '-'}
                                        </p>
                                    </div>
                                </div>

                                {(selectedItem.approvable_kind === 'leave' ||
                                    !selectedItem.approvable_kind) && (
                                    <LeaveOcrDetailsCard
                                        leaveRequestId={
                                            selectedItem.leave_request.id
                                        }
                                        hasAttachment={
                                            selectedItem.leave_request
                                                .has_attachment
                                        }
                                        attachmentName={
                                            selectedItem.leave_request
                                                .attachment_name
                                        }
                                        ocrPayload={
                                            selectedItem.leave_request
                                                .ocr_payload
                                        }
                                    />
                                )}

                                {selectedItem.leave_request.custom_data &&
                                    Object.keys(
                                        selectedItem.leave_request.custom_data,
                                    ).length > 0 && (
                                        <div className="space-y-2 rounded-md border p-3">
                                            <div className="flex items-center gap-1.5 text-xs font-medium">
                                                <FileText
                                                    className="size-3.5 text-muted-foreground"
                                                    aria-hidden="true"
                                                />
                                                <span>
                                                    Data Formulir Dinamis
                                                </span>
                                            </div>
                                            <div className="grid grid-cols-1 gap-2 text-xs sm:grid-cols-2">
                                                {Object.entries(
                                                    selectedItem.leave_request
                                                        .custom_data,
                                                ).map(([key, value]) => {
                                                    const schemaField =
                                                        selectedItem.leave_request.custom_fields_schema.find(
                                                            (f) =>
                                                                f.key === key,
                                                        );

                                                    return (
                                                        <div key={key}>
                                                            <span className="text-muted-foreground">
                                                                {schemaField?.label ??
                                                                    key}
                                                            </span>
                                                            <p className="mt-0.5 font-medium">
                                                                {formatCustomFieldValue(
                                                                    value,
                                                                )}
                                                            </p>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    )}

                                <div className="space-y-2 rounded-md border p-3">
                                    <p className="text-xs font-medium">
                                        Jejak Rantai Persetujuan
                                    </p>
                                    <div className="space-y-2">
                                        {selectedItem.leave_request.approvals.map(
                                            (step) => (
                                                <div
                                                    key={step.id}
                                                    className="flex items-start justify-between gap-2 rounded-md border bg-muted/20 px-3 py-2 text-xs"
                                                >
                                                    <div>
                                                        <div className="font-medium">
                                                            <span className="tabular-nums">
                                                                #
                                                                {
                                                                    step.step_order
                                                                }
                                                            </span>{' '}
                                                            {step.step_name}
                                                        </div>
                                                        <div className="mt-0.5 text-muted-foreground">
                                                            {step.acted_by_member_name
                                                                ? `Diproses oleh ${step.acted_by_member_name}${step.delegation_from_name ? ` (Plt. ${step.delegation_from_name})` : ''}`
                                                                : step.assigned_member_name
                                                                  ? `Penanggung jawab: ${step.assigned_member_name}`
                                                                  : step.approver_role_name
                                                                    ? `Peran: ${step.approver_role_name}`
                                                                    : 'Menunggu penanggung jawab'}
                                                        </div>
                                                        {step.decision_notes && (
                                                            <p className="mt-1 text-foreground">
                                                                Catatan:{' '}
                                                                {
                                                                    step.decision_notes
                                                                }
                                                            </p>
                                                        )}
                                                    </div>
                                                    <div className="text-right">
                                                        <Badge variant="outline">
                                                            {
                                                                STEP_STATUS_LABELS[
                                                                    step.status
                                                                ]
                                                            }
                                                        </Badge>
                                                        {step.acted_at && (
                                                            <div className="mt-1 text-[11px] text-muted-foreground tabular-nums">
                                                                {formatDateTime(
                                                                    step.acted_at,
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                            ),
                                        )}
                                    </div>
                                </div>

                                {selectedItem.can_act && canDecide ? (
                                    <div className="space-y-2">
                                        <Label htmlFor="decision_notes">
                                            Catatan Keputusan (wajib diisi jika
                                            menolak)
                                        </Label>
                                        <textarea
                                            id="decision_notes"
                                            rows={3}
                                            value={
                                                decisionForm.data.decision_notes
                                            }
                                            onChange={(event) =>
                                                decisionForm.setData(
                                                    'decision_notes',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="Tuliskan catatan persetujuan atau alasan penolakan..."
                                            disabled={decisionForm.processing}
                                            className="flex min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50"
                                        />
                                        <InputError
                                            message={
                                                decisionForm.errors
                                                    .decision_notes
                                            }
                                        />
                                    </div>
                                ) : (
                                    <div className="flex items-center gap-2 rounded-md border bg-muted/20 px-3 py-2 text-xs text-muted-foreground">
                                        <Clock
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                        <span>
                                            Keputusan pada langkah ini sudah
                                            tercatat pada{' '}
                                            {formatDateTime(
                                                selectedItem.acted_at,
                                            )}
                                            .
                                        </span>
                                    </div>
                                )}
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setSelectedItem(null)}
                                    disabled={decisionForm.processing}
                                >
                                    Tutup
                                </Button>

                                {selectedItem.can_act && canDecide && (
                                    <>
                                        <Button
                                            type="button"
                                            variant="destructive"
                                            onClick={() =>
                                                submitDecision('reject')
                                            }
                                            disabled={decisionForm.processing}
                                        >
                                            {decisionForm.processing ? (
                                                <Spinner
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                            ) : (
                                                <XCircle
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                            )}
                                            Tolak
                                        </Button>
                                        <Button
                                            type="button"
                                            onClick={() =>
                                                submitDecision('approve')
                                            }
                                            disabled={decisionForm.processing}
                                        >
                                            {decisionForm.processing ? (
                                                <Spinner
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                            ) : (
                                                <CheckCircle2
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                            )}
                                            Setujui
                                        </Button>
                                    </>
                                )}
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
