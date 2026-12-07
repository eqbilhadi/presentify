import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Building2,
    Pencil,
    Plus,
    RotateCcw,
    Search,
    Smartphone,
    Trash2,
    Users,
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
    destroy as destroyMemberRoute,
    index as membersIndexRoute,
    store as storeMemberRoute,
    update as updateMemberRoute,
} from '@/routes/tenant/organization/members';
import { reset as resetMemberDeviceRoute } from '@/routes/tenant/organization/members/device';
import { update as updateMemberUnitRoute } from '@/routes/tenant/organization/members/unit';
import type {
    AvailableTenantUserOption,
    MemberListItem,
    MemberRoleOption,
    MemberSummary,
    MemberUnitOption,
} from '@/types';

type Props = {
    members: MemberListItem[];
    summary: MemberSummary;
    unitOptions: MemberUnitOption[];
    roleOptions: MemberRoleOption[];
    availableTenantUsers: AvailableTenantUserOption[];
    filters: {
        search: string;
        unit_id: string;
        status: string;
        include_subunits: boolean;
    };
};

type CreateSourceMode = 'tenant_user' | 'new_or_email';

type MemberFormState = {
    tenant_user_id: string;
    name: string;
    email: string;
    password: string;
    password_confirmation: string;
    nip: string;
    position: string;
    unit_id: string;
    is_active: boolean;
    role_ids: string[];
};

type UnitPlacementFormState = {
    unit_id: string;
};

export default function OrganizationMemberIndex({
    members,
    summary,
    unitOptions,
    roleOptions,
    availableTenantUsers,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('members.create');
    const canUpdate = can('members.update');
    const canDelete = can('members.delete');
    const canResetDevice = can('device.reset');

    const employeeLabel = useTerminology('employee', 'Pegawai');
    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const nipLabel = useTerminology('nip', 'NIP');

    const [search, setSearch] = useState(filters.search);
    const [unitFilter, setUnitFilter] = useState(filters.unit_id || 'all');
    const [statusFilter, setStatusFilter] = useState(filters.status || 'all');
    const [includeSubunits, setIncludeSubunits] = useState(
        filters.include_subunits,
    );
    const [isFiltering, setIsFiltering] = useState(false);

    const [formDialogOpen, setFormDialogOpen] = useState(false);
    const [createMode, setCreateMode] =
        useState<CreateSourceMode>('tenant_user');
    const [editingMember, setEditingMember] = useState<MemberListItem | null>(
        null,
    );
    const memberForm = useForm<MemberFormState>({
        tenant_user_id: 'none',
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
        nip: '',
        position: '',
        unit_id: 'none',
        is_active: true,
        role_ids: [],
    });

    const [placementMember, setPlacementMember] =
        useState<MemberListItem | null>(null);
    const placementForm = useForm<UnitPlacementFormState>({
        unit_id: 'none',
    });

    const [deletingMember, setDeletingMember] = useState<MemberListItem | null>(
        null,
    );
    const [deleting, setDeleting] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);

    const [resettingDeviceMember, setResettingDeviceMember] =
        useState<MemberListItem | null>(null);
    const resetDeviceForm = useForm<{ reason: string }>({
        reason: '',
    });

    const hasActiveFilter =
        filters.search.trim() !== '' ||
        filters.unit_id !== '' ||
        filters.status !== 'all';

    function applyFilters(
        nextSearch: string,
        nextUnit: string,
        nextStatus: string,
        nextIncludeSubunits: boolean,
    ) {
        setIsFiltering(true);
        router.get(
            membersIndexRoute.url({
                query: {
                    ...(nextSearch.trim() !== ''
                        ? { search: nextSearch.trim() }
                        : {}),
                    ...(nextUnit !== 'all' ? { unit_id: nextUnit } : {}),
                    ...(nextStatus !== 'all' ? { status: nextStatus } : {}),
                    ...(nextUnit !== 'all' && nextUnit !== '0'
                        ? { include_subunits: nextIncludeSubunits ? '1' : '0' }
                        : {}),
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
        applyFilters(search, unitFilter, statusFilter, includeSubunits);
    }

    function handleResetFilters() {
        setSearch('');
        setUnitFilter('all');
        setStatusFilter('all');
        setIncludeSubunits(true);
        applyFilters('', 'all', 'all', true);
    }

    function openCreateDialog() {
        const defaultRole =
            roleOptions.find((role) => role.name === 'member') ??
            roleOptions[0];
        const firstTenantUser = availableTenantUsers[0] ?? null;
        const initialMode: CreateSourceMode =
            firstTenantUser !== null ? 'tenant_user' : 'new_or_email';

        setEditingMember(null);
        setCreateMode(initialMode);
        memberForm.clearErrors();
        memberForm.setData({
            tenant_user_id:
                firstTenantUser !== null
                    ? String(firstTenantUser.user_id)
                    : 'none',
            name: firstTenantUser !== null ? firstTenantUser.name : '',
            email: firstTenantUser !== null ? firstTenantUser.email : '',
            password: '',
            password_confirmation: '',
            nip: '',
            position: '',
            unit_id: 'none',
            is_active: true,
            role_ids:
                firstTenantUser !== null && firstTenantUser.role_ids.length > 0
                    ? [...firstTenantUser.role_ids]
                    : defaultRole
                      ? [defaultRole.id]
                      : [],
        });
        setFormDialogOpen(true);
    }

    function handleCreateModeChange(nextMode: CreateSourceMode) {
        const defaultRole =
            roleOptions.find((role) => role.name === 'member') ??
            roleOptions[0];
        setCreateMode(nextMode);
        memberForm.clearErrors();

        if (nextMode === 'tenant_user') {
            const firstTenantUser = availableTenantUsers[0] ?? null;
            memberForm.setData({
                ...memberForm.data,
                tenant_user_id:
                    firstTenantUser !== null
                        ? String(firstTenantUser.user_id)
                        : 'none',
                name: firstTenantUser !== null ? firstTenantUser.name : '',
                email: firstTenantUser !== null ? firstTenantUser.email : '',
                password: '',
                password_confirmation: '',
                role_ids:
                    firstTenantUser !== null &&
                    firstTenantUser.role_ids.length > 0
                        ? [...firstTenantUser.role_ids]
                        : defaultRole
                          ? [defaultRole.id]
                          : [],
            });

            return;
        }

        memberForm.setData({
            ...memberForm.data,
            tenant_user_id: 'none',
            name: '',
            email: '',
            password: '',
            password_confirmation: '',
            role_ids: defaultRole ? [defaultRole.id] : [],
        });
    }

    function handleSelectTenantUser(userIdValue: string) {
        const picked = availableTenantUsers.find(
            (item) => String(item.user_id) === userIdValue,
        );
        const defaultRole =
            roleOptions.find((role) => role.name === 'member') ??
            roleOptions[0];

        if (!picked) {
            memberForm.setData('tenant_user_id', 'none');

            return;
        }

        memberForm.setData({
            ...memberForm.data,
            tenant_user_id: String(picked.user_id),
            name: picked.name,
            email: picked.email,
            role_ids:
                picked.role_ids.length > 0
                    ? [...picked.role_ids]
                    : defaultRole
                      ? [defaultRole.id]
                      : [],
        });
    }

    function openEditDialog(member: MemberListItem) {
        setEditingMember(member);
        memberForm.clearErrors();
        memberForm.setData({
            tenant_user_id: 'none',
            name: member.name,
            email: member.email ?? '',
            password: '',
            password_confirmation: '',
            nip: member.nip ?? '',
            position: member.position ?? '',
            unit_id: member.unit_id !== null ? String(member.unit_id) : 'none',
            is_active: member.is_active,
            role_ids: [...member.role_ids],
        });
        setFormDialogOpen(true);
    }

    function toggleRole(roleId: string, checked: boolean) {
        const nextIds = checked
            ? Array.from(new Set([...memberForm.data.role_ids, roleId]))
            : memberForm.data.role_ids.filter((id) => id !== roleId);

        memberForm.setData('role_ids', nextIds);
    }

    function submitMemberForm(event: React.FormEvent) {
        event.preventDefault();

        if (editingMember) {
            memberForm.transform((data) => ({
                name: data.name,
                nip: data.nip.trim() === '' ? null : data.nip,
                position: data.position.trim() === '' ? null : data.position,
                unit_id: data.unit_id === 'none' ? null : Number(data.unit_id),
                is_active: data.is_active,
                role_ids: data.role_ids,
            }));
            memberForm.put(updateMemberRoute.url(editingMember.id), {
                preserveScroll: true,
                onSuccess: () => setFormDialogOpen(false),
            });

            return;
        }

        memberForm.transform((data) => ({
            ...(createMode === 'tenant_user' && data.tenant_user_id !== 'none'
                ? { tenant_user_id: Number(data.tenant_user_id) }
                : {
                      email: data.email,
                      ...(data.password.trim() !== ''
                          ? {
                                password: data.password,
                                password_confirmation:
                                    data.password_confirmation,
                            }
                          : {}),
                  }),
            name: data.name,
            nip: data.nip.trim() === '' ? null : data.nip,
            position: data.position.trim() === '' ? null : data.position,
            unit_id: data.unit_id === 'none' ? null : Number(data.unit_id),
            is_active: data.is_active,
            role_ids: data.role_ids,
        }));
        memberForm.post(storeMemberRoute.url(), {
            preserveScroll: true,
            onSuccess: () => setFormDialogOpen(false),
        });
    }

    function openPlacementDialog(member: MemberListItem) {
        placementForm.clearErrors();
        placementForm.setData({
            unit_id: member.unit_id !== null ? String(member.unit_id) : 'none',
        });
        setPlacementMember(member);
    }

    function submitPlacementForm(event: React.FormEvent) {
        event.preventDefault();

        if (!placementMember) {
            return;
        }

        placementForm.transform((data) => ({
            unit_id: data.unit_id === 'none' ? null : Number(data.unit_id),
        }));
        placementForm.patch(updateMemberUnitRoute.url(placementMember.id), {
            preserveScroll: true,
            onSuccess: () => setPlacementMember(null),
        });
    }

    function openResetDeviceDialog(member: MemberListItem) {
        resetDeviceForm.clearErrors();
        resetDeviceForm.setData({ reason: '' });
        setResettingDeviceMember(member);
    }

    function submitResetDeviceForm(event: React.FormEvent) {
        event.preventDefault();

        if (!resettingDeviceMember) {
            return;
        }

        resetDeviceForm.post(
            resetMemberDeviceRoute.url(resettingDeviceMember.id),
            {
                preserveScroll: true,
                onSuccess: () => setResettingDeviceMember(null),
            },
        );
    }

    function openDeleteDialog(member: MemberListItem) {
        setDeleteError(null);
        setDeletingMember(member);
    }

    function confirmDeleteMember() {
        if (!deletingMember || deleting) {
            return;
        }

        setDeleting(true);
        setDeleteError(null);

        router.delete(destroyMemberRoute.url(deletingMember.id), {
            preserveScroll: true,
            onSuccess: () => setDeletingMember(null),
            onError: (errors) => {
                setDeleteError(
                    (errors.member as string | undefined) ??
                        `Gagal menghapus ${employeeLabel.toLowerCase()}.`,
                );
            },
            onFinish: () => setDeleting(false),
        });
    }

    return (
        <>
            <Head title={`Direktori ${employeeLabel}`} />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {employeeLabel} & Anggota
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Kelola pemetaan akun global ke instansi, {nipLabel}{' '}
                            lokal, penempatan {unitLabel.toLowerCase()}, dan
                            peran tenant.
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
                            Tambah {employeeLabel}
                        </Button>
                    )}
                </header>

                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-lg border bg-muted/25 px-4 py-2.5 text-sm">
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Total {employeeLabel}:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.total_members}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">Aktif:</span>
                        <span className="font-semibold tabular-nums">
                            {summary.active_members}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Belum Masuk {unitLabel}:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.unassigned_unit}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Perangkat Terikat:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.bound_devices}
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
                        <label htmlFor="member-search" className="sr-only">
                            Cari {employeeLabel}
                        </label>
                        <Input
                            id="member-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={`Cari nama, email, ${nipLabel}, jabatan, atau ${unitLabel.toLowerCase()}...`}
                            className="pl-9"
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={unitFilter}
                            onValueChange={(value) => {
                                setUnitFilter(value);
                                applyFilters(
                                    search,
                                    value,
                                    statusFilter,
                                    includeSubunits,
                                );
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
                                <SelectItem value="0">
                                    Belum Ada {unitLabel}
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

                        <Select
                            value={statusFilter}
                            onValueChange={(value) => {
                                setStatusFilter(value);
                                applyFilters(
                                    search,
                                    unitFilter,
                                    value,
                                    includeSubunits,
                                );
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-40 sm:min-h-9"
                                aria-label="Filter status pegawai"
                            >
                                <SelectValue placeholder="Status" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Status
                                </SelectItem>
                                <SelectItem value="active">Aktif</SelectItem>
                                <SelectItem value="inactive">
                                    Nonaktif
                                </SelectItem>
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

                {unitFilter !== 'all' && unitFilter !== '0' && (
                    <div className="flex items-center gap-2 text-xs text-muted-foreground">
                        <Checkbox
                            id="include-subunits"
                            checked={includeSubunits}
                            onCheckedChange={(checked) => {
                                const next = checked === true;
                                setIncludeSubunits(next);
                                applyFilters(
                                    search,
                                    unitFilter,
                                    statusFilter,
                                    next,
                                );
                            }}
                        />
                        <Label
                            htmlFor="include-subunits"
                            className="cursor-pointer text-xs font-normal"
                        >
                            Sertakan anggota pada sub-unit di bawahnya
                        </Label>
                    </div>
                )}

                <section aria-busy={isFiltering}>
                    {isFiltering ? (
                        <div className="flex items-center justify-center gap-2 rounded-lg border bg-card px-6 py-12 text-sm text-muted-foreground">
                            <Spinner className="size-4" aria-hidden="true" />
                            <span>
                                Memuat daftar {employeeLabel.toLowerCase()}...
                            </span>
                        </div>
                    ) : members.length === 0 ? (
                        <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                            <Users
                                className="mb-3 size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <h2 className="text-base font-semibold">
                                {hasActiveFilter
                                    ? `Tidak ada ${employeeLabel.toLowerCase()} yang sesuai filter`
                                    : `Belum ada ${employeeLabel.toLowerCase()} terdaftar`}
                            </h2>
                            <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                {hasActiveFilter
                                    ? 'Ubah kata kunci pencarian, pilihan unit, atau status untuk melihat daftar anggota.'
                                    : `Tambahkan ${employeeLabel.toLowerCase()} baru atau tautkan akun pengguna global yang sudah ada.`}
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
                                            Tambah {employeeLabel} Pertama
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
                                                {employeeLabel}
                                            </th>
                                            <th className="px-4 py-3">
                                                {nipLabel} & Jabatan
                                            </th>
                                            <th className="px-4 py-3">
                                                {unitLabel}
                                            </th>
                                            <th className="px-4 py-3">
                                                Peran Tenant
                                            </th>
                                            <th className="px-4 py-3">
                                                Status
                                            </th>
                                            {(canUpdate ||
                                                canDelete ||
                                                canResetDevice) && (
                                                <th className="px-4 py-3 text-right">
                                                    Aksi
                                                </th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {members.map((member) => (
                                            <tr
                                                key={member.id}
                                                className="hover:bg-muted/25"
                                            >
                                                <td className="px-4 py-3 align-top">
                                                    <div className="font-medium text-foreground">
                                                        {member.name}
                                                    </div>
                                                    {member.email && (
                                                        <div className="text-xs text-muted-foreground">
                                                            {member.email}
                                                        </div>
                                                    )}
                                                    {member.device_fingerprint && (
                                                        <div className="mt-1 inline-flex items-center gap-1 text-[11px] text-muted-foreground">
                                                            <Smartphone
                                                                className="size-3"
                                                                aria-hidden="true"
                                                            />
                                                            {member
                                                                .active_device
                                                                ?.device_label
                                                                ? `Perangkat: ${member.active_device.device_label}`
                                                                : 'Perangkat terikat'}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="font-mono text-xs tabular-nums">
                                                        {member.nip ?? '-'}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground">
                                                        {member.position ??
                                                            'Tanpa jabatan'}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="flex items-center gap-2">
                                                        {member.unit ? (
                                                            <span className="text-sm">
                                                                {
                                                                    member.unit
                                                                        .name
                                                                }
                                                            </span>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                Belum
                                                                ditempatkan
                                                            </span>
                                                        )}
                                                        {canUpdate && (
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="sm"
                                                                onClick={() =>
                                                                    openPlacementDialog(
                                                                        member,
                                                                    )
                                                                }
                                                                className="h-7 px-2 text-xs"
                                                            >
                                                                Ubah Unit
                                                            </Button>
                                                        )}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <div className="flex flex-wrap gap-1">
                                                        {member.roles.length >
                                                        0 ? (
                                                            member.roles.map(
                                                                (role) => (
                                                                    <Badge
                                                                        key={
                                                                            role.id
                                                                        }
                                                                        variant="outline"
                                                                        className="text-[11px]"
                                                                    >
                                                                        {
                                                                            role.name
                                                                        }
                                                                    </Badge>
                                                                ),
                                                            )
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                Belum ada peran
                                                            </span>
                                                        )}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 align-top">
                                                    <Badge
                                                        variant={
                                                            member.is_active
                                                                ? 'default'
                                                                : 'secondary'
                                                        }
                                                    >
                                                        {member.is_active
                                                            ? 'Aktif'
                                                            : 'Nonaktif'}
                                                    </Badge>
                                                </td>
                                                {(canUpdate ||
                                                    canDelete ||
                                                    canResetDevice) && (
                                                    <td className="px-4 py-3 text-right align-top">
                                                        <div className="inline-flex items-center gap-1">
                                                            {canResetDevice &&
                                                                member.device_fingerprint && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        onClick={() =>
                                                                            openResetDeviceDialog(
                                                                                member,
                                                                            )
                                                                        }
                                                                        title="Reset Perangkat"
                                                                        aria-label={`Reset perangkat ${member.name}`}
                                                                        className="size-8"
                                                                    >
                                                                        <RotateCcw
                                                                            className="size-4"
                                                                            aria-hidden="true"
                                                                        />
                                                                    </Button>
                                                                )}
                                                            {canUpdate && (
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    onClick={() =>
                                                                        openEditDialog(
                                                                            member,
                                                                        )
                                                                    }
                                                                    aria-label={`Ubah ${member.name}`}
                                                                    className="size-8"
                                                                >
                                                                    <Pencil
                                                                        className="size-4"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Button>
                                                            )}
                                                            {canDelete && (
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    onClick={() =>
                                                                        openDeleteDialog(
                                                                            member,
                                                                        )
                                                                    }
                                                                    aria-label={`Hapus ${member.name}`}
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
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="space-y-3 md:hidden">
                                {members.map((member) => (
                                    <div
                                        key={member.id}
                                        className="space-y-3 rounded-lg border bg-card p-4"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <h2 className="font-medium">
                                                    {member.name}
                                                </h2>
                                                {member.email && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {member.email}
                                                    </p>
                                                )}
                                            </div>
                                            <Badge
                                                variant={
                                                    member.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {member.is_active
                                                    ? 'Aktif'
                                                    : 'Nonaktif'}
                                            </Badge>
                                        </div>

                                        <div className="grid grid-cols-2 gap-2 text-xs">
                                            <div>
                                                <span className="text-muted-foreground">
                                                    {nipLabel}:{' '}
                                                </span>
                                                <span className="font-mono tabular-nums">
                                                    {member.nip ?? '-'}
                                                </span>
                                            </div>
                                            <div>
                                                <span className="text-muted-foreground">
                                                    {unitLabel}:{' '}
                                                </span>
                                                <span>
                                                    {member.unit?.name ??
                                                        'Belum ditempatkan'}
                                                </span>
                                            </div>
                                        </div>

                                        {(canUpdate ||
                                            canDelete ||
                                            (canResetDevice &&
                                                member.device_fingerprint)) && (
                                            <div className="flex flex-wrap gap-2 border-t pt-3">
                                                {canResetDevice &&
                                                    member.device_fingerprint && (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openResetDeviceDialog(
                                                                    member,
                                                                )
                                                            }
                                                            className="min-h-11"
                                                        >
                                                            <RotateCcw
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                            Reset Perangkat
                                                        </Button>
                                                    )}
                                                {canUpdate && (
                                                    <>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openPlacementDialog(
                                                                    member,
                                                                )
                                                            }
                                                            className="min-h-11"
                                                        >
                                                            <Building2
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                            Penempatan Unit
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openEditDialog(
                                                                    member,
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
                                                            openDeleteDialog(
                                                                member,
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
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <Dialog
                open={formDialogOpen}
                onOpenChange={(open) => {
                    if (!memberForm.processing) {
                        setFormDialogOpen(open);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {editingMember
                                ? `Ubah ${employeeLabel}`
                                : `Tambah ${employeeLabel}`}
                        </DialogTitle>
                        <DialogDescription>
                            {editingMember
                                ? `Perbarui identitas lokal, penempatan ${unitLabel.toLowerCase()}, dan peran tenant.`
                                : `Buat akun baru atau tautkan email akun global yang sudah terdaftar ke instansi ini.`}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitMemberForm} className="space-y-4">
                        {!editingMember && (
                            <div
                                role="tablist"
                                aria-label="Sumber akun pegawai"
                                className="grid grid-cols-2 gap-1.5 rounded-lg border bg-muted/35 p-1"
                            >
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={createMode === 'tenant_user'}
                                    onClick={() =>
                                        handleCreateModeChange('tenant_user')
                                    }
                                    className={`flex min-h-9 items-center justify-center gap-1.5 rounded-md px-2.5 text-xs font-medium transition-colors ${
                                        createMode === 'tenant_user'
                                            ? 'bg-background text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    <span>Dari Pengguna Tenant</span>
                                    <Badge
                                        variant="secondary"
                                        className="px-1.5 py-0 text-[10px] tabular-nums"
                                    >
                                        {availableTenantUsers.length}
                                    </Badge>
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={
                                        createMode === 'new_or_email'
                                    }
                                    onClick={() =>
                                        handleCreateModeChange('new_or_email')
                                    }
                                    className={`flex min-h-9 items-center justify-center rounded-md px-2.5 text-xs font-medium transition-colors ${
                                        createMode === 'new_or_email'
                                            ? 'bg-background text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    Akun Baru / Email
                                </button>
                            </div>
                        )}

                        {!editingMember && createMode === 'tenant_user' && (
                            <div className="space-y-2">
                                <Label htmlFor="member-tenant-user">
                                    Pilih Pengguna Tenant
                                </Label>
                                {availableTenantUsers.length === 0 ? (
                                    <div className="rounded-md border border-dashed bg-muted/20 p-3 text-xs text-muted-foreground">
                                        Semua pengguna aktif pada instansi ini
                                        sudah terdaftar sebagai{' '}
                                        {employeeLabel.toLowerCase()}. Gunakan
                                        tab{' '}
                                        <button
                                            type="button"
                                            onClick={() =>
                                                handleCreateModeChange(
                                                    'new_or_email',
                                                )
                                            }
                                            className="font-medium text-foreground underline underline-offset-2"
                                        >
                                            Akun Baru / Email
                                        </button>{' '}
                                        untuk menambah akun baru.
                                    </div>
                                ) : (
                                    <Select
                                        value={memberForm.data.tenant_user_id}
                                        onValueChange={handleSelectTenantUser}
                                    >
                                        <SelectTrigger
                                            id="member-tenant-user"
                                            className="w-full"
                                        >
                                            <SelectValue placeholder="Pilih pengguna tenant" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {availableTenantUsers.map(
                                                (candidate) => (
                                                    <SelectItem
                                                        key={candidate.user_id}
                                                        value={String(
                                                            candidate.user_id,
                                                        )}
                                                    >
                                                        {candidate.name} (
                                                        {candidate.email})
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                )}
                                <InputError
                                    message={memberForm.errors.tenant_user_id}
                                />
                            </div>
                        )}

                        <div className="space-y-2">
                            <Label htmlFor="member-name">Nama Lengkap</Label>
                            <Input
                                id="member-name"
                                value={memberForm.data.name}
                                onChange={(event) =>
                                    memberForm.setData(
                                        'name',
                                        event.target.value,
                                    )
                                }
                                placeholder="Nama lengkap pegawai"
                                required
                                autoFocus
                            />
                            <InputError message={memberForm.errors.name} />
                        </div>

                        {!editingMember && createMode === 'new_or_email' && (
                            <>
                                <div className="space-y-2">
                                    <Label htmlFor="member-email">
                                        Email Akun Global
                                    </Label>
                                    <Input
                                        id="member-email"
                                        type="email"
                                        value={memberForm.data.email}
                                        onChange={(event) =>
                                            memberForm.setData(
                                                'email',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="nama@instansi.go.id"
                                        required
                                    />
                                    <InputError
                                        message={memberForm.errors.email}
                                    />
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="member-password">
                                            Kata Sandi (Akun Baru)
                                        </Label>
                                        <Input
                                            id="member-password"
                                            type="password"
                                            value={memberForm.data.password}
                                            onChange={(event) =>
                                                memberForm.setData(
                                                    'password',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="Kosongkan jika email sudah terdaftar"
                                        />
                                        <InputError
                                            message={memberForm.errors.password}
                                        />
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="member-password-confirm">
                                            Konfirmasi Kata Sandi
                                        </Label>
                                        <Input
                                            id="member-password-confirm"
                                            type="password"
                                            value={
                                                memberForm.data
                                                    .password_confirmation
                                            }
                                            onChange={(event) =>
                                                memberForm.setData(
                                                    'password_confirmation',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="Ulangi kata sandi"
                                        />
                                    </div>
                                </div>
                            </>
                        )}

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="member-nip">
                                    {nipLabel} (Opsional)
                                </Label>
                                <Input
                                    id="member-nip"
                                    value={memberForm.data.nip}
                                    onChange={(event) =>
                                        memberForm.setData(
                                            'nip',
                                            event.target.value,
                                        )
                                    }
                                    placeholder={`Nomor induk ${employeeLabel.toLowerCase()}`}
                                />
                                <InputError message={memberForm.errors.nip} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="member-position">
                                    Jabatan (Opsional)
                                </Label>
                                <Input
                                    id="member-position"
                                    value={memberForm.data.position}
                                    onChange={(event) =>
                                        memberForm.setData(
                                            'position',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Contoh: Analis Kepegawaian"
                                />
                                <InputError
                                    message={memberForm.errors.position}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="member-unit">
                                Penempatan {unitLabel}
                            </Label>
                            <Select
                                value={memberForm.data.unit_id}
                                onValueChange={(value) =>
                                    memberForm.setData('unit_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="member-unit"
                                    className="w-full"
                                >
                                    <SelectValue
                                        placeholder={`Pilih ${unitLabel.toLowerCase()}`}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        Belum ditempatkan
                                    </SelectItem>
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
                            <InputError message={memberForm.errors.unit_id} />
                        </div>

                        <div className="space-y-2">
                            <Label>Peran Tenant</Label>
                            <div className="grid gap-2 rounded-md border p-3 sm:grid-cols-2">
                                {roleOptions.map((role) => {
                                    const checkboxId = `member-role-${role.id}`;
                                    const checked =
                                        memberForm.data.role_ids.includes(
                                            role.id,
                                        );

                                    return (
                                        <div
                                            key={role.id}
                                            className="flex items-center gap-2"
                                        >
                                            <Checkbox
                                                id={checkboxId}
                                                checked={checked}
                                                onCheckedChange={(state) =>
                                                    toggleRole(
                                                        role.id,
                                                        state === true,
                                                    )
                                                }
                                            />
                                            <Label
                                                htmlFor={checkboxId}
                                                className="cursor-pointer font-normal"
                                            >
                                                {role.name}
                                            </Label>
                                        </div>
                                    );
                                })}
                            </div>
                            <InputError message={memberForm.errors.role_ids} />
                        </div>

                        <div className="flex items-center gap-2.5">
                            <Checkbox
                                id="member-active"
                                checked={memberForm.data.is_active}
                                onCheckedChange={(checked) =>
                                    memberForm.setData(
                                        'is_active',
                                        checked === true,
                                    )
                                }
                            />
                            <Label
                                htmlFor="member-active"
                                className="cursor-pointer font-normal"
                            >
                                Keanggotaan aktif di instansi ini
                            </Label>
                        </div>
                        <InputError message={memberForm.errors.is_active} />

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setFormDialogOpen(false)}
                                disabled={memberForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={memberForm.processing}
                            >
                                {memberForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                {editingMember
                                    ? 'Simpan Perubahan'
                                    : `Simpan ${employeeLabel}`}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={placementMember !== null}
                onOpenChange={(open) => {
                    if (!open && !placementForm.processing) {
                        setPlacementMember(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Penempatan {unitLabel}</DialogTitle>
                        <DialogDescription>
                            Tentukan penempatan {unitLabel.toLowerCase()} untuk{' '}
                            <span className="font-medium text-foreground">
                                {placementMember?.name}
                            </span>
                            .
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitPlacementForm} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="placement-unit">
                                {unitLabel} Tujuan
                            </Label>
                            <Select
                                value={placementForm.data.unit_id}
                                onValueChange={(value) =>
                                    placementForm.setData('unit_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="placement-unit"
                                    className="w-full"
                                >
                                    <SelectValue
                                        placeholder={`Pilih ${unitLabel.toLowerCase()}`}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        Lepas dari Unit (Belum ditempatkan)
                                    </SelectItem>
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
                                message={placementForm.errors.unit_id}
                            />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setPlacementMember(null)}
                                disabled={placementForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={placementForm.processing}
                            >
                                {placementForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                Simpan Penempatan
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deletingMember !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setDeletingMember(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Hapus {employeeLabel}</DialogTitle>
                        <DialogDescription>
                            Anda yakin ingin menghapus{' '}
                            <span className="font-medium text-foreground">
                                {deletingMember?.name}
                            </span>{' '}
                            dari daftar anggota instansi ini?
                        </DialogDescription>
                    </DialogHeader>

                    {deleteError && (
                        <Alert variant="destructive">
                            <AlertCircle
                                className="size-4"
                                aria-hidden="true"
                            />
                            <AlertDescription>{deleteError}</AlertDescription>
                        </Alert>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingMember(null)}
                            disabled={deleting}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmDeleteMember}
                            disabled={deleting}
                        >
                            {deleting && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Hapus {employeeLabel}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={resettingDeviceMember !== null}
                onOpenChange={(open) => {
                    if (!open && !resetDeviceForm.processing) {
                        setResettingDeviceMember(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Reset Ikatan Perangkat</DialogTitle>
                        <DialogDescription>
                            Mencabut ikatan perangkat{' '}
                            <span className="font-medium text-foreground">
                                {resettingDeviceMember?.name}
                            </span>
                            {resettingDeviceMember?.active_device?.device_label
                                ? ` (${resettingDeviceMember.active_device.device_label})`
                                : ''}
                            . Pegawai dapat menautkan perangkat baru saat
                            presensi berikutnya.
                        </DialogDescription>
                    </DialogHeader>

                    <form
                        onSubmit={submitResetDeviceForm}
                        className="space-y-4"
                    >
                        <div className="space-y-2">
                            <Label htmlFor="reset-device-reason">
                                Alasan Reset Perangkat
                            </Label>
                            <Input
                                id="reset-device-reason"
                                value={resetDeviceForm.data.reason}
                                onChange={(event) =>
                                    resetDeviceForm.setData(
                                        'reason',
                                        event.target.value,
                                    )
                                }
                                placeholder="Contoh: Ganti HP baru / ganti browser kerja"
                                minLength={3}
                                maxLength={255}
                                required
                                autoFocus
                            />
                            <InputError
                                message={
                                    resetDeviceForm.errors.reason ??
                                    (
                                        resetDeviceForm.errors as Record<
                                            string,
                                            string | undefined
                                        >
                                    ).device
                                }
                            />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setResettingDeviceMember(null)}
                                disabled={resetDeviceForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={resetDeviceForm.processing}
                            >
                                {resetDeviceForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                Reset Perangkat
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
