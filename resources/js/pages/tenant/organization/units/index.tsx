import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    ChevronDown,
    ChevronRight,
    FolderTree,
    GitBranchPlus,
    MoveRight,
    Network,
    Pencil,
    Plus,
    Search,
    Trash2,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import InputError from '@/components/input-error';
import { UnitTree } from '@/components/organization/unit-tree';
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
    destroy as destroyUnitRoute,
    index as unitsIndexRoute,
    move as moveUnitRoute,
    store as storeUnitRoute,
    update as updateUnitRoute,
} from '@/routes/tenant/organization/units';
import type {
    UnitLeaderSummary,
    UnitParentOption,
    UnitTreeNode,
    UnitTreeSummary,
} from '@/types';

type Props = {
    tree: UnitTreeNode[];
    summary: UnitTreeSummary;
    parentOptions: UnitParentOption[];
    leaderOptions: UnitLeaderSummary[];
    filters: {
        search: string;
        status: string;
    };
};

type UnitFormState = {
    parent_id: string;
    name: string;
    code: string;
    leader_member_id: string;
    is_active: boolean;
};

type MoveFormState = {
    parent_id: string;
};

function collectAllUnitIds(nodes: UnitTreeNode[]): number[] {
    const ids: number[] = [];

    for (const node of nodes) {
        ids.push(node.id);
        if (node.children.length > 0) {
            ids.push(...collectAllUnitIds(node.children));
        }
    }

    return ids;
}

function findUnitInTree(
    nodes: UnitTreeNode[],
    unitId: number | null,
): UnitTreeNode | null {
    if (unitId === null) {
        return null;
    }

    for (const node of nodes) {
        if (node.id === unitId) {
            return node;
        }
        const nested = findUnitInTree(node.children, unitId);
        if (nested !== null) {
            return nested;
        }
    }

    return null;
}

function isSameOrDescendantPath(
    candidatePath: string,
    targetPath: string,
): boolean {
    if (targetPath === '' || candidatePath === '') {
        return false;
    }

    return (
        candidatePath === targetPath ||
        candidatePath.startsWith(`${targetPath}/`)
    );
}

export default function OrganizationUnitIndex({
    tree,
    summary,
    parentOptions,
    leaderOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('units.create');
    const canUpdate = can('units.update');
    const canDelete = can('units.delete');

    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const employeeLabel = useTerminology('employee', 'Pegawai');
    const supervisorLabel = useTerminology('supervisor', 'Atasan');

    const [search, setSearch] = useState(filters.search);
    const [status, setStatus] = useState(filters.status || 'all');
    const [isFiltering, setIsFiltering] = useState(false);

    const [expandedIds, setExpandedIds] = useState<Set<number>>(
        () => new Set(collectAllUnitIds(tree)),
    );
    const [selectedUnitId, setSelectedUnitId] = useState<number | null>(
        () => tree[0]?.id ?? null,
    );

    const [formDialogOpen, setFormDialogOpen] = useState(false);
    const [editingUnit, setEditingUnit] = useState<UnitTreeNode | null>(null);
    const unitForm = useForm<UnitFormState>({
        parent_id: 'none',
        name: '',
        code: '',
        leader_member_id: 'none',
        is_active: true,
    });

    const [movingUnit, setMovingUnit] = useState<UnitTreeNode | null>(null);
    const moveForm = useForm<MoveFormState>({
        parent_id: 'none',
    });

    const [deletingUnit, setDeletingUnit] = useState<UnitTreeNode | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);

    const selectedUnit = useMemo(() => {
        return findUnitInTree(tree, selectedUnitId) ?? tree[0] ?? null;
    }, [tree, selectedUnitId]);

    const parentOptionsById = useMemo(() => {
        const map = new Map<number, UnitParentOption>();
        for (const option of parentOptions) {
            map.set(option.id, option);
        }

        return map;
    }, [parentOptions]);

    const selectedAncestors = useMemo(() => {
        if (!selectedUnit) {
            return [];
        }

        return selectedUnit.path
            .split('/')
            .map((segment) => Number.parseInt(segment, 10))
            .filter((id) => !Number.isNaN(id))
            .map((id) => parentOptionsById.get(id))
            .filter((item): item is UnitParentOption => item !== undefined);
    }, [selectedUnit, parentOptionsById]);

    const availableParentOptionsForEdit = useMemo(() => {
        if (!editingUnit) {
            return parentOptions;
        }

        return parentOptions.filter(
            (option) => !isSameOrDescendantPath(option.path, editingUnit.path),
        );
    }, [parentOptions, editingUnit]);

    const availableParentOptionsForMove = useMemo(() => {
        if (!movingUnit) {
            return parentOptions;
        }

        return parentOptions.filter(
            (option) => !isSameOrDescendantPath(option.path, movingUnit.path),
        );
    }, [parentOptions, movingUnit]);

    const hasActiveFilter =
        filters.search.trim() !== '' || filters.status !== 'all';

    function applyFilters(nextSearch: string, nextStatus: string) {
        setIsFiltering(true);
        router.get(
            unitsIndexRoute.url({
                query: {
                    ...(nextSearch.trim() !== ''
                        ? { search: nextSearch.trim() }
                        : {}),
                    ...(nextStatus !== 'all' ? { status: nextStatus } : {}),
                },
            }),
            {},
            {
                preserveState: true,
                replace: true,
                onSuccess: (page) => {
                    const nextTree =
                        (page.props.tree as UnitTreeNode[] | undefined) ?? [];
                    setExpandedIds(new Set(collectAllUnitIds(nextTree)));
                },
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleSearchSubmit(event: React.FormEvent) {
        event.preventDefault();
        applyFilters(search, status);
    }

    function handleResetFilters() {
        setSearch('');
        setStatus('all');
        applyFilters('', 'all');
    }

    function handleToggleExpand(id: number) {
        setExpandedIds((prev) => {
            const next = new Set(prev);
            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    }

    function expandAll() {
        setExpandedIds(new Set(collectAllUnitIds(tree)));
    }

    function collapseAll() {
        setExpandedIds(new Set());
    }

    function openCreateDialog(parent: UnitTreeNode | null = null) {
        setEditingUnit(null);
        unitForm.clearErrors();
        unitForm.setData({
            parent_id: parent ? String(parent.id) : 'none',
            name: '',
            code: '',
            leader_member_id: 'none',
            is_active: true,
        });
        setFormDialogOpen(true);
    }

    function openEditDialog(unit: UnitTreeNode) {
        setEditingUnit(unit);
        unitForm.clearErrors();
        unitForm.setData({
            parent_id:
                unit.parent_id !== null ? String(unit.parent_id) : 'none',
            name: unit.name,
            code: unit.code ?? '',
            leader_member_id:
                unit.leader_member_id !== null
                    ? String(unit.leader_member_id)
                    : 'none',
            is_active: unit.is_active,
        });
        setFormDialogOpen(true);
    }

    function submitUnitForm(event: React.FormEvent) {
        event.preventDefault();

        const payload = {
            parent_id:
                unitForm.data.parent_id === 'none'
                    ? null
                    : Number(unitForm.data.parent_id),
            name: unitForm.data.name,
            code: unitForm.data.code.trim() === '' ? null : unitForm.data.code,
            leader_member_id:
                unitForm.data.leader_member_id === 'none'
                    ? null
                    : Number(unitForm.data.leader_member_id),
            is_active: unitForm.data.is_active,
        };

        if (editingUnit) {
            unitForm.transform(() => payload);
            unitForm.put(updateUnitRoute.url(editingUnit.id), {
                preserveScroll: true,
                onSuccess: () => {
                    setFormDialogOpen(false);
                },
            });

            return;
        }

        unitForm.transform(() => payload);
        unitForm.post(storeUnitRoute.url(), {
            preserveScroll: true,
            onSuccess: (page) => {
                setFormDialogOpen(false);
                const nextTree =
                    (page.props.tree as UnitTreeNode[] | undefined) ?? [];
                setExpandedIds(new Set(collectAllUnitIds(nextTree)));
            },
        });
    }

    function openMoveDialog(unit: UnitTreeNode) {
        moveForm.clearErrors();
        moveForm.setData({
            parent_id:
                unit.parent_id !== null ? String(unit.parent_id) : 'none',
        });
        setMovingUnit(unit);
    }

    function submitMoveForm(event: React.FormEvent) {
        event.preventDefault();

        if (!movingUnit) {
            return;
        }

        moveForm.transform((data) => ({
            parent_id:
                data.parent_id === 'none' ? null : Number(data.parent_id),
        }));
        moveForm.patch(moveUnitRoute.url(movingUnit.id), {
            preserveScroll: true,
            onSuccess: (page) => {
                setMovingUnit(null);
                const nextTree =
                    (page.props.tree as UnitTreeNode[] | undefined) ?? [];
                setExpandedIds(new Set(collectAllUnitIds(nextTree)));
            },
        });
    }

    function openDeleteDialog(unit: UnitTreeNode) {
        setDeleteError(null);
        setDeletingUnit(unit);
    }

    function confirmDeleteUnit() {
        if (!deletingUnit || deleting) {
            return;
        }

        setDeleting(true);
        setDeleteError(null);

        router.delete(destroyUnitRoute.url(deletingUnit.id), {
            preserveScroll: true,
            onSuccess: () => {
                if (selectedUnitId === deletingUnit.id) {
                    setSelectedUnitId(null);
                }
                setDeletingUnit(null);
            },
            onError: (errors) => {
                const message =
                    (errors.unit as string | undefined) ??
                    'Gagal menghapus unit kerja.';
                setDeleteError(message);
            },
            onFinish: () => setDeleting(false),
        });
    }

    return (
        <>
            <Head title={`Struktur ${unitLabel}`} />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Struktur {unitLabel}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Kelola hierarki {unitLabel.toLowerCase()}, penentuan{' '}
                            {supervisorLabel.toLowerCase()} unit, dan pemindahan
                            posisi struktur tanpa memutus riwayat data.
                        </p>
                    </div>

                    <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-nowrap lg:justify-end">
                        {tree.length > 0 && (
                            <>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={expandAll}
                                    className="min-h-11 whitespace-nowrap sm:min-h-9"
                                >
                                    <ChevronDown
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Buka Semua
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={collapseAll}
                                    className="min-h-11 whitespace-nowrap sm:min-h-9"
                                >
                                    <ChevronRight
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Tutup Semua
                                </Button>
                            </>
                        )}
                        {canCreate && (
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => openCreateDialog(null)}
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                <Plus className="size-4" aria-hidden="true" />
                                Tambah {unitLabel}
                            </Button>
                        )}
                    </div>
                </header>

                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-lg border bg-muted/25 px-4 py-2.5 text-sm">
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Total {unitLabel}:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.total_units}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">Aktif:</span>
                        <span className="font-semibold tabular-nums">
                            {summary.active_units}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Unit Induk:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.root_units}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Kedalaman Struktur:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.max_depth} tingkat
                        </span>
                    </div>
                </div>

                <form
                    onSubmit={handleSearchSubmit}
                    className="flex flex-col gap-3 sm:flex-row sm:items-center"
                >
                    <div className="relative flex-1">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <label htmlFor="unit-search" className="sr-only">
                            Cari {unitLabel}
                        </label>
                        <Input
                            id="unit-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={`Cari nama ${unitLabel.toLowerCase()}, kode, atau pimpinan...`}
                            className="pl-9"
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={status}
                            onValueChange={(value) => {
                                setStatus(value);
                                applyFilters(search, value);
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-44 sm:min-h-9"
                                aria-label="Filter status unit kerja"
                            >
                                <SelectValue placeholder="Status unit" />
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

                <div
                    className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_340px]"
                    aria-busy={isFiltering}
                >
                    <section aria-label={`Daftar Pohon ${unitLabel}`}>
                        {isFiltering ? (
                            <div className="flex items-center justify-center gap-2 rounded-lg border bg-card px-6 py-12 text-sm text-muted-foreground">
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <span>
                                    Memuat struktur {unitLabel.toLowerCase()}...
                                </span>
                            </div>
                        ) : tree.length === 0 ? (
                            <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                                <Network
                                    className="mb-3 size-8 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <h2 className="text-base font-semibold">
                                    {hasActiveFilter
                                        ? `Tidak ada ${unitLabel.toLowerCase()} yang sesuai filter`
                                        : `Belum ada ${unitLabel.toLowerCase()} terdaftar`}
                                </h2>
                                <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                    {hasActiveFilter
                                        ? 'Ubah kata kunci pencarian atau pilih status lain untuk menampilkan struktur organisasi.'
                                        : `Mulai susun struktur instansi dengan membuat ${unitLabel.toLowerCase()} induk pertama.`}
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
                                                onClick={() =>
                                                    openCreateDialog(null)
                                                }
                                                className="min-h-11 sm:min-h-9"
                                            >
                                                <Plus
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                                Tambah {unitLabel} Pertama
                                            </Button>
                                        )
                                    )}
                                </div>
                            </div>
                        ) : (
                            <UnitTree
                                nodes={tree}
                                expandedIds={expandedIds}
                                selectedUnitId={selectedUnit?.id ?? null}
                                unitLabel={unitLabel}
                                canCreate={canCreate}
                                canUpdate={canUpdate}
                                canDelete={canDelete}
                                onToggleExpand={handleToggleExpand}
                                onSelect={(unit) => setSelectedUnitId(unit.id)}
                                onCreateChild={(parent) =>
                                    openCreateDialog(parent)
                                }
                                onEdit={openEditDialog}
                                onMove={openMoveDialog}
                                onDelete={openDeleteDialog}
                            />
                        )}
                    </section>

                    <aside
                        aria-label={`Detail ${unitLabel}`}
                        className="h-fit rounded-lg border bg-card p-4"
                    >
                        {selectedUnit ? (
                            <div className="space-y-4">
                                <div className="space-y-1.5 border-b pb-3">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h2 className="text-base font-semibold">
                                            {selectedUnit.name}
                                        </h2>
                                        <Badge
                                            variant={
                                                selectedUnit.is_active
                                                    ? 'default'
                                                    : 'secondary'
                                            }
                                        >
                                            {selectedUnit.is_active
                                                ? 'Aktif'
                                                : 'Nonaktif'}
                                        </Badge>
                                    </div>
                                    {selectedUnit.code && (
                                        <p className="font-mono text-xs text-muted-foreground">
                                            Kode: {selectedUnit.code}
                                        </p>
                                    )}
                                </div>

                                <dl className="space-y-3 text-sm">
                                    <div>
                                        <dt className="text-xs font-medium text-muted-foreground">
                                            Jalur Hierarki
                                        </dt>
                                        <dd className="mt-1 flex flex-wrap items-center gap-1 text-xs">
                                            {selectedAncestors.map(
                                                (ancestor, index) => (
                                                    <span
                                                        key={ancestor.id}
                                                        className="inline-flex items-center gap-1"
                                                    >
                                                        {index > 0 && (
                                                            <span
                                                                className="text-muted-foreground"
                                                                aria-hidden="true"
                                                            >
                                                                /
                                                            </span>
                                                        )}
                                                        <span
                                                            className={
                                                                ancestor.id ===
                                                                selectedUnit.id
                                                                    ? 'font-medium text-foreground'
                                                                    : 'text-muted-foreground'
                                                            }
                                                        >
                                                            {ancestor.name}
                                                        </span>
                                                    </span>
                                                ),
                                            )}
                                        </dd>
                                    </div>

                                    <div>
                                        <dt className="text-xs font-medium text-muted-foreground">
                                            {supervisorLabel} Unit
                                        </dt>
                                        <dd className="mt-0.5">
                                            {selectedUnit.leader ? (
                                                <div>
                                                    <p className="font-medium">
                                                        {
                                                            selectedUnit.leader
                                                                .name
                                                        }
                                                    </p>
                                                    {(selectedUnit.leader.nip ||
                                                        selectedUnit.leader
                                                            .position) && (
                                                        <p className="text-xs text-muted-foreground">
                                                            {[
                                                                selectedUnit
                                                                    .leader.nip,
                                                                selectedUnit
                                                                    .leader
                                                                    .position,
                                                            ]
                                                                .filter(Boolean)
                                                                .join(' | ')}
                                                        </p>
                                                    )}
                                                </div>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    Belum ditentukan
                                                </span>
                                            )}
                                        </dd>
                                    </div>

                                    <div className="grid grid-cols-3 gap-2 rounded-md border bg-muted/20 p-2.5 text-center">
                                        <div>
                                            <dt className="text-[11px] text-muted-foreground">
                                                Tingkat
                                            </dt>
                                            <dd className="mt-0.5 font-semibold tabular-nums">
                                                {selectedUnit.depth + 1}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-[11px] text-muted-foreground">
                                                Sub-unit
                                            </dt>
                                            <dd className="mt-0.5 font-semibold tabular-nums">
                                                {selectedUnit.children_count}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-[11px] text-muted-foreground">
                                                {employeeLabel}
                                            </dt>
                                            <dd className="mt-0.5 font-semibold tabular-nums">
                                                {selectedUnit.members_count}
                                            </dd>
                                        </div>
                                    </div>
                                </dl>

                                {(canCreate || canUpdate || canDelete) && (
                                    <div className="flex flex-col gap-2 border-t pt-3">
                                        {canCreate && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    openCreateDialog(
                                                        selectedUnit,
                                                    )
                                                }
                                                className="min-h-11 justify-start sm:min-h-9"
                                            >
                                                <GitBranchPlus
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                                Tambah Sub-unit
                                            </Button>
                                        )}
                                        {canUpdate && (
                                            <div className="grid grid-cols-2 gap-2">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        openEditDialog(
                                                            selectedUnit,
                                                        )
                                                    }
                                                    className="min-h-11 sm:min-h-9"
                                                >
                                                    <Pencil
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                    Ubah
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        openMoveDialog(
                                                            selectedUnit,
                                                        )
                                                    }
                                                    className="min-h-11 sm:min-h-9"
                                                >
                                                    <MoveRight
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                    Pindahkan
                                                </Button>
                                            </div>
                                        )}
                                        {canDelete && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    openDeleteDialog(
                                                        selectedUnit,
                                                    )
                                                }
                                                className="min-h-11 justify-start text-destructive hover:text-destructive sm:min-h-9"
                                            >
                                                <Trash2
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                                Hapus {unitLabel}
                                            </Button>
                                        )}
                                    </div>
                                )}
                            </div>
                        ) : (
                            <div className="flex flex-col items-center py-8 text-center">
                                <FolderTree
                                    className="mb-2 size-6 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <p className="text-sm font-medium">
                                    Pilih {unitLabel}
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Klik salah satu {unitLabel.toLowerCase()}{' '}
                                    pada pohon struktur untuk melihat jalur
                                    hierarki dan pimpinan unit.
                                </p>
                            </div>
                        )}
                    </aside>
                </div>
            </div>

            <Dialog
                open={formDialogOpen}
                onOpenChange={(open) => {
                    if (!unitForm.processing) {
                        setFormDialogOpen(open);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {editingUnit
                                ? `Ubah ${unitLabel}`
                                : `Tambah ${unitLabel}`}
                        </DialogTitle>
                        <DialogDescription>
                            {editingUnit
                                ? `Perbarui identitas, induk struktur, atau pimpinan ${unitLabel.toLowerCase()}.`
                                : `Tambahkan ${unitLabel.toLowerCase()} baru ke dalam struktur organisasi instansi.`}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitUnitForm} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="unit-name">Nama {unitLabel}</Label>
                            <Input
                                id="unit-name"
                                value={unitForm.data.name}
                                onChange={(event) =>
                                    unitForm.setData('name', event.target.value)
                                }
                                placeholder={`Contoh: Bidang Kepegawaian`}
                                required
                                autoFocus
                            />
                            <InputError message={unitForm.errors.name} />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="unit-code">
                                    Kode Unit (Opsional)
                                </Label>
                                <Input
                                    id="unit-code"
                                    value={unitForm.data.code}
                                    onChange={(event) =>
                                        unitForm.setData(
                                            'code',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Contoh: KEP-01"
                                />
                                <InputError message={unitForm.errors.code} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="unit-leader">
                                    {supervisorLabel} Unit (Opsional)
                                </Label>
                                <Select
                                    value={unitForm.data.leader_member_id}
                                    onValueChange={(value) =>
                                        unitForm.setData(
                                            'leader_member_id',
                                            value,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="unit-leader"
                                        className="w-full"
                                    >
                                        <SelectValue
                                            placeholder={`Pilih ${employeeLabel.toLowerCase()}`}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">
                                            Belum ditentukan
                                        </SelectItem>
                                        {leaderOptions.map((leader) => (
                                            <SelectItem
                                                key={leader.id}
                                                value={String(leader.id)}
                                            >
                                                {leader.name}
                                                {leader.nip
                                                    ? ` (${leader.nip})`
                                                    : ''}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError
                                    message={unitForm.errors.leader_member_id}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="unit-parent">
                                {unitLabel} Induk
                            </Label>
                            <Select
                                value={unitForm.data.parent_id}
                                onValueChange={(value) =>
                                    unitForm.setData('parent_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="unit-parent"
                                    className="w-full"
                                >
                                    <SelectValue
                                        placeholder={`Pilih induk ${unitLabel.toLowerCase()}`}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        Tidak ada (Level Teratas)
                                    </SelectItem>
                                    {availableParentOptionsForEdit.map(
                                        (option) => (
                                            <SelectItem
                                                key={option.id}
                                                value={String(option.id)}
                                            >
                                                {'\u00A0\u00A0'.repeat(
                                                    option.depth,
                                                )}
                                                {option.name}
                                                {option.code
                                                    ? ` [${option.code}]`
                                                    : ''}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            <InputError message={unitForm.errors.parent_id} />
                        </div>

                        <div className="flex items-center gap-2.5 pt-1">
                            <Checkbox
                                id="unit-active"
                                checked={unitForm.data.is_active}
                                onCheckedChange={(checked) =>
                                    unitForm.setData(
                                        'is_active',
                                        checked === true,
                                    )
                                }
                            />
                            <Label
                                htmlFor="unit-active"
                                className="cursor-pointer font-normal"
                            >
                                {unitLabel} aktif digunakan dalam operasional
                            </Label>
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setFormDialogOpen(false)}
                                disabled={unitForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={unitForm.processing}
                            >
                                {unitForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                {editingUnit
                                    ? 'Simpan Perubahan'
                                    : `Simpan ${unitLabel}`}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={movingUnit !== null}
                onOpenChange={(open) => {
                    if (!open && !moveForm.processing) {
                        setMovingUnit(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Pindahkan {unitLabel}</DialogTitle>
                        <DialogDescription>
                            Ubah posisi induk untuk{' '}
                            <span className="font-medium text-foreground">
                                {movingUnit?.name}
                            </span>
                            . Seluruh sub-unit di bawahnya akan otomatis
                            menyesuaikan jalur hierarki.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitMoveForm} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="move-unit-parent">
                                {unitLabel} Induk Tujuan
                            </Label>
                            <Select
                                value={moveForm.data.parent_id}
                                onValueChange={(value) =>
                                    moveForm.setData('parent_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="move-unit-parent"
                                    className="w-full"
                                >
                                    <SelectValue
                                        placeholder={`Pilih induk tujuan`}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        Jadikan Unit Induk (Level Teratas)
                                    </SelectItem>
                                    {availableParentOptionsForMove.map(
                                        (option) => (
                                            <SelectItem
                                                key={option.id}
                                                value={String(option.id)}
                                            >
                                                {'\u00A0\u00A0'.repeat(
                                                    option.depth,
                                                )}
                                                {option.name}
                                                {option.code
                                                    ? ` [${option.code}]`
                                                    : ''}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            <InputError message={moveForm.errors.parent_id} />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setMovingUnit(null)}
                                disabled={moveForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={moveForm.processing}
                            >
                                {moveForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                Pindahkan Posisi
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deletingUnit !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setDeletingUnit(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Hapus {unitLabel}</DialogTitle>
                        <DialogDescription>
                            Anda yakin ingin menghapus{' '}
                            <span className="font-medium text-foreground">
                                {deletingUnit?.name}
                            </span>
                            ? Tindakan ini tidak dapat dibatalkan.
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

                    {!deleteError &&
                        deletingUnit &&
                        (deletingUnit.children_count > 0 ||
                            deletingUnit.members_count > 0) && (
                            <Alert variant="destructive">
                                <AlertCircle
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <AlertDescription>
                                    Unit ini masih memiliki{' '}
                                    {deletingUnit.children_count} sub-unit dan{' '}
                                    {deletingUnit.members_count}{' '}
                                    {employeeLabel.toLowerCase()}. Pindahkan
                                    terlebih dahulu sebelum menghapus.
                                </AlertDescription>
                            </Alert>
                        )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingUnit(null)}
                            disabled={deleting}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmDeleteUnit}
                            disabled={deleting}
                        >
                            {deleting && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Hapus {unitLabel}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
