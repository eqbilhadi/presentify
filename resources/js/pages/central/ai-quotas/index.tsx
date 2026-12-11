import { Head, router, useForm } from '@inertiajs/react';
import {
    Activity,
    AlertCircle,
    Building2,
    RotateCcw,
    ScrollText,
    Search,
    SlidersHorizontal,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import {
    index as aiQuotasIndexRoute,
    update as updateAiQuotaRoute,
} from '@/routes/central/ai-quotas';
import type {
    CentralAiFeatureBreakdown,
    CentralAiQuotaFilters,
    CentralAiQuotaSummary,
    CentralAiTenantOption,
    CentralAiTenantQuotaItem,
    CentralAiUsageLogItem,
} from '@/types';

type Props = {
    period_month: string;
    available_months: string[];
    default_monthly_token_limit: number;
    active_driver: string;
    summary: CentralAiQuotaSummary;
    feature_breakdown: CentralAiFeatureBreakdown[];
    tenants: CentralAiTenantQuotaItem[];
    logs: CentralAiUsageLogItem[];
    tenant_options: CentralAiTenantOption[];
    filters: CentralAiQuotaFilters;
};

type ActiveTab = 'quotas' | 'logs';

type QuotaFormState = {
    period_month: string;
    monthly_token_limit: string;
    is_enabled: boolean;
    reset_usage: boolean;
};

const FEATURE_LABELS: Record<string, string> = {
    fraud_scoring: 'Skor Fraud',
    ocr_document: 'OCR Surat',
    command_bar: 'Tanya Data',
    policy_draft: 'Draf Kebijakan',
};

const STATUS_BADGES: Record<string, { label: string; className: string }> = {
    success: {
        label: 'Berhasil',
        className:
            'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
    quota_exceeded: {
        label: 'Kuota Habis',
        className:
            'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
    },
    failed: {
        label: 'Gagal',
        className:
            'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    },
};

const DRIVER_LABELS: Record<string, string> = {
    gemini: 'Google Gemini',
    openai_compatible: 'OpenAI-Compatible',
    mock: 'Mock Deterministik',
};

const TOKEN_PRESETS = [250_000, 500_000, 1_000_000, 2_500_000];

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatMonthLabel(periodMonth: string): string {
    const [year, month] = periodMonth.split('-').map(Number);
    if (!year || !month) {
        return periodMonth;
    }

    const date = new Date(Date.UTC(year, month - 1, 1));

    return new Intl.DateTimeFormat('id-ID', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(date);
}

function formatDateTime(iso: string | null): string {
    if (!iso) {
        return 'Belum ada aktivitas';
    }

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
    }).format(parsed);
}

function progressBarClass(item: CentralAiTenantQuotaItem): string {
    if (!item.is_enabled) {
        return 'bg-muted-foreground/40';
    }
    if (item.usage_percent >= 100 || item.monthly_token_limit === 0) {
        return 'bg-rose-600 dark:bg-rose-500';
    }
    if (item.usage_percent >= 80) {
        return 'bg-amber-500';
    }

    return 'bg-primary';
}

export default function CentralAiQuotasIndex({
    period_month: periodMonth,
    available_months: availableMonths,
    default_monthly_token_limit: defaultMonthlyLimit,
    active_driver: activeDriver,
    summary,
    feature_breakdown: featureBreakdown,
    tenants,
    logs,
    tenant_options: tenantOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canUpdate = can('tenants.update');

    const [activeTab, setActiveTab] = useState<ActiveTab>(
        filters.log_tenant_id || filters.log_feature || filters.log_status
            ? 'logs'
            : 'quotas',
    );
    const [search, setSearch] = useState(filters.search);
    const [isLoadingFilters, setIsLoadingFilters] = useState(false);
    const [filterError, setFilterError] = useState<string | null>(null);

    const [editingTenant, setEditingTenant] =
        useState<CentralAiTenantQuotaItem | null>(null);

    const quotaForm = useForm<QuotaFormState>({
        period_month: periodMonth,
        monthly_token_limit: String(defaultMonthlyLimit),
        is_enabled: true,
        reset_usage: false,
    });

    const totalFailedAndBlocked =
        summary.failed_requests + summary.quota_exceeded_requests;

    const hasLogFilters =
        filters.log_tenant_id !== '' ||
        filters.log_feature !== '' ||
        filters.log_status !== '';

    const hasQuotaSearch = filters.search.trim() !== '';

    function navigateWithFilters(patch: Partial<CentralAiQuotaFilters>) {
        const next: CentralAiQuotaFilters = {
            period_month: patch.period_month ?? filters.period_month,
            search: patch.search ?? filters.search,
            log_tenant_id: patch.log_tenant_id ?? filters.log_tenant_id,
            log_feature: patch.log_feature ?? filters.log_feature,
            log_status: patch.log_status ?? filters.log_status,
        };

        const query: Record<string, string> = {
            period_month: next.period_month,
        };
        if (next.search.trim() !== '') {
            query.search = next.search.trim();
        }
        if (next.log_tenant_id !== '' && next.log_tenant_id !== 'all') {
            query.log_tenant_id = next.log_tenant_id;
        }
        if (next.log_feature !== '' && next.log_feature !== 'all') {
            query.log_feature = next.log_feature;
        }
        if (next.log_status !== '' && next.log_status !== 'all') {
            query.log_status = next.log_status;
        }

        setIsLoadingFilters(true);
        setFilterError(null);

        router.get(
            aiQuotasIndexRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onError: () =>
                    setFilterError(
                        'Gagal memuat data kuota AI untuk filter yang dipilih. Silakan coba lagi.',
                    ),
                onFinish: () => setIsLoadingFilters(false),
            },
        );
    }

    function handleSearchSubmit(event: React.FormEvent) {
        event.preventDefault();
        navigateWithFilters({ search });
    }

    function handleResetSearch() {
        setSearch('');
        navigateWithFilters({ search: '' });
    }

    function handleResetLogFilters() {
        navigateWithFilters({
            log_tenant_id: '',
            log_feature: '',
            log_status: '',
        });
    }

    function openEditDialog(item: CentralAiTenantQuotaItem) {
        setEditingTenant(item);
        quotaForm.clearErrors();
        quotaForm.setData({
            period_month: item.period_month,
            monthly_token_limit: String(item.monthly_token_limit),
            is_enabled: item.is_enabled,
            reset_usage: false,
        });
    }

    function submitQuotaUpdate(event: React.FormEvent) {
        event.preventDefault();
        if (!editingTenant || quotaForm.processing) {
            return;
        }

        quotaForm.transform((data) => ({
            period_month: data.period_month,
            monthly_token_limit: Number(data.monthly_token_limit || 0),
            is_enabled: data.is_enabled,
            reset_usage: data.reset_usage,
        }));

        quotaForm.patch(updateAiQuotaRoute.url(editingTenant.tenant_id), {
            preserveScroll: true,
            onSuccess: () => setEditingTenant(null),
        });
    }

    const errorMap = quotaForm.errors as Record<string, string | undefined>;

    return (
        <>
            <Head title="Kuota AI Tenant" />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Kuota AI Tenant
                        </h1>
                        <p className="text-sm text-muted-foreground tabular-nums">
                            Pantau pemakaian token bulanan dan atur batas kuota
                            AI per instansi. Driver aktif:{' '}
                            <span className="font-medium text-foreground">
                                {DRIVER_LABELS[activeDriver] ?? activeDriver}
                            </span>{' '}
                            (bawaan {formatNumber(defaultMonthlyLimit)}{' '}
                            token/bulan).
                        </p>
                    </div>

                    <div className="flex items-center gap-2">
                        <Label
                            htmlFor="ai-period-select"
                            className="text-xs whitespace-nowrap text-muted-foreground"
                        >
                            Periode
                        </Label>
                        <Select
                            value={periodMonth}
                            onValueChange={(value) =>
                                navigateWithFilters({ period_month: value })
                            }
                            disabled={isLoadingFilters}
                        >
                            <SelectTrigger
                                id="ai-period-select"
                                className="h-9 w-48"
                            >
                                <SelectValue placeholder="Pilih periode" />
                            </SelectTrigger>
                            <SelectContent>
                                {availableMonths.map((month) => (
                                    <SelectItem key={month} value={month}>
                                        {formatMonthLabel(month)} ({month})
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {isLoadingFilters && (
                            <Spinner
                                className="size-4 text-muted-foreground"
                                aria-label="Memuat data"
                            />
                        )}
                    </div>
                </header>

                {filterError && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>{filterError}</AlertDescription>
                    </Alert>
                )}

                <section
                    aria-label="Ringkasan Kuota AI"
                    className="grid grid-cols-1 gap-3 tabular-nums sm:grid-cols-2 lg:grid-cols-4"
                >
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Total Token Terpakai
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.total_tokens_used)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            dari total batas{' '}
                            {formatNumber(summary.total_token_limit)} token
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Instansi Layanan AI Aktif
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {summary.ai_enabled_tenants}{' '}
                            <span className="text-base font-normal text-muted-foreground">
                                / {summary.total_tenants}
                            </span>
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            Periode {formatMonthLabel(periodMonth)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Mendekati / Melebihi Batas
                        </p>
                        <p
                            className={`mt-1.5 text-2xl font-semibold tracking-tight ${
                                summary.near_or_over_limit_tenants > 0
                                    ? 'text-amber-700 dark:text-amber-400'
                                    : 'text-foreground'
                            }`}
                        >
                            {summary.near_or_over_limit_tenants}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            Pemakaian 80% ke atas atau limit 0
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Gagal / Kuota Habis
                        </p>
                        <p
                            className={`mt-1.5 text-2xl font-semibold tracking-tight ${
                                totalFailedAndBlocked > 0
                                    ? 'text-rose-700 dark:text-rose-400'
                                    : 'text-foreground'
                            }`}
                        >
                            {formatNumber(totalFailedAndBlocked)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            dari {formatNumber(summary.total_requests)}{' '}
                            permintaan ({formatNumber(summary.success_requests)}{' '}
                            berhasil)
                        </p>
                    </div>
                </section>

                <section
                    aria-label="Distribusi Pemakaian per Fitur"
                    className="rounded-lg border border-border bg-card p-4"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 pb-3">
                        <h2 className="text-sm font-medium text-foreground">
                            Distribusi Pemakaian per Fitur (
                            {formatMonthLabel(periodMonth)})
                        </h2>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            Total permintaan:{' '}
                            {formatNumber(summary.total_requests)}
                        </span>
                    </div>
                    <div className="grid grid-cols-1 gap-2.5 tabular-nums sm:grid-cols-2 lg:grid-cols-4">
                        {featureBreakdown.map((item) => (
                            <div
                                key={item.feature}
                                className="rounded-md border border-border/80 bg-muted/20 px-3 py-2.5"
                            >
                                <p className="text-xs font-medium text-foreground">
                                    {FEATURE_LABELS[item.feature] ??
                                        item.feature}
                                </p>
                                <div className="mt-1.5 flex items-baseline justify-between gap-2">
                                    <span className="text-sm font-semibold text-foreground">
                                        {formatNumber(item.tokens)} token
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {formatNumber(item.requests)} req
                                    </span>
                                </div>
                                <p className="mt-0.5 text-[11px] text-muted-foreground">
                                    Rata-rata latensi: {item.avg_latency_ms} ms
                                </p>
                            </div>
                        ))}
                    </div>
                </section>

                <div className="space-y-4">
                    <div
                        role="tablist"
                        aria-label="Panel Kuota AI"
                        className="inline-flex w-full rounded-md border border-border bg-muted/40 p-1 sm:w-auto"
                    >
                        <button
                            type="button"
                            role="tab"
                            aria-selected={activeTab === 'quotas'}
                            onClick={() => setActiveTab('quotas')}
                            className={`inline-flex flex-1 items-center justify-center gap-2 rounded-sm px-3.5 py-2 text-xs font-medium transition-colors sm:flex-none ${
                                activeTab === 'quotas'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            <Building2
                                className="size-3.5"
                                aria-hidden="true"
                            />
                            Kuota per Instansi ({tenants.length})
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={activeTab === 'logs'}
                            onClick={() => setActiveTab('logs')}
                            className={`inline-flex flex-1 items-center justify-center gap-2 rounded-sm px-3.5 py-2 text-xs font-medium transition-colors sm:flex-none ${
                                activeTab === 'logs'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            <ScrollText
                                className="size-3.5"
                                aria-hidden="true"
                            />
                            Log Pemakaian AI ({logs.length})
                        </button>
                    </div>

                    {activeTab === 'quotas' && (
                        <section
                            role="tabpanel"
                            aria-label="Daftar Kuota per Instansi"
                            className="space-y-4"
                        >
                            <form
                                onSubmit={handleSearchSubmit}
                                className="flex flex-col gap-2 sm:flex-row sm:items-center"
                            >
                                <div className="relative flex-1 sm:max-w-md">
                                    <Search
                                        className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <Label
                                        htmlFor="ai-tenant-search"
                                        className="sr-only"
                                    >
                                        Cari instansi
                                    </Label>
                                    <Input
                                        id="ai-tenant-search"
                                        value={search}
                                        onChange={(event) =>
                                            setSearch(event.target.value)
                                        }
                                        placeholder="Cari nama instansi, slug, atau email..."
                                        className="pl-9"
                                    />
                                </div>
                                <div className="flex items-center gap-2">
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="secondary"
                                        disabled={isLoadingFilters}
                                        className="min-h-10 sm:min-h-9"
                                    >
                                        Cari
                                    </Button>
                                    {hasQuotaSearch && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            onClick={handleResetSearch}
                                            disabled={isLoadingFilters}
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
                            </form>

                            {tenants.length === 0 ? (
                                <div className="rounded-lg border border-dashed border-border bg-muted/20 px-6 py-10 text-center">
                                    <Activity
                                        className="mx-auto size-8 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <p className="mt-3 text-sm font-medium text-foreground">
                                        {hasQuotaSearch
                                            ? 'Tidak ada instansi yang cocok dengan pencarian'
                                            : 'Belum ada instansi terdaftar'}
                                    </p>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {hasQuotaSearch
                                            ? `Tidak ditemukan instansi dengan kata kunci "${filters.search}".`
                                            : 'Kuota AI akan otomatis tampil setelah instansi terdaftar pada sistem Central.'}
                                    </p>
                                    {hasQuotaSearch && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={handleResetSearch}
                                            className="mt-4"
                                        >
                                            Reset Pencarian
                                        </Button>
                                    )}
                                </div>
                            ) : (
                                <>
                                    <div className="hidden overflow-x-auto rounded-lg border border-border bg-card md:block">
                                        <table className="w-full border-collapse text-left text-sm">
                                            <thead className="border-b border-border bg-muted/40 text-xs text-muted-foreground">
                                                <tr>
                                                    <th className="px-4 py-3 font-medium">
                                                        Instansi
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Pemakaian Token
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Sisa Kuota
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Aktivitas
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Status AI
                                                    </th>
                                                    {canUpdate && (
                                                        <th className="px-4 py-3 text-right font-medium">
                                                            Aksi
                                                        </th>
                                                    )}
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-border tabular-nums">
                                                {tenants.map((item) => {
                                                    const barWidth = Math.min(
                                                        100,
                                                        Math.max(
                                                            0,
                                                            item.usage_percent,
                                                        ),
                                                    );

                                                    return (
                                                        <tr
                                                            key={item.tenant_id}
                                                            className="hover:bg-muted/20"
                                                        >
                                                            <td className="px-4 py-3.5 align-top">
                                                                <div className="font-medium text-foreground">
                                                                    {item.name}
                                                                </div>
                                                                <div className="mt-0.5 text-xs text-muted-foreground">
                                                                    {item.slug}
                                                                    {item.contact_email
                                                                        ? ` (${item.contact_email})`
                                                                        : ''}
                                                                </div>
                                                            </td>
                                                            <td className="min-w-56 px-4 py-3.5 align-top">
                                                                <div className="flex items-baseline justify-between gap-2 text-xs">
                                                                    <span className="font-medium text-foreground">
                                                                        {formatNumber(
                                                                            item.tokens_used,
                                                                        )}{' '}
                                                                        /{' '}
                                                                        {formatNumber(
                                                                            item.monthly_token_limit,
                                                                        )}
                                                                    </span>
                                                                    <span className="text-muted-foreground">
                                                                        {item.usage_percent.toFixed(
                                                                            1,
                                                                        )}
                                                                        %
                                                                    </span>
                                                                </div>
                                                                <div className="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-muted">
                                                                    <div
                                                                        className={`h-full rounded-full transition-all ${progressBarClass(item)}`}
                                                                        style={{
                                                                            width: `${barWidth}%`,
                                                                        }}
                                                                    />
                                                                </div>
                                                                {!item.has_quota_record && (
                                                                    <p className="mt-1 text-[11px] text-muted-foreground">
                                                                        Menggunakan
                                                                        batas
                                                                        bawaan
                                                                    </p>
                                                                )}
                                                            </td>
                                                            <td className="px-4 py-3.5 align-top text-xs">
                                                                <span className="font-medium text-foreground">
                                                                    {formatNumber(
                                                                        item.remaining_tokens,
                                                                    )}
                                                                </span>
                                                                <span className="block text-muted-foreground">
                                                                    token
                                                                </span>
                                                            </td>
                                                            <td className="px-4 py-3.5 align-top text-xs">
                                                                <div className="text-foreground">
                                                                    {formatNumber(
                                                                        item.requests_count,
                                                                    )}{' '}
                                                                    req
                                                                    {item.failed_count >
                                                                        0 && (
                                                                        <span className="ml-1.5 text-rose-700 dark:text-rose-400">
                                                                            (
                                                                            {formatNumber(
                                                                                item.failed_count,
                                                                            )}{' '}
                                                                            gagal)
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                <div className="mt-0.5 text-[11px] text-muted-foreground">
                                                                    {formatDateTime(
                                                                        item.last_used_at,
                                                                    )}
                                                                </div>
                                                            </td>
                                                            <td className="px-4 py-3.5 align-top">
                                                                <Badge
                                                                    variant="outline"
                                                                    className={
                                                                        item.is_enabled
                                                                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                                            : 'border-border bg-muted text-muted-foreground'
                                                                    }
                                                                >
                                                                    {item.is_enabled
                                                                        ? 'Aktif'
                                                                        : 'Nonaktif'}
                                                                </Badge>
                                                            </td>
                                                            {canUpdate && (
                                                                <td className="px-4 py-3.5 text-right align-top">
                                                                    <Button
                                                                        type="button"
                                                                        variant="outline"
                                                                        size="sm"
                                                                        onClick={() =>
                                                                            openEditDialog(
                                                                                item,
                                                                            )
                                                                        }
                                                                    >
                                                                        <SlidersHorizontal
                                                                            className="mr-1.5 size-3.5"
                                                                            aria-hidden="true"
                                                                        />
                                                                        Atur
                                                                        Kuota
                                                                    </Button>
                                                                </td>
                                                            )}
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>

                                    <div className="space-y-3 tabular-nums md:hidden">
                                        {tenants.map((item) => {
                                            const barWidth = Math.min(
                                                100,
                                                Math.max(0, item.usage_percent),
                                            );

                                            return (
                                                <div
                                                    key={item.tenant_id}
                                                    className="space-y-3 rounded-lg border border-border bg-card p-4"
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div>
                                                            <p className="font-medium text-foreground">
                                                                {item.name}
                                                            </p>
                                                            <p className="text-xs text-muted-foreground">
                                                                {item.slug}
                                                            </p>
                                                        </div>
                                                        <Badge
                                                            variant="outline"
                                                            className={
                                                                item.is_enabled
                                                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                                    : 'border-border bg-muted text-muted-foreground'
                                                            }
                                                        >
                                                            {item.is_enabled
                                                                ? 'Aktif'
                                                                : 'Nonaktif'}
                                                        </Badge>
                                                    </div>

                                                    <div>
                                                        <div className="flex items-baseline justify-between text-xs">
                                                            <span className="font-medium text-foreground">
                                                                {formatNumber(
                                                                    item.tokens_used,
                                                                )}{' '}
                                                                /{' '}
                                                                {formatNumber(
                                                                    item.monthly_token_limit,
                                                                )}{' '}
                                                                token
                                                            </span>
                                                            <span className="text-muted-foreground">
                                                                {item.usage_percent.toFixed(
                                                                    1,
                                                                )}
                                                                %
                                                            </span>
                                                        </div>
                                                        <div className="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-muted">
                                                            <div
                                                                className={`h-full rounded-full ${progressBarClass(item)}`}
                                                                style={{
                                                                    width: `${barWidth}%`,
                                                                }}
                                                            />
                                                        </div>
                                                    </div>

                                                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                                                        <span>
                                                            Sisa:{' '}
                                                            <strong className="text-foreground">
                                                                {formatNumber(
                                                                    item.remaining_tokens,
                                                                )}
                                                            </strong>
                                                        </span>
                                                        <span>
                                                            {formatNumber(
                                                                item.requests_count,
                                                            )}{' '}
                                                            req (
                                                            {formatNumber(
                                                                item.failed_count,
                                                            )}{' '}
                                                            gagal)
                                                        </span>
                                                    </div>

                                                    {canUpdate && (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openEditDialog(
                                                                    item,
                                                                )
                                                            }
                                                            className="min-h-11 w-full"
                                                        >
                                                            <SlidersHorizontal
                                                                className="mr-1.5 size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            Atur Kuota
                                                        </Button>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </>
                            )}
                        </section>
                    )}

                    {activeTab === 'logs' && (
                        <section
                            role="tabpanel"
                            aria-label="Log Pemakaian AI"
                            className="space-y-4"
                        >
                            <div className="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-end">
                                <div className="space-y-1">
                                    <Label
                                        htmlFor="log-tenant-filter"
                                        className="text-xs text-muted-foreground"
                                    >
                                        Instansi
                                    </Label>
                                    <Select
                                        value={filters.log_tenant_id || 'all'}
                                        onValueChange={(value) =>
                                            navigateWithFilters({
                                                log_tenant_id:
                                                    value === 'all'
                                                        ? ''
                                                        : value,
                                            })
                                        }
                                        disabled={isLoadingFilters}
                                    >
                                        <SelectTrigger
                                            id="log-tenant-filter"
                                            className="h-9 w-full sm:w-56"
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

                                <div className="space-y-1">
                                    <Label
                                        htmlFor="log-feature-filter"
                                        className="text-xs text-muted-foreground"
                                    >
                                        Fitur AI
                                    </Label>
                                    <Select
                                        value={filters.log_feature || 'all'}
                                        onValueChange={(value) =>
                                            navigateWithFilters({
                                                log_feature:
                                                    value === 'all'
                                                        ? ''
                                                        : value,
                                            })
                                        }
                                        disabled={isLoadingFilters}
                                    >
                                        <SelectTrigger
                                            id="log-feature-filter"
                                            className="h-9 w-full sm:w-44"
                                        >
                                            <SelectValue placeholder="Semua fitur" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">
                                                Semua Fitur
                                            </SelectItem>
                                            <SelectItem value="fraud_scoring">
                                                Skor Fraud
                                            </SelectItem>
                                            <SelectItem value="ocr_document">
                                                OCR Surat
                                            </SelectItem>
                                            <SelectItem value="command_bar">
                                                Tanya Data
                                            </SelectItem>
                                            <SelectItem value="policy_draft">
                                                Draf Kebijakan
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="space-y-1">
                                    <Label
                                        htmlFor="log-status-filter"
                                        className="text-xs text-muted-foreground"
                                    >
                                        Status
                                    </Label>
                                    <Select
                                        value={filters.log_status || 'all'}
                                        onValueChange={(value) =>
                                            navigateWithFilters({
                                                log_status:
                                                    value === 'all'
                                                        ? ''
                                                        : value,
                                            })
                                        }
                                        disabled={isLoadingFilters}
                                    >
                                        <SelectTrigger
                                            id="log-status-filter"
                                            className="h-9 w-full sm:w-40"
                                        >
                                            <SelectValue placeholder="Semua status" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">
                                                Semua Status
                                            </SelectItem>
                                            <SelectItem value="success">
                                                Berhasil
                                            </SelectItem>
                                            <SelectItem value="quota_exceeded">
                                                Kuota Habis
                                            </SelectItem>
                                            <SelectItem value="failed">
                                                Gagal
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>

                                {hasLogFilters && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={handleResetLogFilters}
                                        disabled={isLoadingFilters}
                                        className="min-h-10 sm:min-h-9"
                                    >
                                        <RotateCcw
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                        Reset Filter
                                    </Button>
                                )}
                            </div>

                            {logs.length === 0 ? (
                                <div className="rounded-lg border border-dashed border-border bg-muted/20 px-6 py-10 text-center">
                                    <ScrollText
                                        className="mx-auto size-8 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <p className="mt-3 text-sm font-medium text-foreground">
                                        {hasLogFilters
                                            ? 'Tidak ada log yang cocok dengan filter'
                                            : `Belum ada log pemakaian AI pada ${formatMonthLabel(periodMonth)}`}
                                    </p>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {hasLogFilters
                                            ? 'Ubah kombinasi filter instansi, fitur, atau status untuk melihat riwayat lainnya.'
                                            : 'Setiap panggilan AI dari fitur Fraud Scoring, OCR Surat, Tanya Data, dan Draf Kebijakan akan tercatat otomatis di sini.'}
                                    </p>
                                    {hasLogFilters && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={handleResetLogFilters}
                                            className="mt-4"
                                        >
                                            Reset Filter Log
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
                                                        Instansi & Pengguna
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Fitur & Model
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Token
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Latensi
                                                    </th>
                                                    <th className="px-4 py-3 font-medium">
                                                        Status
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-border tabular-nums">
                                                {logs.map((log) => {
                                                    const badge = STATUS_BADGES[
                                                        log.status
                                                    ] ?? {
                                                        label: log.status,
                                                        className:
                                                            'border-border bg-muted text-muted-foreground',
                                                    };

                                                    return (
                                                        <tr
                                                            key={log.id}
                                                            className="hover:bg-muted/20"
                                                        >
                                                            <td className="px-4 py-3 align-top whitespace-nowrap text-muted-foreground">
                                                                {formatDateTime(
                                                                    log.created_at,
                                                                )}
                                                            </td>
                                                            <td className="px-4 py-3 align-top">
                                                                <div className="font-medium text-foreground">
                                                                    {
                                                                        log.tenant_name
                                                                    }
                                                                </div>
                                                                <div className="mt-0.5 text-muted-foreground">
                                                                    {log.user_name ??
                                                                        'Sistem / Queue'}
                                                                </div>
                                                            </td>
                                                            <td className="px-4 py-3 align-top">
                                                                <Badge
                                                                    variant="secondary"
                                                                    className="text-[11px] font-normal"
                                                                >
                                                                    {FEATURE_LABELS[
                                                                        log
                                                                            .feature
                                                                    ] ??
                                                                        log.feature}
                                                                </Badge>
                                                                <div className="mt-1 font-mono text-[11px] text-muted-foreground">
                                                                    {log.model}
                                                                </div>
                                                            </td>
                                                            <td className="px-4 py-3 align-top">
                                                                <div className="font-medium text-foreground">
                                                                    {formatNumber(
                                                                        log.total_tokens,
                                                                    )}
                                                                </div>
                                                                <div className="mt-0.5 text-[11px] text-muted-foreground">
                                                                    in{' '}
                                                                    {formatNumber(
                                                                        log.prompt_tokens,
                                                                    )}{' '}
                                                                    / out{' '}
                                                                    {formatNumber(
                                                                        log.completion_tokens,
                                                                    )}
                                                                </div>
                                                            </td>
                                                            <td className="px-4 py-3 align-top whitespace-nowrap text-foreground">
                                                                {formatNumber(
                                                                    log.latency_ms,
                                                                )}{' '}
                                                                ms
                                                            </td>
                                                            <td className="max-w-xs px-4 py-3 align-top">
                                                                <Badge
                                                                    variant="outline"
                                                                    className={
                                                                        badge.className
                                                                    }
                                                                >
                                                                    {
                                                                        badge.label
                                                                    }
                                                                </Badge>
                                                                {log.error_message && (
                                                                    <p className="mt-1 line-clamp-2 text-[11px] text-rose-700 dark:text-rose-400">
                                                                        {
                                                                            log.error_message
                                                                        }
                                                                    </p>
                                                                )}
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>

                                    <div className="space-y-3 tabular-nums md:hidden">
                                        {logs.map((log) => {
                                            const badge = STATUS_BADGES[
                                                log.status
                                            ] ?? {
                                                label: log.status,
                                                className:
                                                    'border-border bg-muted text-muted-foreground',
                                            };

                                            return (
                                                <div
                                                    key={log.id}
                                                    className="space-y-2 rounded-lg border border-border bg-card p-4 text-xs"
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div>
                                                            <p className="font-medium text-foreground">
                                                                {
                                                                    log.tenant_name
                                                                }
                                                            </p>
                                                            <p className="text-muted-foreground">
                                                                {formatDateTime(
                                                                    log.created_at,
                                                                )}
                                                            </p>
                                                        </div>
                                                        <Badge
                                                            variant="outline"
                                                            className={
                                                                badge.className
                                                            }
                                                        >
                                                            {badge.label}
                                                        </Badge>
                                                    </div>

                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <Badge
                                                            variant="secondary"
                                                            className="text-[11px] font-normal"
                                                        >
                                                            {FEATURE_LABELS[
                                                                log.feature
                                                            ] ?? log.feature}
                                                        </Badge>
                                                        <span className="font-mono text-[11px] text-muted-foreground">
                                                            {log.model}
                                                        </span>
                                                    </div>

                                                    <div className="flex flex-wrap items-center justify-between gap-2 text-muted-foreground">
                                                        <span>
                                                            Token:{' '}
                                                            <strong className="text-foreground">
                                                                {formatNumber(
                                                                    log.total_tokens,
                                                                )}
                                                            </strong>
                                                        </span>
                                                        <span>
                                                            Latensi:{' '}
                                                            <strong className="text-foreground">
                                                                {formatNumber(
                                                                    log.latency_ms,
                                                                )}{' '}
                                                                ms
                                                            </strong>
                                                        </span>
                                                    </div>

                                                    {log.error_message && (
                                                        <p className="rounded bg-rose-50 px-2.5 py-1.5 text-[11px] text-rose-800 dark:bg-rose-950/40 dark:text-rose-300">
                                                            {log.error_message}
                                                        </p>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </>
                            )}
                        </section>
                    )}
                </div>
            </div>

            <Dialog
                open={editingTenant !== null}
                onOpenChange={(open) => {
                    if (!open && !quotaForm.processing) {
                        setEditingTenant(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Atur Kuota AI Instansi</DialogTitle>
                        <DialogDescription>
                            {editingTenant
                                ? `${editingTenant.name} (${editingTenant.slug}) pada periode ${formatMonthLabel(editingTenant.period_month)}.`
                                : ''}
                        </DialogDescription>
                    </DialogHeader>

                    {editingTenant && (
                        <form
                            onSubmit={submitQuotaUpdate}
                            className="space-y-4"
                        >
                            <div className="rounded-md border border-border bg-muted/30 p-3 text-xs tabular-nums">
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">
                                        Terpakai saat ini
                                    </span>
                                    <span className="font-semibold text-foreground">
                                        {formatNumber(
                                            editingTenant.tokens_used,
                                        )}{' '}
                                        token
                                    </span>
                                </div>
                                <div className="mt-1 flex items-center justify-between">
                                    <span className="text-muted-foreground">
                                        Batas sebelumnya
                                    </span>
                                    <span className="text-foreground">
                                        {formatNumber(
                                            editingTenant.monthly_token_limit,
                                        )}{' '}
                                        token
                                    </span>
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="quota-monthly-limit">
                                    Batas Kuota Token Bulanan
                                </Label>
                                <Input
                                    id="quota-monthly-limit"
                                    type="number"
                                    min={0}
                                    max={1_000_000_000}
                                    step={1000}
                                    value={quotaForm.data.monthly_token_limit}
                                    onChange={(event) =>
                                        quotaForm.setData(
                                            'monthly_token_limit',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    className="tabular-nums"
                                />
                                <div className="flex flex-wrap gap-1.5">
                                    {TOKEN_PRESETS.map((preset) => (
                                        <button
                                            key={preset}
                                            type="button"
                                            onClick={() =>
                                                quotaForm.setData(
                                                    'monthly_token_limit',
                                                    String(preset),
                                                )
                                            }
                                            className="rounded border border-border bg-background px-2 py-1 text-[11px] text-muted-foreground tabular-nums transition-colors hover:bg-accent hover:text-foreground"
                                        >
                                            {formatNumber(preset)}
                                        </button>
                                    ))}
                                </div>
                                <InputError
                                    message={errorMap.monthly_token_limit}
                                />
                            </div>

                            <div className="space-y-3 rounded-md border border-border p-3">
                                <div className="flex items-start gap-2.5">
                                    <Checkbox
                                        id="quota-is-enabled"
                                        checked={quotaForm.data.is_enabled}
                                        onCheckedChange={(checked) =>
                                            quotaForm.setData(
                                                'is_enabled',
                                                checked === true,
                                            )
                                        }
                                        className="mt-0.5"
                                    />
                                    <div className="space-y-0.5">
                                        <Label
                                            htmlFor="quota-is-enabled"
                                            className="text-sm font-medium"
                                        >
                                            Aktifkan Layanan AI
                                        </Label>
                                        <p className="text-xs text-muted-foreground">
                                            Jika dinonaktifkan, seluruh fitur AI
                                            (Fraud Scoring, OCR, Command Bar)
                                            instansi ini langsung diblokir.
                                        </p>
                                    </div>
                                </div>

                                <div className="flex items-start gap-2.5 border-t border-border pt-3">
                                    <Checkbox
                                        id="quota-reset-usage"
                                        checked={quotaForm.data.reset_usage}
                                        disabled={
                                            editingTenant.tokens_used === 0
                                        }
                                        onCheckedChange={(checked) =>
                                            quotaForm.setData(
                                                'reset_usage',
                                                checked === true,
                                            )
                                        }
                                        className="mt-0.5"
                                    />
                                    <div className="space-y-0.5">
                                        <Label
                                            htmlFor="quota-reset-usage"
                                            className="text-sm font-medium"
                                        >
                                            Reset Pemakaian Bulan Ini ke 0
                                        </Label>
                                        <p className="text-xs text-muted-foreground">
                                            {editingTenant.tokens_used === 0
                                                ? 'Pemakaian token periode ini sudah 0.'
                                                : 'Mengosongkan penghitung token terpakai periode ini tanpa menghapus riwayat log.'}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setEditingTenant(null)}
                                    disabled={quotaForm.processing}
                                >
                                    Batal
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={quotaForm.processing}
                                >
                                    {quotaForm.processing && (
                                        <Spinner className="mr-1.5 size-4" />
                                    )}
                                    Simpan Kuota
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
