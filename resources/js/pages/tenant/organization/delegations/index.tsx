import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowRight,
    CalendarClock,
    Pencil,
    Plus,
    Power,
    Search,
    Trash2,
    UserCheck,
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
import { useTerminology } from '@/hooks/use-terminology';
import {
    index as delegationsIndexRoute,
    destroy as destroyDelegationRoute,
    store as storeDelegationRoute,
    toggleStatus as toggleDelegationStatusRoute,
    update as updateDelegationRoute,
} from '@/routes/tenant/organization/delegations';
import type {
    DelegationListItem,
    DelegationMemberOption,
    DelegationRuntimeState,
    DelegationSummary,
    MemberUnitOption,
} from '@/types';

type Props = {
    delegations: DelegationListItem[];
    summary: DelegationSummary;
    memberOptions: DelegationMemberOption[];
    unitOptions: MemberUnitOption[];
    filters: {
        search: string;
        state: string;
        unit_id: string;
    };
};

type DelegationFormState = {
    from_member_id: string;
    to_member_id: string;
    unit_id: string;
    starts_at: string;
    ends_at: string;
    notes: string;
    is_active: boolean;
};

function formatDateTimeRange(startsAtIso: string, endsAtIso: string): string {
    const fmt = new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
    });

    return `${fmt.format(new Date(startsAtIso))} s.d. ${fmt.format(new Date(endsAtIso))}`;
}

function getDefaultDateRange(): { startsAt: string; endsAt: string } {
    const start = new Date();
    start.setMinutes(0, 0, 0);
    const end = new Date(start.getTime() + 3 * 24 * 60 * 60 * 1000);

    const toLocalInput = (date: Date): string => {
        const pad = (val: number) => String(val).padStart(2, '0');

        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
    };

    return {
        startsAt: toLocalInput(start),
        endsAt: toLocalInput(end),
    };
}

function stateBadgeProps(state: DelegationRuntimeState): {
    label: string;
    variant: 'default' | 'secondary' | 'outline' | 'destructive';
} {
    switch (state) {
        case 'active_now':
            return { label: 'Aktif Sekarang', variant: 'default' };
        case 'upcoming':
            return { label: 'Terjadwal', variant: 'outline' };
        case 'expired':
            return { label: 'Kedaluwarsa', variant: 'secondary' };
        case 'revoked':
            return { label: 'Dicabut', variant: 'destructive' };
    }
}

export default function OrganizationDelegationIndex({
    delegations,
    summary,
    memberOptions,
    unitOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('delegations.create');
    const canUpdate = can('delegations.update');
    const canDelete = can('delegations.delete');

    const delegationLabel = useTerminology('delegation', 'Delegasi Wewenang');
    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const supervisorLabel = useTerminology('supervisor', 'Atasan');

    const [search, setSearch] = useState(filters.search);
    const [stateFilter, setStateFilter] = useState(filters.state || 'all');
    const [unitFilter, setUnitFilter] = useState(filters.unit_id || 'all');
    const [isFiltering, setIsFiltering] = useState(false);
    const [togglingId, setTogglingId] = useState<number | null>(null);

    const [formDialogOpen, setFormDialogOpen] = useState(false);
    const [editingDelegation, setEditingDelegation] =
        useState<DelegationListItem | null>(null);
    const delegationForm = useForm<DelegationFormState>({
        from_member_id: '',
        to_member_id: '',
        unit_id: '',
        starts_at: '',
        ends_at: '',
        notes: '',
        is_active: true,
    });

    const [deletingDelegation, setDeletingDelegation] =
        useState<DelegationListItem | null>(null);
    const [deleting, setDeleting] = useState(false);

    const hasActiveFilter =
        filters.search.trim() !== '' ||
        filters.state !== 'all' ||
        filters.unit_id !== '';

    function applyFilters(
        nextSearch: string,
        nextState: string,
        nextUnit: string,
    ) {
        setIsFiltering(true);
        router.get(
            delegationsIndexRoute.url({
                query: {
                    ...(nextSearch.trim() !== ''
                        ? { search: nextSearch.trim() }
                        : {}),
                    ...(nextState !== 'all' ? { state: nextState } : {}),
                    ...(nextUnit !== 'all' ? { unit_id: nextUnit } : {}),
                },
            }),
            {},
            {
                preserveState: true,
                replace: true,
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleSearchSubmit(event: React.FormEvent) {
        event.preventDefault();
        applyFilters(search, stateFilter, unitFilter);
    }

    function handleResetFilters() {
        setSearch('');
        setStateFilter('all');
        setUnitFilter('all');
        applyFilters('', 'all', 'all');
    }

    function openCreateDialog() {
        const range = getDefaultDateRange();
        setEditingDelegation(null);
        delegationForm.clearErrors();
        delegationForm.setData({
            from_member_id: '',
            to_member_id: '',
            unit_id: '',
            starts_at: range.startsAt,
            ends_at: range.endsAt,
            notes: '',
            is_active: true,
        });
        setFormDialogOpen(true);
    }

    function openEditDialog(delegation: DelegationListItem) {
        setEditingDelegation(delegation);
        delegationForm.clearErrors();
        delegationForm.setData({
            from_member_id: String(delegation.from_member_id),
            to_member_id: String(delegation.to_member_id),
            unit_id: String(delegation.unit_id),
            starts_at: delegation.starts_at_local,
            ends_at: delegation.ends_at_local,
            notes: delegation.notes ?? '',
            is_active: delegation.is_active,
        });
        setFormDialogOpen(true);
    }

    function submitDelegationForm(event: React.FormEvent) {
        event.preventDefault();

        delegationForm.transform((data) => ({
            from_member_id: Number(data.from_member_id),
            to_member_id: Number(data.to_member_id),
            unit_id: Number(data.unit_id),
            starts_at: data.starts_at,
            ends_at: data.ends_at,
            notes: data.notes.trim() === '' ? null : data.notes,
            is_active: data.is_active,
        }));

        if (editingDelegation) {
            delegationForm.put(
                updateDelegationRoute.url(editingDelegation.id),
                {
                    preserveScroll: true,
                    onSuccess: () => setFormDialogOpen(false),
                },
            );

            return;
        }

        delegationForm.post(storeDelegationRoute.url(), {
            preserveScroll: true,
            onSuccess: () => setFormDialogOpen(false),
        });
    }

    function handleToggleStatus(delegation: DelegationListItem) {
        if (!canUpdate || togglingId !== null) {
            return;
        }

        setTogglingId(delegation.id);
        router.patch(
            toggleDelegationStatusRoute.url(delegation.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => setTogglingId(null),
            },
        );
    }

    function confirmDeleteDelegation() {
        if (!deletingDelegation || deleting) {
            return;
        }

        setDeleting(true);
        router.delete(destroyDelegationRoute.url(deletingDelegation.id), {
            preserveScroll: true,
            onSuccess: () => setDeletingDelegation(null),
            onFinish: () => setDeleting(false),
        });
    }

    return (
        <>
            <Head title={delegationLabel} />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {delegationLabel}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Atur pelimpahan wewenang persetujuan sementara
                            (Plt.) antar {supervisorLabel.toLowerCase()} pada
                            cakupan {unitLabel.toLowerCase()} dan rentang waktu
                            tertentu.
                        </p>
                    </div>

                    {canCreate && (
                        <Button
                            type="button"
                            size="sm"
                            onClick={openCreateDialog}
                            className="min-h-11 sm:min-h-9"
                        >
                            <Plus className="size-4" aria-hidden="true" />
                            Tambah Delegasi
                        </Button>
                    )}
                </header>

                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-lg border bg-muted/25 px-4 py-2.5 text-sm">
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">Total:</span>
                        <span className="font-semibold tabular-nums">
                            {summary.total}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Aktif Sekarang:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.active_now}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Terjadwal:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.upcoming}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Selesai / Dicabut:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.inactive_or_expired}
                        </span>
                    </div>
                </div>

                <form
                    onSubmit={handleSearchSubmit}
                    className="flex flex-col gap-3 lg:flex-row lg:items-center"
                >
                    <div className="relative flex-1">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <label htmlFor="delegation-search" className="sr-only">
                            Cari delegasi wewenang
                        </label>
                        <Input
                            id="delegation-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={`Cari nama pemberi, penerima, ${unitLabel.toLowerCase()}, atau catatan...`}
                            className="pl-9"
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={stateFilter}
                            onValueChange={(value) => {
                                setStateFilter(value);
                                applyFilters(search, value, unitFilter);
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-44 sm:min-h-9"
                                aria-label="Filter status delegasi"
                            >
                                <SelectValue placeholder="Status delegasi" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Status
                                </SelectItem>
                                <SelectItem value="active_now">
                                    Aktif Sekarang
                                </SelectItem>
                                <SelectItem value="upcoming">
                                    Terjadwal
                                </SelectItem>
                                <SelectItem value="expired">
                                    Kedaluwarsa
                                </SelectItem>
                                <SelectItem value="revoked">Dicabut</SelectItem>
                            </SelectContent>
                        </Select>

                        <Select
                            value={unitFilter}
                            onValueChange={(value) => {
                                setUnitFilter(value);
                                applyFilters(search, stateFilter, value);
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-52 sm:min-h-9"
                                aria-label={`Filter ${unitLabel}`}
                            >
                                <SelectValue
                                    placeholder={`Semua ${unitLabel}`}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua {unitLabel}
                                </SelectItem>
                                {unitOptions.map((unit) => (
                                    <SelectItem
                                        key={unit.id}
                                        value={String(unit.id)}
                                    >
                                        {'\u00A0\u00A0'.repeat(unit.depth)}
                                        {unit.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        <Button
                            type="submit"
                            variant="outline"
                            disabled={isFiltering}
                            className="min-h-11 sm:min-h-9"
                        >
                            {isFiltering && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Cari
                        </Button>

                        {hasActiveFilter && (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={handleResetFilters}
                                className="min-h-11 sm:min-h-9"
                            >
                                Reset
                            </Button>
                        )}
                    </div>
                </form>

                <section aria-busy={isFiltering}>
                    {isFiltering ? (
                        <div className="flex items-center justify-center gap-2 rounded-lg border bg-card px-6 py-12 text-sm text-muted-foreground">
                            <Spinner className="size-4" aria-hidden="true" />
                            <span>Memuat daftar delegasi wewenang...</span>
                        </div>
                    ) : delegations.length === 0 ? (
                        <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                            <UserCheck
                                className="mb-3 size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <h2 className="text-base font-semibold">
                                {hasActiveFilter
                                    ? 'Tidak ada delegasi yang sesuai filter'
                                    : 'Belum ada delegasi wewenang tercatat'}
                            </h2>
                            <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                {hasActiveFilter
                                    ? 'Ubah kata kunci pencarian, status, atau filter unit kerja untuk menampilkan data.'
                                    : `Buat pelimpahan wewenang sementara ketika ${supervisorLabel.toLowerCase()} sedang cuti atau dinas luar.`}
                            </p>
                            <div className="mt-4">
                                {hasActiveFilter ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={handleResetFilters}
                                        className="min-h-11 sm:min-h-9"
                                    >
                                        Reset Filter
                                    </Button>
                                ) : (
                                    canCreate && (
                                        <Button
                                            type="button"
                                            onClick={openCreateDialog}
                                            className="min-h-11 sm:min-h-9"
                                        >
                                            <Plus
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            Tambah Delegasi Pertama
                                        </Button>
                                    )
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-hidden rounded-lg border bg-card md:block">
                                <table className="w-full text-left text-sm">
                                    <thead className="border-b bg-muted/35 text-xs font-medium text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-3">
                                                Pemberi & Penerima Wewenang
                                            </th>
                                            <th className="px-4 py-3">
                                                Cakupan {unitLabel}
                                            </th>
                                            <th className="px-4 py-3">
                                                Rentang Waktu Berlaku
                                            </th>
                                            <th className="px-4 py-3">
                                                Status
                                            </th>
                                            {(canUpdate || canDelete) && (
                                                <th className="px-4 py-3 text-right">
                                                    Aksi
                                                </th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {delegations.map((delegation) => {
                                            const badge = stateBadgeProps(
                                                delegation.runtime_state,
                                            );
                                            const isToggling =
                                                togglingId === delegation.id;

                                            return (
                                                <tr
                                                    key={delegation.id}
                                                    className="hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="flex flex-wrap items-center gap-1.5 font-medium text-foreground">
                                                            <span>
                                                                {
                                                                    delegation
                                                                        .from_member
                                                                        .name
                                                                }
                                                            </span>
                                                            <ArrowRight
                                                                className="size-3.5 text-muted-foreground"
                                                                aria-hidden="true"
                                                            />
                                                            <span>
                                                                {
                                                                    delegation
                                                                        .to_member
                                                                        .name
                                                                }
                                                            </span>
                                                        </div>
                                                        {delegation.notes && (
                                                            <p className="mt-1 line-clamp-2 text-xs text-muted-foreground">
                                                                {
                                                                    delegation.notes
                                                                }
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="font-medium">
                                                            {
                                                                delegation.unit
                                                                    .name
                                                            }
                                                        </div>
                                                        {delegation.unit
                                                            .code && (
                                                            <div className="font-mono text-xs text-muted-foreground">
                                                                {
                                                                    delegation
                                                                        .unit
                                                                        .code
                                                                }
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 align-top text-xs tabular-nums">
                                                        <div className="inline-flex items-center gap-1.5 text-foreground">
                                                            <CalendarClock
                                                                className="size-3.5 text-muted-foreground"
                                                                aria-hidden="true"
                                                            />
                                                            <span>
                                                                {formatDateTimeRange(
                                                                    delegation.starts_at,
                                                                    delegation.ends_at,
                                                                )}
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <Badge
                                                            variant={
                                                                badge.variant
                                                            }
                                                        >
                                                            {badge.label}
                                                        </Badge>
                                                    </td>
                                                    {(canUpdate ||
                                                        canDelete) && (
                                                        <td className="px-4 py-3 text-right align-top">
                                                            <div className="inline-flex items-center gap-1">
                                                                {canUpdate && (
                                                                    <>
                                                                        <Button
                                                                            type="button"
                                                                            variant="ghost"
                                                                            size="icon"
                                                                            disabled={
                                                                                isToggling
                                                                            }
                                                                            onClick={() =>
                                                                                handleToggleStatus(
                                                                                    delegation,
                                                                                )
                                                                            }
                                                                            title={
                                                                                delegation.is_active
                                                                                    ? 'Cabut delegasi'
                                                                                    : 'Aktifkan kembali'
                                                                            }
                                                                            aria-label={
                                                                                delegation.is_active
                                                                                    ? `Cabut delegasi ${delegation.to_member.name}`
                                                                                    : `Aktifkan delegasi ${delegation.to_member.name}`
                                                                            }
                                                                            className="size-8"
                                                                        >
                                                                            {isToggling ? (
                                                                                <Spinner
                                                                                    className="size-4"
                                                                                    aria-hidden="true"
                                                                                />
                                                                            ) : (
                                                                                <Power
                                                                                    className="size-4"
                                                                                    aria-hidden="true"
                                                                                />
                                                                            )}
                                                                        </Button>
                                                                        <Button
                                                                            type="button"
                                                                            variant="ghost"
                                                                            size="icon"
                                                                            onClick={() =>
                                                                                openEditDialog(
                                                                                    delegation,
                                                                                )
                                                                            }
                                                                            aria-label={`Ubah delegasi ${delegation.to_member.name}`}
                                                                            className="size-8"
                                                                        >
                                                                            <Pencil
                                                                                className="size-4"
                                                                                aria-hidden="true"
                                                                            />
                                                                        </Button>
                                                                    </>
                                                                )}
                                                                {canDelete && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        onClick={() =>
                                                                            setDeletingDelegation(
                                                                                delegation,
                                                                            )
                                                                        }
                                                                        aria-label={`Hapus delegasi ${delegation.to_member.name}`}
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

                            <div className="space-y-3 md:hidden">
                                {delegations.map((delegation) => {
                                    const badge = stateBadgeProps(
                                        delegation.runtime_state,
                                    );
                                    const isToggling =
                                        togglingId === delegation.id;

                                    return (
                                        <div
                                            key={delegation.id}
                                            className="space-y-3 rounded-lg border bg-card p-4"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="space-y-1">
                                                    <div className="flex flex-wrap items-center gap-1.5 text-sm font-medium">
                                                        <span>
                                                            {
                                                                delegation
                                                                    .from_member
                                                                    .name
                                                            }
                                                        </span>
                                                        <ArrowRight
                                                            className="size-3.5 text-muted-foreground"
                                                            aria-hidden="true"
                                                        />
                                                        <span>
                                                            {
                                                                delegation
                                                                    .to_member
                                                                    .name
                                                            }
                                                        </span>
                                                    </div>
                                                    <p className="text-xs text-muted-foreground">
                                                        {delegation.unit.name}
                                                    </p>
                                                </div>
                                                <Badge variant={badge.variant}>
                                                    {badge.label}
                                                </Badge>
                                            </div>

                                            <p className="text-xs text-muted-foreground tabular-nums">
                                                {formatDateTimeRange(
                                                    delegation.starts_at,
                                                    delegation.ends_at,
                                                )}
                                            </p>

                                            {delegation.notes && (
                                                <p className="text-xs text-muted-foreground">
                                                    {delegation.notes}
                                                </p>
                                            )}

                                            {(canUpdate || canDelete) && (
                                                <div className="flex flex-wrap gap-2 border-t pt-3">
                                                    {canUpdate && (
                                                        <>
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                disabled={
                                                                    isToggling
                                                                }
                                                                onClick={() =>
                                                                    handleToggleStatus(
                                                                        delegation,
                                                                    )
                                                                }
                                                                className="min-h-11"
                                                            >
                                                                <Power
                                                                    className="size-4"
                                                                    aria-hidden="true"
                                                                />
                                                                {delegation.is_active
                                                                    ? 'Cabut'
                                                                    : 'Aktifkan'}
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                onClick={() =>
                                                                    openEditDialog(
                                                                        delegation,
                                                                    )
                                                                }
                                                                className="min-h-11"
                                                            >
                                                                <Pencil
                                                                    className="size-4"
                                                                    aria-hidden="true"
                                                                />
                                                                Ubah
                                                            </Button>
                                                        </>
                                                    )}
                                                    {canDelete && (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setDeletingDelegation(
                                                                    delegation,
                                                                )
                                                            }
                                                            className="min-h-11 text-destructive hover:text-destructive"
                                                        >
                                                            <Trash2
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                            Hapus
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
                </section>
            </div>

            <Dialog
                open={formDialogOpen}
                onOpenChange={(open) => {
                    if (!delegationForm.processing) {
                        setFormDialogOpen(open);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {editingDelegation
                                ? `Ubah ${delegationLabel}`
                                : `Tambah ${delegationLabel}`}
                        </DialogTitle>
                        <DialogDescription>
                            Tentukan pemberi wewenang, pelaksana tugas (Plt.),
                            cakupan {unitLabel.toLowerCase()}, dan masa berlaku.
                        </DialogDescription>
                    </DialogHeader>

                    {memberOptions.length < 2 && (
                        <Alert>
                            <AlertCircle
                                className="size-4"
                                aria-hidden="true"
                            />
                            <AlertDescription>
                                Minimal dibutuhkan 2 pegawai aktif untuk membuat
                                pelimpahan wewenang sementara.
                            </AlertDescription>
                        </Alert>
                    )}

                    <form onSubmit={submitDelegationForm} className="space-y-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="delegation-from">
                                    Pemberi Wewenang
                                </Label>
                                <Select
                                    value={delegationForm.data.from_member_id}
                                    onValueChange={(value) =>
                                        delegationForm.setData(
                                            'from_member_id',
                                            value,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="delegation-from"
                                        className="w-full"
                                    >
                                        <SelectValue placeholder="Pilih pemberi" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {memberOptions.map((member) => (
                                            <SelectItem
                                                key={member.id}
                                                value={String(member.id)}
                                            >
                                                {member.name}
                                                {member.nip
                                                    ? ` (${member.nip})`
                                                    : ''}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError
                                    message={
                                        delegationForm.errors.from_member_id
                                    }
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="delegation-to">
                                    Penerima Delegasi (Plt.)
                                </Label>
                                <Select
                                    value={delegationForm.data.to_member_id}
                                    onValueChange={(value) =>
                                        delegationForm.setData(
                                            'to_member_id',
                                            value,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="delegation-to"
                                        className="w-full"
                                    >
                                        <SelectValue placeholder="Pilih penerima" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {memberOptions
                                            .filter(
                                                (member) =>
                                                    String(member.id) !==
                                                    delegationForm.data
                                                        .from_member_id,
                                            )
                                            .map((member) => (
                                                <SelectItem
                                                    key={member.id}
                                                    value={String(member.id)}
                                                >
                                                    {member.name}
                                                    {member.nip
                                                        ? ` (${member.nip})`
                                                        : ''}
                                                </SelectItem>
                                            ))}
                                    </SelectContent>
                                </Select>
                                <InputError
                                    message={delegationForm.errors.to_member_id}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="delegation-unit">
                                Cakupan {unitLabel}
                            </Label>
                            <Select
                                value={delegationForm.data.unit_id}
                                onValueChange={(value) =>
                                    delegationForm.setData('unit_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="delegation-unit"
                                    className="w-full"
                                >
                                    <SelectValue
                                        placeholder={`Pilih ${unitLabel.toLowerCase()}`}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {unitOptions.map((unit) => (
                                        <SelectItem
                                            key={unit.id}
                                            value={String(unit.id)}
                                        >
                                            {'\u00A0\u00A0'.repeat(unit.depth)}
                                            {unit.name}
                                            {unit.code ? ` [${unit.code}]` : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError
                                message={delegationForm.errors.unit_id}
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="delegation-starts">
                                    Berlaku Mulai
                                </Label>
                                <Input
                                    id="delegation-starts"
                                    type="datetime-local"
                                    value={delegationForm.data.starts_at}
                                    onChange={(event) =>
                                        delegationForm.setData(
                                            'starts_at',
                                            event.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError
                                    message={delegationForm.errors.starts_at}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="delegation-ends">
                                    Berlaku Hingga
                                </Label>
                                <Input
                                    id="delegation-ends"
                                    type="datetime-local"
                                    value={delegationForm.data.ends_at}
                                    onChange={(event) =>
                                        delegationForm.setData(
                                            'ends_at',
                                            event.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError
                                    message={delegationForm.errors.ends_at}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="delegation-notes">
                                Catatan / Dasar Surat Tugas (Opsional)
                            </Label>
                            <Input
                                id="delegation-notes"
                                value={delegationForm.data.notes}
                                onChange={(event) =>
                                    delegationForm.setData(
                                        'notes',
                                        event.target.value,
                                    )
                                }
                                placeholder="Contoh: Surat Perintah Plt. selama cuti tahunan"
                            />
                            <InputError message={delegationForm.errors.notes} />
                        </div>

                        <div className="flex items-center gap-2.5">
                            <Checkbox
                                id="delegation-active"
                                checked={delegationForm.data.is_active}
                                onCheckedChange={(checked) =>
                                    delegationForm.setData(
                                        'is_active',
                                        checked === true,
                                    )
                                }
                            />
                            <Label
                                htmlFor="delegation-active"
                                className="cursor-pointer font-normal"
                            >
                                Aktifkan pelimpahan wewenang sesuai jadwal
                            </Label>
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setFormDialogOpen(false)}
                                disabled={delegationForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={delegationForm.processing}
                            >
                                {delegationForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                {editingDelegation
                                    ? 'Simpan Perubahan'
                                    : 'Simpan Delegasi'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deletingDelegation !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setDeletingDelegation(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Hapus Delegasi Wewenang</DialogTitle>
                        <DialogDescription>
                            Anda yakin ingin menghapus pelimpahan wewenang dari{' '}
                            <span className="font-medium text-foreground">
                                {deletingDelegation?.from_member.name}
                            </span>{' '}
                            kepada{' '}
                            <span className="font-medium text-foreground">
                                {deletingDelegation?.to_member.name}
                            </span>
                            ?
                        </DialogDescription>
                    </DialogHeader>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingDelegation(null)}
                            disabled={deleting}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmDeleteDelegation}
                            disabled={deleting}
                        >
                            {deleting && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Hapus Delegasi
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
