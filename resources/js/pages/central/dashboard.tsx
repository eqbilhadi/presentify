import { Head, Link, usePage } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    ArrowRight,
    Building2,
    CheckCircle2,
    Clock,
    FileText,
    Layers,
    Users,
} from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import { index as aiQuotasIndexRoute } from '@/routes/central/ai-quotas';
import { index as queueMonitorIndexRoute } from '@/routes/central/queue-monitor';
import { index as centralUsersIndexRoute } from '@/routes/central/rbac/users';
import { index as systemAuditIndexRoute } from '@/routes/central/system-audit';
import { index as tenantsIndexRoute } from '@/routes/central/tenants';
import { picker as workspacePickerRoute } from '@/routes/workspace';
import type { Auth } from '@/types';

type CentralDashboardMetrics = {
    total_tenants: number;
    active_tenants: number;
    suspended_tenants: number;
    total_users: number;
    active_mapped_users: number;
    ai_tokens_used_month: number;
    ai_tokens_limit_month: number;
    ai_requests_month: number;
    ai_failed_requests_month: number;
    pending_jobs_count: number;
    failed_jobs_count: number;
    audit_today_count: number;
};

type RecentTenantRow = {
    id: string;
    name: string;
    slug: string;
    primary_domain: string;
    is_active: boolean;
    users_count: number;
    created_at: string;
};

type NearLimitTenantRow = {
    tenant_id: string;
    name: string;
    slug: string;
    tokens_used: number;
    monthly_token_limit: number;
    usage_percent: number;
    is_enabled: boolean;
};

type RecentAuditRow = {
    id: number;
    actor_name: string;
    action: string;
    action_label: string;
    tenant_name: string | null;
    summary: string | null;
    created_at: string;
};

type Props = {
    has_platform_access: boolean;
    period_month: string;
    active_driver: string;
    base_domain: string;
    metrics: CentralDashboardMetrics | null;
    recent_tenants: RecentTenantRow[];
    near_limit_tenants: NearLimitTenantRow[];
    recent_audits: RecentAuditRow[];
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const DRIVER_LABELS: Record<string, string> = {
    gemini: 'Google Gemini',
    openai_compatible: 'OpenAI-Compatible',
    mock: 'Mock Deterministik',
};

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatMonthLabel(periodMonth: string): string {
    const [year, month] = periodMonth.split('-').map(Number);
    if (!year || !month) {
        return periodMonth;
    }

    return new Intl.DateTimeFormat('id-ID', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, 1)));
}

function formatShortDate(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(parsed);
}

function formatShortDateTime(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    }).format(parsed);
}

export default function CentralDashboard({
    has_platform_access: hasPlatformAccess,
    period_month: periodMonth,
    active_driver: activeDriver,
    base_domain: baseDomain,
    metrics,
    recent_tenants: recentTenants,
    near_limit_tenants: nearLimitTenants,
    recent_audits: recentAudits,
}: Props) {
    const { auth } = usePage<{ auth?: Auth }>().props;
    const { can } = usePermission();

    const canViewTenants = can('tenants.view');
    const canViewAudit = can('system.audit.view');
    const canViewUsers = can('users.view');

    if (!hasPlatformAccess || !metrics) {
        return (
            <>
                <Head title="Dashboard Central" />

                <div className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-4 py-10 sm:px-6">
                    <div className="rounded-lg border border-border bg-card p-6">
                        <h1 className="text-xl font-semibold tracking-tight text-foreground">
                            Halo, {auth?.user?.name ?? 'Pengguna'}
                        </h1>
                        <p className="mt-2 text-sm text-muted-foreground">
                            Akun Anda saat ini tidak memiliki peran pengelola
                            platform Central. Jika akun Anda terdaftar pada
                            salah satu instansi, buka halaman Pilih Instansi
                            untuk masuk ke workspace tenant Anda.
                        </p>
                        <div className="mt-5">
                            <Button asChild size="sm">
                                <Link href={workspacePickerRoute.url()}>
                                    Buka Pilih Instansi
                                    <ArrowRight
                                        className="ml-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </Button>
                        </div>
                    </div>
                </div>
            </>
        );
    }

    const aiUsageRatio =
        metrics.ai_tokens_limit_month > 0
            ? Math.min(
                  100,
                  Math.round(
                      (metrics.ai_tokens_used_month /
                          metrics.ai_tokens_limit_month) *
                          1000,
                  ) / 10,
              )
            : 0;

    return (
        <>
            <Head title="Dashboard Central" />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-3 border-b pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Dashboard Platform Central
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Ringkasan operasional instansi, pemakaian kuota AI
                            periode {formatMonthLabel(periodMonth)}, dan status
                            antrean sistem.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {canViewTenants && (
                            <Button
                                asChild
                                size="sm"
                                className="min-h-10 sm:min-h-9"
                            >
                                <Link href={tenantsIndexRoute.url()}>
                                    <Building2
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Kelola Instansi
                                </Link>
                            </Button>
                        )}
                        {canViewTenants && (
                            <Button
                                asChild
                                variant="outline"
                                size="sm"
                                className="min-h-10 sm:min-h-9"
                            >
                                <Link href={aiQuotasIndexRoute.url()}>
                                    <Activity
                                        className="mr-1.5 size-4"
                                        aria-hidden="true"
                                    />
                                    Kuota AI
                                </Link>
                            </Button>
                        )}
                    </div>
                </header>

                <section
                    aria-label="Metrik Utama Platform"
                    className="grid grid-cols-1 gap-3 tabular-nums sm:grid-cols-2 lg:grid-cols-4"
                >
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Instansi Aktif / Total
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(metrics.active_tenants)}{' '}
                            <span className="text-base font-normal text-muted-foreground">
                                / {formatNumber(metrics.total_tenants)}
                            </span>
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {metrics.suspended_tenants > 0
                                ? `${formatNumber(metrics.suspended_tenants)} instansi sedang disuspend`
                                : 'Semua instansi berstatus aktif'}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Pengguna Global
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(metrics.total_users)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {formatNumber(metrics.active_mapped_users)} pemetaan
                            aktif ke instansi
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Token AI Bulan Ini
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(metrics.ai_tokens_used_month)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {aiUsageRatio.toFixed(1)}% dari total batas{' '}
                            {formatNumber(metrics.ai_tokens_limit_month)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Antrean & Job Gagal
                        </p>
                        <p
                            className={`mt-1.5 text-2xl font-semibold tracking-tight ${
                                metrics.failed_jobs_count > 0
                                    ? 'text-rose-700 dark:text-rose-400'
                                    : 'text-foreground'
                            }`}
                        >
                            {formatNumber(metrics.failed_jobs_count)}{' '}
                            <span className="text-base font-normal text-muted-foreground">
                                gagal
                            </span>
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {formatNumber(metrics.pending_jobs_count)} job
                            menunggu di antrean
                        </p>
                    </div>
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <div className="space-y-6 lg:col-span-7">
                        <section className="rounded-lg border border-border bg-card">
                            <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                                <div>
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Instansi Terbaru
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        5 instansi terakhir yang terdaftar di
                                        Central DB.
                                    </p>
                                </div>
                                {canViewTenants && (
                                    <Button
                                        asChild
                                        variant="ghost"
                                        size="sm"
                                        className="h-8 text-xs"
                                    >
                                        <Link href={tenantsIndexRoute.url()}>
                                            Lihat Semua
                                            <ArrowRight
                                                className="ml-1 size-3.5"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </Button>
                                )}
                            </div>

                            {recentTenants.length === 0 ? (
                                <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                                    Belum ada instansi terdaftar. Buat instansi
                                    pertama melalui halaman Manajemen Tenant.
                                </div>
                            ) : (
                                <div className="divide-y divide-border tabular-nums">
                                    {recentTenants.map((tenant) => (
                                        <div
                                            key={tenant.id}
                                            className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-xs"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-foreground">
                                                    {tenant.name}
                                                </p>
                                                <p className="mt-0.5 truncate font-mono text-[11px] text-muted-foreground">
                                                    {tenant.primary_domain}.
                                                    {baseDomain}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <span className="text-muted-foreground">
                                                    {formatNumber(
                                                        tenant.users_count,
                                                    )}{' '}
                                                    akun
                                                </span>
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        tenant.is_active
                                                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                            : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                                    }
                                                >
                                                    {tenant.is_active
                                                        ? 'Aktif'
                                                        : 'Disuspend'}
                                                </Badge>
                                                <span className="hidden text-muted-foreground sm:inline">
                                                    {formatShortDate(
                                                        tenant.created_at,
                                                    )}
                                                </span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>

                        <section className="rounded-lg border border-border bg-card">
                            <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                                <div>
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Instansi Mendekati Batas Kuota AI
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        Instansi dengan pemakaian token 80% ke
                                        atas pada{' '}
                                        {formatMonthLabel(periodMonth)}.
                                    </p>
                                </div>
                                {canViewTenants && (
                                    <Button
                                        asChild
                                        variant="ghost"
                                        size="sm"
                                        className="h-8 text-xs"
                                    >
                                        <Link href={aiQuotasIndexRoute.url()}>
                                            Atur Kuota
                                            <ArrowRight
                                                className="ml-1 size-3.5"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </Button>
                                )}
                            </div>

                            {nearLimitTenants.length === 0 ? (
                                <div className="flex items-center gap-2.5 px-4 py-6 text-xs text-muted-foreground">
                                    <CheckCircle2
                                        className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                        aria-hidden="true"
                                    />
                                    <span>
                                        Seluruh instansi aktif berada di bawah
                                        80% batas kuota token AI bulan ini.
                                    </span>
                                </div>
                            ) : (
                                <div className="divide-y divide-border tabular-nums">
                                    {nearLimitTenants.map((item) => {
                                        const barWidth = Math.min(
                                            100,
                                            Math.max(0, item.usage_percent),
                                        );
                                        const overLimit =
                                            item.usage_percent >= 100 ||
                                            item.monthly_token_limit === 0;

                                        return (
                                            <div
                                                key={item.tenant_id}
                                                className="space-y-1.5 px-4 py-3 text-xs"
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <div className="flex items-center gap-1.5 font-medium text-foreground">
                                                        <AlertTriangle
                                                            className={`size-3.5 shrink-0 ${
                                                                overLimit
                                                                    ? 'text-rose-600 dark:text-rose-400'
                                                                    : 'text-amber-600 dark:text-amber-400'
                                                            }`}
                                                            aria-hidden="true"
                                                        />
                                                        <span>{item.name}</span>
                                                    </div>
                                                    <span className="font-medium text-foreground">
                                                        {formatNumber(
                                                            item.tokens_used,
                                                        )}{' '}
                                                        /{' '}
                                                        {formatNumber(
                                                            item.monthly_token_limit,
                                                        )}{' '}
                                                        (
                                                        {item.usage_percent.toFixed(
                                                            1,
                                                        )}
                                                        %)
                                                    </span>
                                                </div>
                                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                                    <div
                                                        className={`h-full rounded-full ${
                                                            overLimit
                                                                ? 'bg-rose-600 dark:bg-rose-500'
                                                                : 'bg-amber-500'
                                                        }`}
                                                        style={{
                                                            width: `${barWidth}%`,
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </section>
                    </div>

                    <div className="space-y-6 lg:col-span-5">
                        <section className="rounded-lg border border-border bg-card p-4">
                            <div className="flex items-center gap-2">
                                <Layers
                                    className="size-4 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <h2 className="text-sm font-semibold text-foreground">
                                    Kesehatan Layanan & AI Gateway
                                </h2>
                            </div>
                            <dl className="mt-3 space-y-2.5 text-xs tabular-nums">
                                <div className="flex items-center justify-between border-b border-border/60 pb-2">
                                    <dt className="text-muted-foreground">
                                        Driver AI Aktif
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {DRIVER_LABELS[activeDriver] ??
                                            activeDriver}
                                    </dd>
                                </div>
                                <div className="flex items-center justify-between border-b border-border/60 pb-2">
                                    <dt className="text-muted-foreground">
                                        Permintaan AI Bulan Ini
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {formatNumber(
                                            metrics.ai_requests_month,
                                        )}{' '}
                                        req (
                                        {formatNumber(
                                            metrics.ai_failed_requests_month,
                                        )}{' '}
                                        gagal/habis)
                                    </dd>
                                </div>
                                <div className="flex items-center justify-between border-b border-border/60 pb-2">
                                    <dt className="text-muted-foreground">
                                        Antrean Job Tertunda
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {formatNumber(
                                            metrics.pending_jobs_count,
                                        )}
                                    </dd>
                                </div>
                                <div className="flex items-center justify-between">
                                    <dt className="text-muted-foreground">
                                        Event Audit Hari Ini
                                    </dt>
                                    <dd className="font-medium text-foreground">
                                        {formatNumber(
                                            metrics.audit_today_count,
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        </section>

                        <section className="rounded-lg border border-border bg-card p-4">
                            <h2 className="text-sm font-semibold text-foreground">
                                Navigasi Cepat Central
                            </h2>
                            <div className="mt-3 grid grid-cols-1 gap-2">
                                {canViewTenants && (
                                    <Link
                                        href={tenantsIndexRoute.url()}
                                        className="flex items-center justify-between rounded-md border border-border px-3 py-2.5 text-xs font-medium text-foreground transition-colors hover:bg-muted/50"
                                    >
                                        <span className="inline-flex items-center gap-2">
                                            <Building2
                                                className="size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Manajemen Tenant & Provisioning
                                        </span>
                                        <ArrowRight
                                            className="size-3.5 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                )}
                                {canViewTenants && (
                                    <Link
                                        href={aiQuotasIndexRoute.url()}
                                        className="flex items-center justify-between rounded-md border border-border px-3 py-2.5 text-xs font-medium text-foreground transition-colors hover:bg-muted/50"
                                    >
                                        <span className="inline-flex items-center gap-2">
                                            <Activity
                                                className="size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Monitoring & Batas Kuota AI
                                        </span>
                                        <ArrowRight
                                            className="size-3.5 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                )}
                                {canViewAudit && (
                                    <Link
                                        href={queueMonitorIndexRoute.url()}
                                        className="flex items-center justify-between rounded-md border border-border px-3 py-2.5 text-xs font-medium text-foreground transition-colors hover:bg-muted/50"
                                    >
                                        <span className="inline-flex items-center gap-2">
                                            <Clock
                                                className="size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Monitor Antrean & Job Gagal
                                        </span>
                                        <ArrowRight
                                            className="size-3.5 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                )}
                                {canViewAudit && (
                                    <Link
                                        href={systemAuditIndexRoute.url()}
                                        className="flex items-center justify-between rounded-md border border-border px-3 py-2.5 text-xs font-medium text-foreground transition-colors hover:bg-muted/50"
                                    >
                                        <span className="inline-flex items-center gap-2">
                                            <FileText
                                                className="size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Audit Sistem Central
                                        </span>
                                        <ArrowRight
                                            className="size-3.5 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                )}
                                {canViewUsers && (
                                    <Link
                                        href={centralUsersIndexRoute.url()}
                                        className="flex items-center justify-between rounded-md border border-border px-3 py-2.5 text-xs font-medium text-foreground transition-colors hover:bg-muted/50"
                                    >
                                        <span className="inline-flex items-center gap-2">
                                            <Users
                                                className="size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Manajemen Pengguna Central
                                        </span>
                                        <ArrowRight
                                            className="size-3.5 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                )}
                            </div>
                        </section>

                        {canViewAudit && (
                            <section className="rounded-lg border border-border bg-card">
                                <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-3">
                                    <h2 className="text-sm font-semibold text-foreground">
                                        Audit Terbaru
                                    </h2>
                                    <Button
                                        asChild
                                        variant="ghost"
                                        size="sm"
                                        className="h-7 text-xs"
                                    >
                                        <Link
                                            href={systemAuditIndexRoute.url()}
                                        >
                                            Semua Log
                                        </Link>
                                    </Button>
                                </div>

                                {recentAudits.length === 0 ? (
                                    <div className="px-4 py-6 text-center text-xs text-muted-foreground">
                                        Belum ada aktivitas audit yang tercatat.
                                    </div>
                                ) : (
                                    <div className="divide-y divide-border text-xs tabular-nums">
                                        {recentAudits.map((audit) => (
                                            <div
                                                key={audit.id}
                                                className="space-y-1 px-4 py-2.5"
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="font-medium text-foreground">
                                                        {audit.action_label}
                                                    </span>
                                                    <span className="text-[11px] text-muted-foreground">
                                                        {formatShortDateTime(
                                                            audit.created_at,
                                                        )}
                                                    </span>
                                                </div>
                                                <p className="line-clamp-2 text-muted-foreground">
                                                    {audit.summary ??
                                                        audit.tenant_name ??
                                                        audit.actor_name}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </section>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}

CentralDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard Central',
            href: dashboard(),
        },
    ],
};
