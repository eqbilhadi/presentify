import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowRight,
    CheckCircle2,
    FileText,
    KeyRound,
    Lock,
    ShieldAlert,
    ShieldCheck,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Line,
    LineChart,
    XAxis,
    YAxis,
} from 'recharts';
import {
    ChartCard,
    DashboardHeader,
    KpiCard,
    type DashboardDateRangeOption,
} from '@/components/dashboard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    type ChartConfig,
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import { usePermission } from '@/hooks/use-permission';
import { dashboard } from '@/routes';
import { securityAudit as securityAuditDashboardRoute } from '@/routes/central/dashboard';
import { index as centralUsersIndexRoute } from '@/routes/central/rbac/users';
import { index as systemAuditIndexRoute } from '@/routes/central/system-audit';

type SecurityAuditMetrics = {
    sensitive_actions_24h: number;
    audit_events_in_range: number;
    impersonation_sessions_in_range: number;
    otp_total: number;
    otp_verified: number;
    otp_expired_unused: number;
    otp_success_rate_percent: number | null;
    sso_total: number;
    sso_exchanged: number;
    sso_expired_unused: number;
    sso_impersonation_count: number;
    central_admins_total: number;
    admins_with_2fa: number;
    admins_with_passkeys: number;
    admins_with_mfa: number;
    mfa_adoption_percent: number;
};

type AuditVolumePoint = {
    date: string;
    label: string;
    tenant_ops: number;
    security_rbac: number;
    queue_ops: number;
    total: number;
};

type AuthFailurePoint = {
    date: string;
    label: string;
    otp_expired: number;
    sso_expired: number;
    otp_verified: number;
    sso_exchanged: number;
};

type AuditCategory = 'tenant' | 'security' | 'queue';

type RecentAuditItem = {
    id: number;
    actor_name: string;
    actor_email: string | null;
    action: string;
    action_label: string;
    category: AuditCategory;
    tenant_name: string | null;
    summary: string | null;
    ip_address: string | null;
    created_at: string;
};

type AdminSecurityPostureRow = {
    user_id: number;
    name: string;
    email: string;
    roles: string[];
    has_2fa: boolean;
    two_factor_confirmed_at: string | null;
    passkeys_count: number;
    last_passkey_used_at: string | null;
    posture_status: 'strong' | 'partial' | 'at_risk';
    posture_label: string;
};

type Props = {
    range: '7d' | '14d' | '30d';
    metrics: SecurityAuditMetrics;
    audit_volume_series: AuditVolumePoint[];
    auth_failures_series: AuthFailurePoint[];
    recent_audits: RecentAuditItem[];
    admin_security_posture: AdminSecurityPostureRow[];
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

const RANGE_OPTIONS: ReadonlyArray<DashboardDateRangeOption> = [
    { value: '7d', label: '7 Hari Terakhir' },
    { value: '14d', label: '14 Hari Terakhir' },
    { value: '30d', label: '30 Hari Terakhir' },
];

const AUDIT_VOLUME_CHART_CONFIG = {
    tenant_ops: {
        label: 'Tenant & Kuota',
        color: 'var(--chart-1)',
    },
    security_rbac: {
        label: 'Keamanan & RBAC',
        color: 'var(--chart-2)',
    },
    queue_ops: {
        label: 'Antrean Job',
        color: 'var(--chart-4)',
    },
} satisfies ChartConfig;

const AUTH_FAILURES_CHART_CONFIG = {
    otp_expired: {
        label: 'OTP Kedaluwarsa',
        color: 'var(--chart-5)',
    },
    sso_expired: {
        label: 'SSO Kedaluwarsa',
        color: 'var(--chart-4)',
    },
    otp_verified: {
        label: 'OTP Berhasil',
        color: 'var(--chart-2)',
    },
} satisfies ChartConfig;

const CATEGORY_FILTER_OPTIONS: ReadonlyArray<{
    value: 'all' | AuditCategory;
    label: string;
}> = [
    { value: 'all', label: 'Semua' },
    { value: 'security', label: 'Keamanan & RBAC' },
    { value: 'tenant', label: 'Tenant & Kuota' },
    { value: 'queue', label: 'Antrean' },
];

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatShortDateTime(iso: string | null): string {
    if (!iso) {
        return 'Belum pernah';
    }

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

function getPostureBadgeClass(
    status: AdminSecurityPostureRow['posture_status'],
): string {
    switch (status) {
        case 'strong':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'partial':
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'at_risk':
            return 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
    }
}

function getCategoryBadgeClass(category: AuditCategory): string {
    switch (category) {
        case 'security':
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'queue':
            return 'border-border bg-muted text-muted-foreground';
        default:
            return 'border-border bg-background text-foreground';
    }
}

export default function SecurityAuditDashboard({
    range,
    metrics,
    audit_volume_series: auditVolumeSeries,
    auth_failures_series: authFailuresSeries,
    recent_audits: recentAudits,
    admin_security_posture: adminSecurityPosture,
}: Props) {
    const { can } = usePermission();
    const canViewUsers = can('users.view');

    const [isChangingRange, setIsChangingRange] = useState(false);
    const [isRefreshing, setIsRefreshing] = useState(false);
    const [selectedCategory, setSelectedCategory] = useState<
        'all' | AuditCategory
    >('all');

    function handleRangeChange(nextRange: string): void {
        if (nextRange === range) {
            return;
        }

        router.get(
            securityAuditDashboardRoute.url({ query: { range: nextRange } }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setIsChangingRange(true),
                onFinish: () => setIsChangingRange(false),
            },
        );
    }

    function handleRefresh(): void {
        router.get(
            securityAuditDashboardRoute.url({
                query: { range, refresh: '1' },
            }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setIsRefreshing(true),
                onFinish: () => setIsRefreshing(false),
            },
        );
    }

    const activeRangeLabel =
        RANGE_OPTIONS.find((item) => item.value === range)?.label ??
        '14 Hari Terakhir';

    const filteredAudits =
        selectedCategory === 'all'
            ? recentAudits
            : recentAudits.filter((item) => item.category === selectedCategory);

    const unprotectedAdminsCount =
        metrics.central_admins_total - metrics.admins_with_mfa;

    const mfaTone =
        metrics.central_admins_total === 0
            ? 'default'
            : unprotectedAdminsCount > 0
              ? 'warning'
              : 'success';

    return (
        <>
            <Head title="Keamanan & Audit Central" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-6 sm:px-6">
                <DashboardHeader
                    title="Keamanan & Audit Sistem"
                    description="Pantau volume aksi sensitif Central, keberhasilan autentikasi OTP dan SSO, serta adopsi 2FA dan Passkey akun admin."
                    dateRange={range}
                    dateRangeOptions={RANGE_OPTIONS}
                    onDateRangeChange={handleRangeChange}
                    dateRangeLabel="Pilih rentang hari keamanan dan audit"
                    onRefresh={handleRefresh}
                    isRefreshing={isRefreshing}
                    actions={
                        <Button
                            asChild
                            size="sm"
                            className="min-h-11 sm:min-h-9"
                        >
                            <Link href={systemAuditIndexRoute.url()}>
                                <FileText
                                    className="mr-1.5 size-4"
                                    aria-hidden="true"
                                />
                                Log Audit Lengkap
                            </Link>
                        </Button>
                    }
                />

                <section
                    aria-label="Ringkasan Keamanan Platform"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <KpiCard
                        label="Aksi Sensitif (24 Jam)"
                        value={metrics.sensitive_actions_24h}
                        icon={ShieldAlert}
                        description={`${formatNumber(metrics.audit_events_in_range)} event pada ${activeRangeLabel.toLowerCase()}`}
                    />

                    <KpiCard
                        label="Keberhasilan OTP Email"
                        value={
                            metrics.otp_success_rate_percent !== null
                                ? `${metrics.otp_success_rate_percent.toFixed(1)}%`
                                : '-'
                        }
                        icon={KeyRound}
                        tone={
                            metrics.otp_expired_unused > metrics.otp_verified &&
                            metrics.otp_total > 0
                                ? 'warning'
                                : 'default'
                        }
                        description={`${formatNumber(metrics.otp_verified)} terpakai, ${formatNumber(metrics.otp_expired_unused)} kedaluwarsa`}
                    />

                    <KpiCard
                        label="Pertukaran Sesi SSO"
                        value={metrics.sso_exchanged}
                        suffix={`/ ${formatNumber(metrics.sso_total)}`}
                        icon={Lock}
                        description={`${formatNumber(metrics.sso_impersonation_count)} sesi dukungan, ${formatNumber(metrics.sso_expired_unused)} kedaluwarsa`}
                    />

                    <KpiCard
                        label="Adopsi MFA Admin Central"
                        value={`${metrics.mfa_adoption_percent.toFixed(1)}%`}
                        icon={ShieldCheck}
                        tone={mfaTone}
                        description={`${formatNumber(metrics.admins_with_2fa)} 2FA, ${formatNumber(metrics.admins_with_passkeys)} Passkey dari ${formatNumber(metrics.central_admins_total)} admin`}
                    />
                </section>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <ChartCard
                        title="Berapa volume aktivitas audit per kategori?"
                        description={`Jumlah event sys_audit_trails per hari dalam ${activeRangeLabel.toLowerCase()}.`}
                        isLoading={isChangingRange}
                        loadingMessage="Memuat volume aktivitas audit..."
                        isEmpty={metrics.audit_events_in_range === 0}
                        emptyTitle="Belum ada aktivitas audit pada periode ini"
                        emptyDescription="Ubah rentang tanggal atau lakukan perubahan tenant, kuota AI, atau peran untuk melihat volume audit."
                        className="lg:col-span-6"
                    >
                        <ChartContainer
                            config={AUDIT_VOLUME_CHART_CONFIG}
                            className="h-[270px] w-full"
                        >
                            <BarChart
                                data={auditVolumeSeries}
                                margin={{
                                    left: 4,
                                    right: 12,
                                    top: 10,
                                    bottom: 0,
                                }}
                            >
                                <CartesianGrid
                                    vertical={false}
                                    strokeDasharray="3 3"
                                />
                                <XAxis
                                    dataKey="label"
                                    tickLine={false}
                                    axisLine={false}
                                    tickMargin={8}
                                    minTickGap={18}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={32}
                                />
                                <ChartTooltip
                                    content={<ChartTooltipContent />}
                                />
                                <Bar
                                    dataKey="tenant_ops"
                                    stackId="audit"
                                    fill="var(--color-tenant_ops)"
                                />
                                <Bar
                                    dataKey="security_rbac"
                                    stackId="audit"
                                    fill="var(--color-security_rbac)"
                                />
                                <Bar
                                    dataKey="queue_ops"
                                    stackId="audit"
                                    fill="var(--color-queue_ops)"
                                    radius={[4, 4, 0, 0]}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </BarChart>
                        </ChartContainer>
                    </ChartCard>

                    <ChartCard
                        title="Bagaimana tren kegagalan verifikasi OTP & SSO?"
                        description={`Token OTP/SSO yang kedaluwarsa tanpa terpakai dibanding verifikasi OTP berhasil (${activeRangeLabel.toLowerCase()}).`}
                        isLoading={isChangingRange}
                        loadingMessage="Memuat tren autentikasi..."
                        isEmpty={
                            metrics.otp_total === 0 && metrics.sso_total === 0
                        }
                        emptyTitle="Belum ada token OTP atau SSO tercatat"
                        emptyDescription="Aktivitas login OTP email dan pertukaran sesi SSO tenant akan muncul di grafik ini."
                        className="lg:col-span-6"
                    >
                        <ChartContainer
                            config={AUTH_FAILURES_CHART_CONFIG}
                            className="h-[270px] w-full"
                        >
                            <LineChart
                                data={authFailuresSeries}
                                margin={{
                                    left: 4,
                                    right: 12,
                                    top: 10,
                                    bottom: 0,
                                }}
                            >
                                <CartesianGrid
                                    vertical={false}
                                    strokeDasharray="3 3"
                                />
                                <XAxis
                                    dataKey="label"
                                    tickLine={false}
                                    axisLine={false}
                                    tickMargin={8}
                                    minTickGap={18}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={32}
                                />
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent indicator="line" />
                                    }
                                />
                                <Line
                                    dataKey="otp_expired"
                                    type="monotone"
                                    stroke="var(--color-otp_expired)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <Line
                                    dataKey="sso_expired"
                                    type="monotone"
                                    stroke="var(--color-sso_expired)"
                                    strokeWidth={2}
                                    strokeDasharray="4 4"
                                    dot={false}
                                />
                                <Line
                                    dataKey="otp_verified"
                                    type="monotone"
                                    stroke="var(--color-otp_verified)"
                                    strokeWidth={2}
                                    dot={false}
                                />
                                <ChartLegend content={<ChartLegendContent />} />
                            </LineChart>
                        </ChartContainer>
                    </ChartCard>
                </div>

                <section
                    aria-label="Postur Keamanan Admin Central"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3.5">
                        <div className="flex items-start gap-2">
                            <Users
                                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <div>
                                <h2 className="text-sm font-semibold text-foreground">
                                    Postur Keamanan Akun Admin Central
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Akun tanpa 2FA atau Passkey diurutkan paling
                                    atas untuk prioritas pengamanan.
                                </p>
                            </div>
                        </div>

                        {canViewUsers ? (
                            <Button
                                asChild
                                variant="ghost"
                                size="sm"
                                className="h-8 text-xs"
                            >
                                <Link href={centralUsersIndexRoute.url()}>
                                    Kelola Pengguna Central
                                    <ArrowRight
                                        className="ml-1 size-3.5"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </Button>
                        ) : null}
                    </div>

                    {adminSecurityPosture.length === 0 ? (
                        <div className="px-4 py-6 text-center text-xs text-muted-foreground">
                            Belum ada akun yang memiliki peran Central di
                            rbac_model_has_roles.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Admin Central
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Peran
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                2FA TOTP
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Passkeys
                                            </th>
                                            <th className="px-4 py-2.5 text-right font-medium">
                                                Postur
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {adminSecurityPosture.map((admin) => (
                                            <tr
                                                key={admin.user_id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3">
                                                    <p className="font-medium text-foreground">
                                                        {admin.name}
                                                    </p>
                                                    <p className="mt-0.5 text-[11px] text-muted-foreground">
                                                        {admin.email}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <div className="flex flex-wrap gap-1">
                                                        {admin.roles.map(
                                                            (role) => (
                                                                <Badge
                                                                    key={role}
                                                                    variant="outline"
                                                                    className="font-mono text-[11px]"
                                                                >
                                                                    {role}
                                                                </Badge>
                                                            ),
                                                        )}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    {admin.has_2fa ? (
                                                        <span className="inline-flex items-center gap-1 font-medium text-emerald-700 dark:text-emerald-400">
                                                            <CheckCircle2
                                                                className="size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            Aktif
                                                        </span>
                                                    ) : (
                                                        <span className="text-muted-foreground">
                                                            Belum aktif
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <span className="font-medium text-foreground">
                                                        {formatNumber(
                                                            admin.passkeys_count,
                                                        )}{' '}
                                                        perangkat
                                                    </span>
                                                    {admin.last_passkey_used_at ? (
                                                        <span className="ml-1.5 text-[11px] text-muted-foreground">
                                                            (terakhir{' '}
                                                            {formatShortDateTime(
                                                                admin.last_passkey_used_at,
                                                            )}
                                                            )
                                                        </span>
                                                    ) : null}
                                                </td>
                                                <td className="px-4 py-3 text-right whitespace-nowrap">
                                                    <Badge
                                                        variant="outline"
                                                        className={getPostureBadgeClass(
                                                            admin.posture_status,
                                                        )}
                                                    >
                                                        {admin.posture_label}
                                                    </Badge>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {adminSecurityPosture.map((admin) => (
                                    <div
                                        key={admin.user_id}
                                        className="space-y-2 p-4 text-xs tabular-nums"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-foreground">
                                                    {admin.name}
                                                </p>
                                                <p className="truncate text-[11px] text-muted-foreground">
                                                    {admin.email}
                                                </p>
                                            </div>
                                            <Badge
                                                variant="outline"
                                                className={getPostureBadgeClass(
                                                    admin.posture_status,
                                                )}
                                            >
                                                {admin.posture_label}
                                            </Badge>
                                        </div>
                                        <div className="flex flex-wrap items-center justify-between gap-2 text-muted-foreground">
                                            <span>
                                                2FA:{' '}
                                                <strong className="text-foreground">
                                                    {admin.has_2fa
                                                        ? 'Aktif'
                                                        : 'Belum'}
                                                </strong>
                                            </span>
                                            <span>
                                                Passkey:{' '}
                                                <strong className="text-foreground">
                                                    {formatNumber(
                                                        admin.passkeys_count,
                                                    )}
                                                </strong>
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>

                <section
                    aria-label="Central Audit Trail Feed"
                    className="rounded-lg border border-border bg-card"
                >
                    <div className="flex flex-col gap-3 border-b border-border px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 className="text-sm font-semibold text-foreground">
                                Feed Audit Sistem Central
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Hingga 15 catatan immutable terbaru pada{' '}
                                {activeRangeLabel.toLowerCase()}.
                            </p>
                        </div>

                        <div
                            role="group"
                            aria-label="Filter kategori audit"
                            className="flex flex-wrap items-center gap-1.5"
                        >
                            {CATEGORY_FILTER_OPTIONS.map((option) => (
                                <Button
                                    key={option.value}
                                    type="button"
                                    size="sm"
                                    variant={
                                        selectedCategory === option.value
                                            ? 'default'
                                            : 'outline'
                                    }
                                    onClick={() =>
                                        setSelectedCategory(option.value)
                                    }
                                    className="h-8 text-xs"
                                >
                                    {option.label}
                                </Button>
                            ))}
                        </div>
                    </div>

                    {filteredAudits.length === 0 ? (
                        <div className="px-4 py-8 text-center text-xs text-muted-foreground">
                            Tidak ada catatan audit untuk kategori dan periode
                            yang dipilih.
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs tabular-nums">
                                    <thead className="border-b border-border bg-muted/30 text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-2.5 font-medium">
                                                Waktu
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Aktor & IP
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Aksi
                                            </th>
                                            <th className="px-4 py-2.5 font-medium">
                                                Ringkasan & Instansi
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {filteredAudits.map((entry) => (
                                            <tr
                                                key={entry.id}
                                                className="transition-colors hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                                    {formatShortDateTime(
                                                        entry.created_at,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <p className="font-medium text-foreground">
                                                        {entry.actor_name}
                                                    </p>
                                                    <p className="font-mono text-[11px] text-muted-foreground">
                                                        {entry.ip_address ??
                                                            '-'}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <Badge
                                                        variant="outline"
                                                        className={getCategoryBadgeClass(
                                                            entry.category,
                                                        )}
                                                    >
                                                        {entry.action_label}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 text-muted-foreground">
                                                    <p className="line-clamp-2 text-foreground">
                                                        {entry.summary ?? '-'}
                                                    </p>
                                                    {entry.tenant_name ? (
                                                        <p className="mt-0.5 text-[11px] text-muted-foreground">
                                                            Instansi:{' '}
                                                            {entry.tenant_name}
                                                        </p>
                                                    ) : null}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {filteredAudits.map((entry) => (
                                    <div
                                        key={entry.id}
                                        className="space-y-1.5 p-4 text-xs tabular-nums"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <Badge
                                                variant="outline"
                                                className={getCategoryBadgeClass(
                                                    entry.category,
                                                )}
                                            >
                                                {entry.action_label}
                                            </Badge>
                                            <span className="text-[11px] text-muted-foreground">
                                                {formatShortDateTime(
                                                    entry.created_at,
                                                )}
                                            </span>
                                        </div>
                                        <p className="text-foreground">
                                            {entry.summary ?? '-'}
                                        </p>
                                        <p className="text-[11px] text-muted-foreground">
                                            {entry.actor_name}
                                            {entry.ip_address
                                                ? ` (${entry.ip_address})`
                                                : ''}
                                            {entry.tenant_name
                                                ? ` • ${entry.tenant_name}`
                                                : ''}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>
        </>
    );
}

SecurityAuditDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
        {
            title: 'Keamanan & Audit',
            href: securityAuditDashboardRoute(),
        },
    ],
};
