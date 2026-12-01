import { Head, router } from '@inertiajs/react';
import {
    Activity,
    ChevronLeft,
    ChevronRight,
    Eye,
    Lock,
    RotateCcw,
    Search,
} from 'lucide-react';
import { useState } from 'react';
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
import { index as auditLogsIndexRoute } from '@/routes/tenant/audit-logs';
import type {
    AuditFilterOption,
    AuditPagination,
    AuditSummary,
    AuditTrailItem,
} from '@/types';

type Props = {
    logs: AuditTrailItem[];
    pagination: AuditPagination;
    summary: AuditSummary;
    actionOptions: AuditFilterOption[];
    entityOptions: AuditFilterOption[];
    filters: {
        search: string;
        action: string;
        entity_type: string;
        date_from: string;
        date_to: string;
    };
};

const ACTION_BADGE_MAP: Record<string, { label: string; className: string }> = {
    created: {
        label: 'Dibuat',
        className:
            'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
    updated: {
        label: 'Diubah',
        className:
            'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300',
    },
    deleted: {
        label: 'Dihapus',
        className:
            'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    },
    restored: {
        label: 'Dipulihkan',
        className:
            'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
    },
};

function formatTimestamp(iso: string): string {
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
        second: '2-digit',
    });
}

function formatJsonValue(value: unknown): string {
    if (value === null || value === undefined) {
        return 'null';
    }

    if (typeof value === 'boolean') {
        return value ? 'true' : 'false';
    }

    if (typeof value === 'string' || typeof value === 'number') {
        return String(value);
    }

    try {
        return JSON.stringify(value, null, 2);
    } catch {
        return '[Objek JSON]';
    }
}

export default function AuditLogIndex({
    logs,
    pagination,
    summary,
    actionOptions,
    entityOptions,
    filters,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [dateFrom, setDateFrom] = useState(filters.date_from);
    const [dateTo, setDateTo] = useState(filters.date_to);
    const [selectedLog, setSelectedLog] = useState<AuditTrailItem | null>(null);

    const hasActiveFilters =
        filters.search !== '' ||
        filters.action !== 'all' ||
        filters.entity_type !== 'all' ||
        filters.date_from !== '' ||
        filters.date_to !== '';

    const navigateWithFilters = (next: {
        search?: string;
        action?: string;
        entity_type?: string;
        date_from?: string;
        date_to?: string;
        page?: number;
    }) => {
        const nextAction = next.action ?? filters.action;
        const nextEntityType = next.entity_type ?? filters.entity_type;

        router.get(
            auditLogsIndexRoute.url({
                query: {
                    search: (next.search ?? search) || undefined,
                    action: nextAction === 'all' ? undefined : nextAction,
                    entity_type:
                        nextEntityType === 'all' ? undefined : nextEntityType,
                    date_from: (next.date_from ?? dateFrom) || undefined,
                    date_to: (next.date_to ?? dateTo) || undefined,
                    page: next.page && next.page > 1 ? next.page : undefined,
                },
            }),
            {},
            {
                preserveState: true,
                replace: true,
            },
        );
    };

    const resetFilters = () => {
        setSearch('');
        setDateFrom('');
        setDateTo('');
        router.get(auditLogsIndexRoute.url(), {}, { replace: true });
    };

    const diffKeys = selectedLog
        ? Array.from(
              new Set([
                  ...Object.keys(selectedLog.before_json ?? {}),
                  ...Object.keys(selectedLog.after_json ?? {}),
              ]),
          )
        : [];

    return (
        <>
            <Head title="Log Audit Aktivitas" />

            <div className="space-y-6 p-4 md:p-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <Activity
                                className="size-5 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="text-xl font-semibold tracking-tight">
                                Log Audit Aktivitas
                            </h1>
                            <Badge variant="outline" className="gap-1 text-xs">
                                <Lock
                                    className="size-3 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                Immutable (Append-Only)
                            </Badge>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Rekam jejak perubahan data sensitif dan transaksi
                            alur persetujuan yang tidak dapat diubah maupun
                            dihapus.
                        </p>
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Total Catatan Audit
                        </p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {summary.total}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Aktivitas Hari Ini
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-sky-700 tabular-nums dark:text-sky-300">
                            {summary.today_count}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Buat / Ubah Data
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-300">
                            {summary.mutation_count}
                        </p>
                    </div>
                    <div className="rounded-lg border bg-card p-3.5">
                        <p className="text-xs text-muted-foreground">
                            Aktor Tercatat
                        </p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {summary.distinct_actors}
                        </p>
                    </div>
                </div>

                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        navigateWithFilters({ page: 1 });
                    }}
                    className="grid grid-cols-1 gap-3 rounded-lg border bg-card p-3.5 sm:grid-cols-2 lg:grid-cols-6"
                >
                    <div className="space-y-1 lg:col-span-2">
                        <Label htmlFor="audit-search" className="text-xs">
                            Pencarian
                        </Label>
                        <div className="relative">
                            <Search
                                className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Input
                                id="audit-search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Aktor, ringkasan, label, atau IP..."
                                className="pl-8"
                            />
                        </div>
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="audit-action" className="text-xs">
                            Aksi
                        </Label>
                        <Select
                            value={filters.action}
                            onValueChange={(value) =>
                                navigateWithFilters({ action: value, page: 1 })
                            }
                        >
                            <SelectTrigger id="audit-action" className="w-full">
                                <SelectValue placeholder="Semua aksi" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Semua Aksi</SelectItem>
                                {actionOptions.map((option) => (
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
                        <Label htmlFor="audit-entity" className="text-xs">
                            Entitas
                        </Label>
                        <Select
                            value={filters.entity_type}
                            onValueChange={(value) =>
                                navigateWithFilters({
                                    entity_type: value,
                                    page: 1,
                                })
                            }
                        >
                            <SelectTrigger id="audit-entity" className="w-full">
                                <SelectValue placeholder="Semua entitas" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Entitas
                                </SelectItem>
                                {entityOptions.map((option) => (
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
                        <Label htmlFor="audit-date-from" className="text-xs">
                            Dari Tanggal
                        </Label>
                        <Input
                            id="audit-date-from"
                            type="date"
                            value={dateFrom}
                            onChange={(event) =>
                                setDateFrom(event.target.value)
                            }
                        />
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="audit-date-to" className="text-xs">
                            Sampai Tanggal
                        </Label>
                        <div className="flex items-center gap-2">
                            <Input
                                id="audit-date-to"
                                type="date"
                                value={dateTo}
                                onChange={(event) =>
                                    setDateTo(event.target.value)
                                }
                            />
                            <Button type="submit" variant="outline" size="sm">
                                Filter
                            </Button>
                            {hasActiveFilters && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    onClick={resetFilters}
                                    aria-label="Reset filter audit"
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

                {logs.length === 0 ? (
                    <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                        <Activity
                            className="size-8 text-muted-foreground/60"
                            aria-hidden="true"
                        />
                        <h2 className="mt-3 text-sm font-medium">
                            {hasActiveFilters
                                ? 'Tidak ada catatan audit yang cocok'
                                : 'Belum ada catatan audit tercatat'}
                        </h2>
                        <p className="mt-1 max-w-md text-xs text-muted-foreground">
                            Setiap pembuatan, pembaruan, maupun penghapusan data
                            di instansi akan tercatat otomatis pada halaman ini.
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
                        <div className="hidden overflow-hidden rounded-lg border bg-card md:block">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-muted/40 text-xs text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">
                                            Waktu
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Aktor
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Aksi
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Entitas &amp; Ringkasan
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Alamat IP
                                        </th>
                                        <th className="px-4 py-3 text-right font-medium">
                                            Detail
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {logs.map((log) => {
                                        const badge = ACTION_BADGE_MAP[
                                            log.action
                                        ] ?? {
                                            label: log.action,
                                            className:
                                                'border-border bg-muted text-foreground',
                                        };

                                        return (
                                            <tr
                                                key={log.id}
                                                className="hover:bg-muted/20"
                                            >
                                                <td className="px-4 py-3 align-top text-xs whitespace-nowrap text-muted-foreground tabular-nums">
                                                    {formatTimestamp(
                                                        log.created_at,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="font-medium">
                                                        {log.actor_name}
                                                    </div>
                                                    {log.actor_position && (
                                                        <div className="text-xs text-muted-foreground">
                                                            {log.actor_position}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            badge.className
                                                        }
                                                    >
                                                        {badge.label}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <Badge variant="outline">
                                                            {log.entity_label}
                                                        </Badge>
                                                        {log.auditable_id && (
                                                            <span className="text-xs text-muted-foreground tabular-nums">
                                                                #
                                                                {
                                                                    log.auditable_id
                                                                }
                                                            </span>
                                                        )}
                                                    </div>
                                                    <div className="mt-1 text-xs text-foreground">
                                                        {log.summary ??
                                                            log.auditable_label ??
                                                            '-'}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top text-xs text-muted-foreground tabular-nums">
                                                    {log.ip_address ?? '-'}
                                                </td>
                                                <td className="px-4 py-3 text-right align-top">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setSelectedLog(log)
                                                        }
                                                    >
                                                        <Eye
                                                            className="size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Diff
                                                    </Button>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>

                        <div className="space-y-3 md:hidden">
                            {logs.map((log) => {
                                const badge = ACTION_BADGE_MAP[log.action] ?? {
                                    label: log.action,
                                    className:
                                        'border-border bg-muted text-foreground',
                                };

                                return (
                                    <div
                                        key={log.id}
                                        className="rounded-lg border bg-card p-4"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <div className="font-medium">
                                                    {log.actor_name}
                                                </div>
                                                <div className="text-xs text-muted-foreground tabular-nums">
                                                    {formatTimestamp(
                                                        log.created_at,
                                                    )}
                                                </div>
                                            </div>
                                            <Badge
                                                variant="outline"
                                                className={badge.className}
                                            >
                                                {badge.label}
                                            </Badge>
                                        </div>

                                        <div className="mt-2.5 flex items-center gap-1.5">
                                            <Badge variant="outline">
                                                {log.entity_label}
                                            </Badge>
                                            {log.auditable_id && (
                                                <span className="text-xs text-muted-foreground tabular-nums">
                                                    #{log.auditable_id}
                                                </span>
                                            )}
                                        </div>
                                        <p className="mt-1.5 text-xs text-foreground">
                                            {log.summary ??
                                                log.auditable_label ??
                                                '-'}
                                        </p>

                                        <div className="mt-3 flex items-center justify-between border-t pt-2.5 text-xs text-muted-foreground">
                                            <span className="tabular-nums">
                                                IP: {log.ip_address ?? '-'}
                                            </span>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setSelectedLog(log)
                                                }
                                            >
                                                Lihat Diff
                                            </Button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>

                        <div className="flex flex-col items-center justify-between gap-3 rounded-lg border bg-card px-4 py-3 text-xs sm:flex-row">
                            <span className="text-muted-foreground tabular-nums">
                                Menampilkan {pagination.from ?? 0} s.d.{' '}
                                {pagination.to ?? 0} dari {pagination.total}{' '}
                                catatan audit
                            </span>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={pagination.current_page <= 1}
                                    onClick={() =>
                                        navigateWithFilters({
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
                                        navigateWithFilters({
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
                open={selectedLog !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelectedLog(null);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                    {selectedLog && (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    Detail Audit #{selectedLog.id}:{' '}
                                    {selectedLog.entity_label}
                                </DialogTitle>
                                <DialogDescription className="tabular-nums">
                                    {formatTimestamp(selectedLog.created_at)}{' '}
                                    oleh {selectedLog.actor_name}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-4">
                                <div className="grid grid-cols-1 gap-3 rounded-md border bg-muted/20 p-3 text-xs sm:grid-cols-2">
                                    <div>
                                        <span className="text-muted-foreground">
                                            Ringkasan Peristiwa
                                        </span>
                                        <p className="mt-0.5 font-medium">
                                            {selectedLog.summary ?? '-'}
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            Target Model
                                        </span>
                                        <p className="mt-0.5 font-mono text-[11px]">
                                            {selectedLog.auditable_type} (#
                                            {selectedLog.auditable_id ?? '-'})
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            Alamat IP
                                        </span>
                                        <p className="mt-0.5 font-mono text-[11px] tabular-nums">
                                            {selectedLog.ip_address ?? '-'}
                                        </p>
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            User Agent
                                        </span>
                                        <p className="mt-0.5 truncate font-mono text-[11px]">
                                            {selectedLog.user_agent ?? '-'}
                                        </p>
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <p className="text-xs font-medium">
                                        Perubahan Atribut (Sebelum vs Sesudah)
                                    </p>

                                    {diffKeys.length === 0 ? (
                                        <div className="rounded-md border border-dashed px-4 py-6 text-center text-xs text-muted-foreground">
                                            Tidak ada payload perubahan atribut
                                            yang tercatat pada peristiwa ini.
                                        </div>
                                    ) : (
                                        <div className="overflow-hidden rounded-md border">
                                            <table className="w-full text-left text-xs">
                                                <thead className="border-b bg-muted/40 text-muted-foreground">
                                                    <tr>
                                                        <th className="px-3 py-2 font-medium">
                                                            Field
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Sebelum
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Sesudah
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y font-mono text-[11px]">
                                                    {diffKeys.map((key) => {
                                                        const beforeVal =
                                                            selectedLog
                                                                .before_json?.[
                                                                key
                                                            ];
                                                        const afterVal =
                                                            selectedLog
                                                                .after_json?.[
                                                                key
                                                            ];

                                                        return (
                                                            <tr key={key}>
                                                                <td className="px-3 py-2 align-top font-semibold text-foreground">
                                                                    {key}
                                                                </td>
                                                                <td className="px-3 py-2 align-top break-all whitespace-pre-wrap text-rose-700 dark:text-rose-300">
                                                                    {selectedLog.before_json
                                                                        ? formatJsonValue(
                                                                              beforeVal,
                                                                          )
                                                                        : '-'}
                                                                </td>
                                                                <td className="px-3 py-2 align-top break-all whitespace-pre-wrap text-emerald-700 dark:text-emerald-300">
                                                                    {selectedLog.after_json
                                                                        ? formatJsonValue(
                                                                              afterVal,
                                                                          )
                                                                        : '-'}
                                                                </td>
                                                            </tr>
                                                        );
                                                    })}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}
                                </div>

                                {selectedLog.metadata_json && (
                                    <div className="space-y-1.5">
                                        <p className="text-xs font-medium">
                                            Metadata Tambahan
                                        </p>
                                        <pre className="overflow-x-auto rounded-md border bg-muted/30 p-3 font-mono text-[11px]">
                                            {JSON.stringify(
                                                selectedLog.metadata_json,
                                                null,
                                                2,
                                            )}
                                        </pre>
                                    </div>
                                )}
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setSelectedLog(null)}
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
