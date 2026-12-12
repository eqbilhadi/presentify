import { Head, router } from '@inertiajs/react';
import {
    AlertCircle,
    Check,
    Copy,
    Eye,
    FileText,
    RotateCcw,
    Search,
} from 'lucide-react';
import { useState } from 'react';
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
import { index as systemAuditIndexRoute } from '@/routes/central/system-audit';
import type {
    AuditFilterOption,
    CentralAuditActorOption,
    CentralAuditFilters,
    CentralAuditLogItem,
    CentralAuditSummary,
    CentralAuditTenantOption,
} from '@/types';

type Props = {
    logs: CentralAuditLogItem[];
    summary: CentralAuditSummary;
    action_options: AuditFilterOption[];
    tenant_options: CentralAuditTenantOption[];
    actor_options: CentralAuditActorOption[];
    filters: CentralAuditFilters;
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatDateTime(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    }).format(parsed);
}

function actionBadgeClass(action: string): string {
    if (action.includes('deleted') || action.includes('detached')) {
        return 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
    }

    if (
        action.includes('impersonation') ||
        action.includes('status_toggled') ||
        action.includes('ai_quota')
    ) {
        return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
    }

    if (action.includes('created') || action.includes('attached')) {
        return 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
    }

    return 'border-border bg-muted/60 text-foreground';
}

function formatJsonBlock(payload: Record<string, unknown> | null): string {
    if (!payload) {
        return '';
    }

    try {
        return JSON.stringify(payload, null, 2);
    } catch {
        return 'Data tidak dapat diformat.';
    }
}

export default function CentralSystemAuditIndex({
    logs,
    summary,
    action_options: actionOptions,
    tenant_options: tenantOptions,
    actor_options: actorOptions,
    filters,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [dateFrom, setDateFrom] = useState(filters.date_from);
    const [dateTo, setDateTo] = useState(filters.date_to);
    const [isFiltering, setIsFiltering] = useState(false);
    const [filterError, setFilterError] = useState<string | null>(null);
    const [selectedLog, setSelectedLog] = useState<CentralAuditLogItem | null>(
        null,
    );
    const [copiedDetail, setCopiedDetail] = useState(false);

    const hasActiveFilter =
        filters.action !== '' ||
        filters.tenant_id !== '' ||
        filters.actor_user_id !== '' ||
        filters.date_from !== '' ||
        filters.date_to !== '' ||
        filters.search.trim() !== '';

    function navigateWithFilters(patch: Partial<CentralAuditFilters>) {
        const next: CentralAuditFilters = {
            action: patch.action ?? filters.action,
            tenant_id: patch.tenant_id ?? filters.tenant_id,
            actor_user_id: patch.actor_user_id ?? filters.actor_user_id,
            date_from: patch.date_from ?? dateFrom,
            date_to: patch.date_to ?? dateTo,
            search: patch.search ?? search,
        };

        const query: Record<string, string> = {};
        if (next.action !== '' && next.action !== 'all') {
            query.action = next.action;
        }
        if (next.tenant_id !== '' && next.tenant_id !== 'all') {
            query.tenant_id = next.tenant_id;
        }
        if (next.actor_user_id !== '' && next.actor_user_id !== 'all') {
            query.actor_user_id = next.actor_user_id;
        }
        if (next.date_from !== '') {
            query.date_from = next.date_from;
        }
        if (next.date_to !== '') {
            query.date_to = next.date_to;
        }
        if (next.search.trim() !== '') {
            query.search = next.search.trim();
        }

        setIsFiltering(true);
        setFilterError(null);

        router.get(
            systemAuditIndexRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onError: () =>
                    setFilterError(
                        'Gagal memuat catatan audit sistem. Silakan coba lagi.',
                    ),
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleSearchSubmit(event: React.FormEvent) {
        event.preventDefault();
        navigateWithFilters({
            search,
            date_from: dateFrom,
            date_to: dateTo,
        });
    }

    function handleResetFilters() {
        setSearch('');
        setDateFrom('');
        setDateTo('');
        navigateWithFilters({
            action: '',
            tenant_id: '',
            actor_user_id: '',
            date_from: '',
            date_to: '',
            search: '',
        });
    }

    async function handleCopyPayload() {
        if (!selectedLog || typeof navigator === 'undefined') {
            return;
        }

        try {
            const payload = JSON.stringify(
                {
                    id: selectedLog.id,
                    action: selectedLog.action,
                    actor: selectedLog.actor_email ?? selectedLog.actor_name,
                    tenant: selectedLog.tenant_name ?? selectedLog.tenant_id,
                    summary: selectedLog.summary,
                    before: selectedLog.before_json,
                    after: selectedLog.after_json,
                    metadata: selectedLog.metadata_json,
                    ip_address: selectedLog.ip_address,
                    created_at: selectedLog.created_at,
                },
                null,
                2,
            );

            await navigator.clipboard.writeText(payload);
            setCopiedDetail(true);
            window.setTimeout(() => setCopiedDetail(false), 2000);
        } catch {
            // Clipboard permission denied in non-secure context.
        }
    }

    return (
        <>
            <Head title="Audit Sistem Central" />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-2 border-b pb-5">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Audit Sistem Central
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Jejak aktivitas immutable tingkat platform untuk
                        provisioning instansi, pengaturan kuota AI, dan
                        perubahan akses Admin SaaS.
                    </p>
                </header>

                {filterError && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>{filterError}</AlertDescription>
                    </Alert>
                )}

                <section
                    aria-label="Ringkasan Audit Sistem"
                    className="grid grid-cols-2 gap-3 tabular-nums lg:grid-cols-4"
                >
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Catatan Sesuai Filter
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.total_filtered)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Aktivitas Hari Ini
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.today_count)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Event Instansi & Kuota AI
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.tenant_events_count)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Event Akses & Keamanan
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.security_events_count)}
                        </p>
                    </div>
                </section>

                <form
                    onSubmit={handleSearchSubmit}
                    className="space-y-3 rounded-lg border border-border bg-card p-4"
                >
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="space-y-1 sm:col-span-2">
                            <Label
                                htmlFor="central-audit-search"
                                className="text-xs text-muted-foreground"
                            >
                                Pencarian
                            </Label>
                            <div className="relative">
                                <Search
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <Input
                                    id="central-audit-search"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder="Cari ringkasan, nama instansi, atau email aktor..."
                                    className="pl-9"
                                />
                            </div>
                        </div>

                        <div className="space-y-1">
                            <Label
                                htmlFor="central-audit-action"
                                className="text-xs text-muted-foreground"
                            >
                                Jenis Aksi
                            </Label>
                            <Select
                                value={filters.action || 'all'}
                                onValueChange={(value) =>
                                    navigateWithFilters({
                                        action: value === 'all' ? '' : value,
                                    })
                                }
                                disabled={isFiltering}
                            >
                                <SelectTrigger
                                    id="central-audit-action"
                                    className="h-9 w-full"
                                >
                                    <SelectValue placeholder="Semua aksi" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua Aksi
                                    </SelectItem>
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
                            <Label
                                htmlFor="central-audit-tenant"
                                className="text-xs text-muted-foreground"
                            >
                                Instansi
                            </Label>
                            <Select
                                value={filters.tenant_id || 'all'}
                                onValueChange={(value) =>
                                    navigateWithFilters({
                                        tenant_id: value === 'all' ? '' : value,
                                    })
                                }
                                disabled={isFiltering}
                            >
                                <SelectTrigger
                                    id="central-audit-tenant"
                                    className="h-9 w-full"
                                >
                                    <SelectValue placeholder="Semua instansi" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua Instansi
                                    </SelectItem>
                                    {tenantOptions.map((tenant) => (
                                        <SelectItem
                                            key={tenant.id}
                                            value={tenant.id}
                                        >
                                            {tenant.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="space-y-1">
                            <Label
                                htmlFor="central-audit-actor"
                                className="text-xs text-muted-foreground"
                            >
                                Aktor
                            </Label>
                            <Select
                                value={filters.actor_user_id || 'all'}
                                onValueChange={(value) =>
                                    navigateWithFilters({
                                        actor_user_id:
                                            value === 'all' ? '' : value,
                                    })
                                }
                                disabled={isFiltering}
                            >
                                <SelectTrigger
                                    id="central-audit-actor"
                                    className="h-9 w-full"
                                >
                                    <SelectValue placeholder="Semua aktor" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Semua Aktor
                                    </SelectItem>
                                    {actorOptions.map((actor) => (
                                        <SelectItem
                                            key={actor.id}
                                            value={String(actor.id)}
                                        >
                                            {actor.name} ({actor.email})
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1">
                            <Label
                                htmlFor="central-audit-date-from"
                                className="text-xs text-muted-foreground"
                            >
                                Dari Tanggal
                            </Label>
                            <Input
                                id="central-audit-date-from"
                                type="date"
                                value={dateFrom}
                                onChange={(event) =>
                                    setDateFrom(event.target.value)
                                }
                                className="tabular-nums"
                            />
                        </div>

                        <div className="space-y-1">
                            <Label
                                htmlFor="central-audit-date-to"
                                className="text-xs text-muted-foreground"
                            >
                                Sampai Tanggal
                            </Label>
                            <Input
                                id="central-audit-date-to"
                                type="date"
                                value={dateTo}
                                onChange={(event) =>
                                    setDateTo(event.target.value)
                                }
                                className="tabular-nums"
                            />
                        </div>

                        <div className="flex items-end gap-2">
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={isFiltering}
                                className="min-h-10 flex-1 sm:min-h-9"
                            >
                                {isFiltering ? (
                                    <Spinner className="mr-1.5 size-3.5" />
                                ) : null}
                                Terapkan
                            </Button>
                            {hasActiveFilter && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={handleResetFilters}
                                    disabled={isFiltering}
                                    className="min-h-10 sm:min-h-9"
                                >
                                    <RotateCcw
                                        className="mr-1.5 size-3.5"
                                        aria-hidden="true"
                                    />
                                    Reset
                                </Button>
                            )}
                        </div>
                    </div>
                </form>

                {logs.length === 0 ? (
                    <div className="rounded-lg border border-dashed border-border bg-muted/20 px-6 py-10 text-center">
                        <FileText
                            className="mx-auto size-8 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <p className="mt-3 text-sm font-medium text-foreground">
                            {hasActiveFilter
                                ? 'Tidak ada catatan audit yang cocok dengan filter'
                                : 'Belum ada catatan audit sistem Central'}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {hasActiveFilter
                                ? 'Ubah atau bersihkan filter pencarian, aksi, instansi, atau rentang tanggal.'
                                : 'Setiap perubahan instansi, kuota AI, peran, dan pengguna Central akan tercatat otomatis secara immutable di sini.'}
                        </p>
                        {hasActiveFilter && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={handleResetFilters}
                                className="mt-4"
                            >
                                Reset Filter
                            </Button>
                        )}
                    </div>
                ) : (
                    <>
                        <div className="hidden overflow-x-auto rounded-lg border border-border bg-card md:block">
                            <table className="w-full border-collapse text-left text-xs">
                                <thead className="border-b border-border bg-muted/40 text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">
                                            Waktu
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Aktor
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Aksi & Konteks
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Ringkasan
                                        </th>
                                        <th className="px-4 py-3 text-right font-medium">
                                            Detail
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border tabular-nums">
                                    {logs.map((log) => (
                                        <tr
                                            key={log.id}
                                            className="hover:bg-muted/20"
                                        >
                                            <td className="px-4 py-3 align-top whitespace-nowrap text-muted-foreground">
                                                {formatDateTime(log.created_at)}
                                            </td>
                                            <td className="px-4 py-3 align-top">
                                                <div className="font-medium text-foreground">
                                                    {log.actor_name}
                                                </div>
                                                {log.actor_email && (
                                                    <div className="mt-0.5 text-muted-foreground">
                                                        {log.actor_email}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 align-top">
                                                <Badge
                                                    variant="outline"
                                                    className={actionBadgeClass(
                                                        log.action,
                                                    )}
                                                >
                                                    {log.action_label}
                                                </Badge>
                                                <div className="mt-1 text-[11px] text-muted-foreground">
                                                    {log.tenant_name ??
                                                        (log.tenant_id
                                                            ? `Tenant ${log.tenant_id.slice(0, 8)}`
                                                            : 'Platform Central')}
                                                </div>
                                            </td>
                                            <td className="max-w-md px-4 py-3 align-top">
                                                <p className="text-foreground">
                                                    {log.summary ??
                                                        log.auditable_label ??
                                                        '-'}
                                                </p>
                                                {log.auditable_label &&
                                                    log.summary && (
                                                        <p className="mt-0.5 text-[11px] text-muted-foreground">
                                                            Target:{' '}
                                                            {
                                                                log.auditable_label
                                                            }
                                                        </p>
                                                    )}
                                            </td>
                                            <td className="px-4 py-3 text-right align-top">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => {
                                                        setCopiedDetail(false);
                                                        setSelectedLog(log);
                                                    }}
                                                >
                                                    <Eye
                                                        className="mr-1.5 size-3.5"
                                                        aria-hidden="true"
                                                    />
                                                    Rincian
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="space-y-3 tabular-nums md:hidden">
                            {logs.map((log) => (
                                <div
                                    key={log.id}
                                    className="space-y-2.5 rounded-lg border border-border bg-card p-4 text-xs"
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <Badge
                                            variant="outline"
                                            className={actionBadgeClass(
                                                log.action,
                                            )}
                                        >
                                            {log.action_label}
                                        </Badge>
                                        <span className="text-muted-foreground">
                                            {formatDateTime(log.created_at)}
                                        </span>
                                    </div>

                                    <p className="text-sm text-foreground">
                                        {log.summary ??
                                            log.auditable_label ??
                                            '-'}
                                    </p>

                                    <div className="flex flex-wrap items-center justify-between gap-2 text-muted-foreground">
                                        <span>
                                            Aktor:{' '}
                                            <strong className="text-foreground">
                                                {log.actor_name}
                                            </strong>
                                        </span>
                                        <span>
                                            {log.tenant_name ??
                                                'Platform Central'}
                                        </span>
                                    </div>

                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            setCopiedDetail(false);
                                            setSelectedLog(log);
                                        }}
                                        className="min-h-11 w-full"
                                    >
                                        <Eye
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                        Lihat Rincian Perubahan
                                    </Button>
                                </div>
                            ))}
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
                <DialogContent className="max-h-[88vh] overflow-y-auto sm:max-w-3xl">
                    {selectedLog && (
                        <>
                            <DialogHeader>
                                <div className="flex flex-wrap items-center gap-2 pr-6">
                                    <DialogTitle className="text-base">
                                        Rincian Audit #{selectedLog.id}
                                    </DialogTitle>
                                    <Badge
                                        variant="outline"
                                        className={actionBadgeClass(
                                            selectedLog.action,
                                        )}
                                    >
                                        {selectedLog.action_label}
                                    </Badge>
                                </div>
                                <DialogDescription className="text-xs">
                                    {selectedLog.summary ??
                                        selectedLog.auditable_label ??
                                        selectedLog.action}
                                </DialogDescription>
                            </DialogHeader>

                            <dl className="grid grid-cols-1 gap-2.5 rounded-md border border-border bg-muted/20 p-3.5 text-xs tabular-nums sm:grid-cols-2">
                                <div>
                                    <dt className="text-muted-foreground">
                                        Waktu Pencatatan
                                    </dt>
                                    <dd className="mt-0.5 font-medium text-foreground">
                                        {formatDateTime(selectedLog.created_at)}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Aktor
                                    </dt>
                                    <dd className="mt-0.5 font-medium text-foreground">
                                        {selectedLog.actor_name}
                                        {selectedLog.actor_email
                                            ? ` (${selectedLog.actor_email})`
                                            : ''}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Konteks Instansi
                                    </dt>
                                    <dd className="mt-0.5 font-medium text-foreground">
                                        {selectedLog.tenant_name ??
                                            (selectedLog.tenant_id
                                                ? `Tenant ${selectedLog.tenant_id}`
                                                : 'Platform Central')}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Alamat IP
                                    </dt>
                                    <dd className="mt-0.5 font-mono text-foreground">
                                        {selectedLog.ip_address ?? '-'}
                                    </dd>
                                </div>
                                <div className="sm:col-span-2">
                                    <dt className="text-muted-foreground">
                                        Target Entitas
                                    </dt>
                                    <dd className="mt-0.5 font-mono text-[11px] break-all text-foreground">
                                        {selectedLog.auditable_type}
                                        {selectedLog.auditable_id
                                            ? ` #${selectedLog.auditable_id}`
                                            : ''}
                                        {selectedLog.auditable_label
                                            ? ` (${selectedLog.auditable_label})`
                                            : ''}
                                    </dd>
                                </div>
                                {selectedLog.user_agent && (
                                    <div className="sm:col-span-2">
                                        <dt className="text-muted-foreground">
                                            User Agent
                                        </dt>
                                        <dd className="mt-0.5 text-[11px] break-all text-muted-foreground">
                                            {selectedLog.user_agent}
                                        </dd>
                                    </div>
                                )}
                            </dl>

                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <p className="text-xs font-medium text-foreground">
                                        Sebelum (before_json)
                                    </p>
                                    {selectedLog.before_json ? (
                                        <pre className="max-h-60 overflow-auto rounded-md border border-border bg-muted/40 p-3 font-mono text-[11px] leading-relaxed text-foreground">
                                            {formatJsonBlock(
                                                selectedLog.before_json,
                                            )}
                                        </pre>
                                    ) : (
                                        <div className="rounded-md border border-dashed border-border bg-muted/10 p-3 text-xs text-muted-foreground">
                                            Tidak ada snapshot sebelum perubahan
                                            (event pembuatan).
                                        </div>
                                    )}
                                </div>

                                <div className="space-y-1.5">
                                    <p className="text-xs font-medium text-foreground">
                                        Sesudah (after_json)
                                    </p>
                                    {selectedLog.after_json ? (
                                        <pre className="max-h-60 overflow-auto rounded-md border border-border bg-muted/40 p-3 font-mono text-[11px] leading-relaxed text-foreground">
                                            {formatJsonBlock(
                                                selectedLog.after_json,
                                            )}
                                        </pre>
                                    ) : (
                                        <div className="rounded-md border border-dashed border-border bg-muted/10 p-3 text-xs text-muted-foreground">
                                            Tidak ada snapshot sesudah perubahan
                                            (event penghapusan).
                                        </div>
                                    )}
                                </div>
                            </div>

                            {selectedLog.metadata_json && (
                                <div className="space-y-1.5">
                                    <p className="text-xs font-medium text-foreground">
                                        Metadata Tambahan
                                    </p>
                                    <pre className="max-h-40 overflow-auto rounded-md border border-border bg-muted/40 p-3 font-mono text-[11px] leading-relaxed text-foreground">
                                        {formatJsonBlock(
                                            selectedLog.metadata_json,
                                        )}
                                    </pre>
                                </div>
                            )}

                            <DialogFooter className="gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => void handleCopyPayload()}
                                >
                                    {copiedDetail ? (
                                        <>
                                            <Check
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                            Tersalin
                                        </>
                                    ) : (
                                        <>
                                            <Copy
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                            Salin JSON
                                        </>
                                    )}
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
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
