import { Head, router } from '@inertiajs/react';
import {
    AlertCircle,
    Building2,
    ExternalLink,
    LogIn,
    Plus,
    Power,
    RotateCcw,
    Search,
    SlidersHorizontal,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import {
    CreateTenantDialog,
    DeleteTenantDialog,
    ImpersonateTenantDialog,
    ManageTenantDialog,
} from '@/components/central/tenant-dialogs';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
    index as tenantsIndexRoute,
    toggleStatus as toggleTenantStatusRoute,
} from '@/routes/central/tenants';
import type {
    CentralGlobalUserOption,
    CentralTenantFilters,
    CentralTenantItem,
    CentralTenantSummary,
} from '@/types';

type Props = {
    base_domain: string;
    summary: CentralTenantSummary;
    tenants: CentralTenantItem[];
    available_users: CentralGlobalUserOption[];
    filters: CentralTenantFilters;
};

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

function formatNumber(value: number): string {
    return NUMBER_FORMAT.format(value);
}

function formatDate(iso: string | null): string {
    if (!iso) {
        return '-';
    }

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

export default function CentralTenantsIndex({
    base_domain: baseDomain,
    summary,
    tenants,
    available_users: availableUsers,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('tenants.create');
    const canUpdate = can('tenants.update');
    const canDelete = can('tenants.delete');
    const canManage = can('tenants.manage');

    const [search, setSearch] = useState(filters.search);
    const [isFiltering, setIsFiltering] = useState(false);
    const [filterError, setFilterError] = useState<string | null>(null);
    const [togglingTenantId, setTogglingTenantId] = useState<string | null>(
        null,
    );

    const [createDialogOpen, setCreateDialogOpen] = useState(false);
    const [managingTenantId, setManagingTenantId] = useState<string | null>(
        null,
    );
    const [impersonatingTenant, setImpersonatingTenant] =
        useState<CentralTenantItem | null>(null);
    const [deletingTenant, setDeletingTenant] =
        useState<CentralTenantItem | null>(null);

    const managingTenant =
        managingTenantId !== null
            ? (tenants.find((item) => item.id === managingTenantId) ?? null)
            : null;

    const hasActiveFilter =
        filters.search.trim() !== '' || filters.status !== 'all';

    function applyFilters(nextSearch: string, nextStatus: string) {
        const query: Record<string, string> = {};
        if (nextSearch.trim() !== '') {
            query.search = nextSearch.trim();
        }
        if (nextStatus !== 'all') {
            query.status = nextStatus;
        }

        setIsFiltering(true);
        setFilterError(null);

        router.get(
            tenantsIndexRoute.url({ query }),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onError: () =>
                    setFilterError(
                        'Gagal memuat daftar instansi. Silakan coba lagi.',
                    ),
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleSearchSubmit(event: React.FormEvent) {
        event.preventDefault();
        applyFilters(search, filters.status);
    }

    function handleResetFilters() {
        setSearch('');
        applyFilters('', 'all');
    }

    function handleQuickToggleStatus(tenant: CentralTenantItem) {
        if (!canUpdate || togglingTenantId !== null) {
            return;
        }

        setTogglingTenantId(tenant.id);
        router.patch(
            toggleTenantStatusRoute.url(tenant.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => setTogglingTenantId(null),
            },
        );
    }

    return (
        <>
            <Head title="Manajemen Tenant" />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Manajemen Tenant
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Provisioning instansi baru, kelola subdomain,
                            pemetaan admin instansi, dan status operasional
                            tenant.
                        </p>
                    </div>

                    {canCreate && (
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => setCreateDialogOpen(true)}
                            className="min-h-11 sm:min-h-9"
                        >
                            <Plus
                                className="mr-1.5 size-4"
                                aria-hidden="true"
                            />
                            Tambah Instansi
                        </Button>
                    )}
                </header>

                {filterError && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>{filterError}</AlertDescription>
                    </Alert>
                )}

                <section
                    aria-label="Ringkasan Instansi"
                    className="grid grid-cols-2 gap-3 tabular-nums lg:grid-cols-4"
                >
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Total Instansi
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.total_tenants)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Instansi Aktif
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-emerald-700 dark:text-emerald-400">
                            {formatNumber(summary.active_tenants)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Disuspend
                        </p>
                        <p
                            className={`mt-1.5 text-2xl font-semibold tracking-tight ${
                                summary.suspended_tenants > 0
                                    ? 'text-rose-700 dark:text-rose-400'
                                    : 'text-foreground'
                            }`}
                        >
                            {formatNumber(summary.suspended_tenants)}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Pemetaan Pengguna Aktif
                        </p>
                        <p className="mt-1.5 text-2xl font-semibold tracking-tight text-foreground">
                            {formatNumber(summary.total_mapped_users)}
                        </p>
                    </div>
                </section>

                <div className="flex flex-col gap-2.5 sm:flex-row sm:items-center">
                    <form
                        onSubmit={handleSearchSubmit}
                        className="flex flex-1 gap-2 sm:max-w-md"
                    >
                        <div className="relative flex-1">
                            <Search
                                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Label
                                htmlFor="central-tenant-search"
                                className="sr-only"
                            >
                                Cari instansi
                            </Label>
                            <Input
                                id="central-tenant-search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Cari nama instansi, slug, atau email..."
                                className="pl-9"
                            />
                        </div>
                        <Button
                            type="submit"
                            size="sm"
                            variant="secondary"
                            disabled={isFiltering}
                            className="min-h-10 sm:min-h-9"
                        >
                            Cari
                        </Button>
                    </form>

                    <div className="flex items-center gap-2">
                        <Label
                            htmlFor="central-tenant-status-filter"
                            className="sr-only"
                        >
                            Filter status instansi
                        </Label>
                        <Select
                            value={filters.status}
                            onValueChange={(value) =>
                                applyFilters(search, value)
                            }
                            disabled={isFiltering}
                        >
                            <SelectTrigger
                                id="central-tenant-status-filter"
                                className="h-9 w-40"
                            >
                                <SelectValue placeholder="Status" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Status
                                </SelectItem>
                                <SelectItem value="active">Aktif</SelectItem>
                                <SelectItem value="suspended">
                                    Disuspend
                                </SelectItem>
                            </SelectContent>
                        </Select>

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

                        {isFiltering && (
                            <Spinner
                                className="size-4 text-muted-foreground"
                                aria-label="Memuat daftar instansi"
                            />
                        )}
                    </div>
                </div>

                {tenants.length === 0 ? (
                    <div className="rounded-lg border border-dashed border-border bg-muted/20 px-6 py-10 text-center">
                        <Building2
                            className="mx-auto size-8 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <p className="mt-3 text-sm font-medium text-foreground">
                            {hasActiveFilter
                                ? 'Tidak ada instansi yang cocok dengan filter'
                                : 'Belum ada instansi terdaftar'}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {hasActiveFilter
                                ? 'Ubah kata kunci pencarian atau pilih status lain untuk melihat daftar instansi.'
                                : 'Buat instansi pertama untuk memprovision database terisolasi dan akun Admin Tenant.'}
                        </p>
                        <div className="mt-4 flex justify-center gap-2">
                            {hasActiveFilter ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={handleResetFilters}
                                >
                                    Reset Filter
                                </Button>
                            ) : (
                                canCreate && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        onClick={() =>
                                            setCreateDialogOpen(true)
                                        }
                                    >
                                        <Plus
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Tambah Instansi Pertama
                                    </Button>
                                )
                            )}
                        </div>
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
                                            Subdomain
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Pengguna
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Status
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Terdaftar
                                        </th>
                                        {(canManage ||
                                            canUpdate ||
                                            canDelete) && (
                                            <th className="px-4 py-3 text-right font-medium">
                                                Aksi
                                            </th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border tabular-nums">
                                    {tenants.map((tenant) => {
                                        const isToggling =
                                            togglingTenantId === tenant.id;
                                        const fullHost = `${tenant.primary_domain}.${baseDomain}`;

                                        return (
                                            <tr
                                                key={tenant.id}
                                                className="hover:bg-muted/20"
                                            >
                                                <td className="px-4 py-3.5 align-top">
                                                    <div className="font-medium text-foreground">
                                                        {tenant.name}
                                                    </div>
                                                    {tenant.contact_email && (
                                                        <div className="mt-0.5 text-xs text-muted-foreground">
                                                            {
                                                                tenant.contact_email
                                                            }
                                                        </div>
                                                    )}
                                                    {tenant.tagline && (
                                                        <div className="mt-0.5 text-[11px] text-muted-foreground">
                                                            {tenant.tagline}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 align-top text-xs">
                                                    {tenant.is_active ? (
                                                        <a
                                                            href={`http://${fullHost}`}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="inline-flex items-center gap-1 font-mono text-foreground underline-offset-4 hover:underline"
                                                        >
                                                            {fullHost}
                                                            <ExternalLink
                                                                className="size-3 text-muted-foreground"
                                                                aria-hidden="true"
                                                            />
                                                        </a>
                                                    ) : (
                                                        <span className="font-mono text-muted-foreground">
                                                            {fullHost}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 align-top text-xs">
                                                    <span className="font-medium text-foreground">
                                                        {formatNumber(
                                                            tenant.active_users_count,
                                                        )}
                                                    </span>
                                                    <span className="text-muted-foreground">
                                                        {' '}
                                                        /{' '}
                                                        {formatNumber(
                                                            tenant.users_count,
                                                        )}{' '}
                                                        akun
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3.5 align-top">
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
                                                </td>
                                                <td className="px-4 py-3.5 align-top text-xs whitespace-nowrap text-muted-foreground">
                                                    {formatDate(
                                                        tenant.created_at,
                                                    )}
                                                </td>
                                                {(canManage ||
                                                    canUpdate ||
                                                    canDelete) && (
                                                    <td className="px-4 py-3.5 text-right align-top">
                                                        <div className="inline-flex items-center justify-end gap-1">
                                                            {canManage &&
                                                                tenant.is_active && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="secondary"
                                                                        size="sm"
                                                                        onClick={() =>
                                                                            setImpersonatingTenant(
                                                                                tenant,
                                                                            )
                                                                        }
                                                                    >
                                                                        <LogIn
                                                                            className="mr-1.5 size-3.5"
                                                                            aria-hidden="true"
                                                                        />
                                                                        Masuk
                                                                        Dukungan
                                                                    </Button>
                                                                )}
                                                            {canUpdate && (
                                                                <>
                                                                    <Button
                                                                        type="button"
                                                                        variant="outline"
                                                                        size="sm"
                                                                        onClick={() =>
                                                                            setManagingTenantId(
                                                                                tenant.id,
                                                                            )
                                                                        }
                                                                    >
                                                                        <SlidersHorizontal
                                                                            className="mr-1.5 size-3.5"
                                                                            aria-hidden="true"
                                                                        />
                                                                        Kelola
                                                                    </Button>
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        disabled={
                                                                            isToggling
                                                                        }
                                                                        onClick={() =>
                                                                            handleQuickToggleStatus(
                                                                                tenant,
                                                                            )
                                                                        }
                                                                        aria-label={
                                                                            tenant.is_active
                                                                                ? `Suspend ${tenant.name}`
                                                                                : `Aktifkan ${tenant.name}`
                                                                        }
                                                                        className="size-8"
                                                                    >
                                                                        {isToggling ? (
                                                                            <Spinner className="size-4" />
                                                                        ) : (
                                                                            <Power
                                                                                className="size-4"
                                                                                aria-hidden="true"
                                                                            />
                                                                        )}
                                                                    </Button>
                                                                </>
                                                            )}
                                                            {canDelete && (
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    onClick={() =>
                                                                        setDeletingTenant(
                                                                            tenant,
                                                                        )
                                                                    }
                                                                    aria-label={`Hapus ${tenant.name}`}
                                                                    className="size-8 text-destructive hover:text-destructive"
                                                                >
                                                                    <Trash2
                                                                        className="size-4"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Button>
                                                            )}
                                                        </div>
                                                    </td>
                                                )}
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>

                        <div className="space-y-3 tabular-nums md:hidden">
                            {tenants.map((tenant) => {
                                const isToggling =
                                    togglingTenantId === tenant.id;
                                const fullHost = `${tenant.primary_domain}.${baseDomain}`;

                                return (
                                    <div
                                        key={tenant.id}
                                        className="space-y-3 rounded-lg border border-border bg-card p-4"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <p className="font-medium text-foreground">
                                                    {tenant.name}
                                                </p>
                                                <p className="mt-0.5 font-mono text-xs text-muted-foreground">
                                                    {fullHost}
                                                </p>
                                            </div>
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
                                        </div>

                                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                                            <span>
                                                Pengguna:{' '}
                                                <strong className="text-foreground">
                                                    {formatNumber(
                                                        tenant.active_users_count,
                                                    )}{' '}
                                                    /{' '}
                                                    {formatNumber(
                                                        tenant.users_count,
                                                    )}
                                                </strong>
                                            </span>
                                            <span>
                                                Terdaftar:{' '}
                                                {formatDate(tenant.created_at)}
                                            </span>
                                        </div>

                                        {(canManage ||
                                            canUpdate ||
                                            canDelete) && (
                                            <div className="flex flex-wrap gap-2 pt-1">
                                                {canManage &&
                                                    tenant.is_active && (
                                                        <Button
                                                            type="button"
                                                            variant="secondary"
                                                            size="sm"
                                                            onClick={() =>
                                                                setImpersonatingTenant(
                                                                    tenant,
                                                                )
                                                            }
                                                            className="min-h-11 w-full"
                                                        >
                                                            <LogIn
                                                                className="mr-1.5 size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            Masuk Dukungan
                                                        </Button>
                                                    )}
                                                {canUpdate && (
                                                    <>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setManagingTenantId(
                                                                    tenant.id,
                                                                )
                                                            }
                                                            className="min-h-11 flex-1"
                                                        >
                                                            <SlidersHorizontal
                                                                className="mr-1.5 size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            Kelola
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={
                                                                isToggling
                                                            }
                                                            onClick={() =>
                                                                handleQuickToggleStatus(
                                                                    tenant,
                                                                )
                                                            }
                                                            className="min-h-11"
                                                        >
                                                            {isToggling ? (
                                                                <Spinner className="mr-1.5 size-3.5" />
                                                            ) : (
                                                                <Power
                                                                    className="mr-1.5 size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            )}
                                                            {tenant.is_active
                                                                ? 'Suspend'
                                                                : 'Aktifkan'}
                                                        </Button>
                                                    </>
                                                )}
                                                {canDelete && (
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        onClick={() =>
                                                            setDeletingTenant(
                                                                tenant,
                                                            )
                                                        }
                                                        aria-label={`Hapus ${tenant.name}`}
                                                        className="size-11 text-destructive hover:text-destructive"
                                                    >
                                                        <Trash2
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </>
                )}
            </div>

            {canCreate && (
                <CreateTenantDialog
                    open={createDialogOpen}
                    onOpenChange={setCreateDialogOpen}
                    baseDomain={baseDomain}
                    availableUsers={availableUsers}
                />
            )}

            {canUpdate && (
                <ManageTenantDialog
                    tenant={managingTenant}
                    onClose={() => setManagingTenantId(null)}
                    baseDomain={baseDomain}
                    availableUsers={availableUsers}
                />
            )}

            {canManage && (
                <ImpersonateTenantDialog
                    tenant={impersonatingTenant}
                    baseDomain={baseDomain}
                    onClose={() => setImpersonatingTenant(null)}
                />
            )}

            {canDelete && (
                <DeleteTenantDialog
                    tenant={deletingTenant}
                    onClose={() => setDeletingTenant(null)}
                />
            )}
        </>
    );
}
