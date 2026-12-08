import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowDown,
    ArrowUp,
    GitBranch,
    Pencil,
    Plus,
    Power,
    Search,
    Trash2,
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
    destroy as destroyWorkflowRoute,
    store as storeWorkflowRoute,
    toggleStatus as toggleWorkflowStatusRoute,
    update as updateWorkflowRoute,
    index as workflowsIndexRoute,
} from '@/routes/tenant/workflows';
import type {
    MemberUnitOption,
    WorkflowApproverOption,
    WorkflowApproverType,
    WorkflowItem,
    WorkflowMemberOption,
    WorkflowRoleOption,
    WorkflowStepDefinition,
    WorkflowSummary,
    WorkflowTargetOption,
    WorkflowTargetType,
} from '@/types';

type Props = {
    workflows: WorkflowItem[];
    summary: WorkflowSummary;
    unitOptions: MemberUnitOption[];
    roleOptions: WorkflowRoleOption[];
    memberOptions: WorkflowMemberOption[];
    targetTypeOptions: WorkflowTargetOption[];
    approverTypeOptions: WorkflowApproverOption[];
    filters: {
        search: string;
        target_type: string;
        status: string;
    };
};

type StepFormRow = {
    step: number;
    name: string;
    approver_type: WorkflowApproverType;
    approver_role_id: string;
    approver_member_id: string;
    allow_delegation: boolean;
    auto_skip_if_requester_is_approver: boolean;
};

type WorkflowFormState = {
    name: string;
    code: string;
    description: string;
    target_type: WorkflowTargetType;
    unit_id: string;
    priority: string;
    is_default: boolean;
    is_active: boolean;
    steps: StepFormRow[];
};

const TARGET_LABELS: Record<WorkflowTargetType, string> = {
    leave_request: 'Pengajuan Izin & Cuti',
    overtime_request: 'Pengajuan Lembur',
    attendance_correction: 'Koreksi Presensi',
};

const APPROVER_LABELS: Record<WorkflowApproverType, string> = {
    unit_leader: 'Atasan Unit Langsung',
    parent_unit_leader: 'Atasan Unit Induk',
    role: 'Peran Tenant',
    specific_member: 'Pegawai Tertentu',
};

function makeDefaultStep(stepOrder = 1): StepFormRow {
    return {
        step: stepOrder,
        name:
            stepOrder === 1
                ? 'Persetujuan Atasan Langsung'
                : `Tahap ${stepOrder}`,
        approver_type: 'unit_leader',
        approver_role_id: 'none',
        approver_member_id: 'none',
        allow_delegation: true,
        auto_skip_if_requester_is_approver: true,
    };
}

function toStepFormRows(steps: WorkflowStepDefinition[]): StepFormRow[] {
    if (steps.length === 0) {
        return [makeDefaultStep(1)];
    }

    return steps.map((step, index) => ({
        step: index + 1,
        name: step.name,
        approver_type: step.approver_type,
        approver_role_id: step.approver_role_id ?? 'none',
        approver_member_id:
            step.approver_member_id !== null
                ? String(step.approver_member_id)
                : 'none',
        allow_delegation: step.allow_delegation,
        auto_skip_if_requester_is_approver:
            step.auto_skip_if_requester_is_approver,
    }));
}

export default function WorkflowIndex({
    workflows,
    summary,
    unitOptions,
    roleOptions,
    memberOptions,
    targetTypeOptions,
    approverTypeOptions,
    filters,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('workflows.create');
    const canUpdate = can('workflows.update');
    const canDelete = can('workflows.delete');

    const unitLabel = useTerminology('unit', 'Unit Kerja');

    const [search, setSearch] = useState(filters.search);
    const [targetFilter, setTargetFilter] = useState(
        filters.target_type || 'all',
    );
    const [statusFilter, setStatusFilter] = useState(filters.status || 'all');
    const [isFiltering, setIsFiltering] = useState(false);
    const [togglingId, setTogglingId] = useState<number | null>(null);
    const [actionError, setActionError] = useState<string | null>(null);

    const [formDialogOpen, setFormDialogOpen] = useState(false);
    const [editingWorkflow, setEditingWorkflow] = useState<WorkflowItem | null>(
        null,
    );

    const workflowForm = useForm<WorkflowFormState>({
        name: '',
        code: '',
        description: '',
        target_type: 'leave_request',
        unit_id: 'none',
        priority: '100',
        is_default: false,
        is_active: true,
        steps: [makeDefaultStep(1)],
    });

    const [deletingWorkflow, setDeletingWorkflow] =
        useState<WorkflowItem | null>(null);
    const [deleting, setDeleting] = useState(false);

    const hasActiveFilter =
        filters.search.trim() !== '' ||
        filters.target_type !== 'all' ||
        filters.status !== 'all';

    const errorMap = workflowForm.errors as Record<string, string | undefined>;

    function applyFilters(
        nextSearch: string,
        nextTarget: string,
        nextStatus: string,
    ) {
        setIsFiltering(true);
        router.get(
            workflowsIndexRoute.url({
                query: {
                    ...(nextSearch.trim() !== ''
                        ? { search: nextSearch.trim() }
                        : {}),
                    ...(nextTarget !== 'all'
                        ? { target_type: nextTarget }
                        : {}),
                    ...(nextStatus !== 'all' ? { status: nextStatus } : {}),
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
        applyFilters(search, targetFilter, statusFilter);
    }

    function handleResetFilters() {
        setSearch('');
        setTargetFilter('all');
        setStatusFilter('all');
        applyFilters('', 'all', 'all');
    }

    function openCreateDialog() {
        setEditingWorkflow(null);
        workflowForm.clearErrors();
        workflowForm.setData({
            name: '',
            code: '',
            description: '',
            target_type: 'leave_request',
            unit_id: 'none',
            priority: '100',
            is_default: false,
            is_active: true,
            steps: [makeDefaultStep(1)],
        });
        setFormDialogOpen(true);
    }

    function openEditDialog(workflow: WorkflowItem) {
        setEditingWorkflow(workflow);
        workflowForm.clearErrors();
        workflowForm.setData({
            name: workflow.name,
            code: workflow.code ?? '',
            description: workflow.description ?? '',
            target_type: workflow.target_type,
            unit_id:
                workflow.unit_id !== null ? String(workflow.unit_id) : 'none',
            priority: String(workflow.priority),
            is_default: workflow.is_default,
            is_active: workflow.is_active,
            steps: toStepFormRows(workflow.steps),
        });
        setFormDialogOpen(true);
    }

    function addStepRow() {
        const nextOrder = workflowForm.data.steps.length + 1;
        workflowForm.setData('steps', [
            ...workflowForm.data.steps,
            makeDefaultStep(nextOrder),
        ]);
    }

    function updateStepRow(index: number, patch: Partial<StepFormRow>) {
        const next = workflowForm.data.steps.map((row, idx) =>
            idx === index ? { ...row, ...patch } : row,
        );
        workflowForm.setData('steps', next);
    }

    function moveStepRow(index: number, direction: -1 | 1) {
        const target = index + direction;
        if (target < 0 || target >= workflowForm.data.steps.length) {
            return;
        }

        const next = [...workflowForm.data.steps];
        const [moved] = next.splice(index, 1);
        next.splice(target, 0, moved);

        workflowForm.setData(
            'steps',
            next.map((row, idx) => ({ ...row, step: idx + 1 })),
        );
    }

    function removeStepRow(index: number) {
        if (workflowForm.data.steps.length <= 1) {
            return;
        }

        workflowForm.setData(
            'steps',
            workflowForm.data.steps
                .filter((_, idx) => idx !== index)
                .map((row, idx) => ({ ...row, step: idx + 1 })),
        );
    }

    function submitWorkflowForm(event: React.FormEvent) {
        event.preventDefault();

        workflowForm.transform((data) => ({
            name: data.name,
            code: data.code.trim() === '' ? null : data.code,
            description:
                data.description.trim() === '' ? null : data.description,
            target_type: data.target_type,
            unit_id: data.unit_id === 'none' ? null : Number(data.unit_id),
            priority: Number(data.priority || 100),
            is_default: data.is_default,
            is_active: data.is_active,
            steps: data.steps.map((step, index) => ({
                step: index + 1,
                name: step.name,
                approver_type: step.approver_type,
                approver_role_id:
                    step.approver_type === 'role' &&
                    step.approver_role_id !== 'none'
                        ? step.approver_role_id
                        : null,
                approver_member_id:
                    step.approver_type === 'specific_member' &&
                    step.approver_member_id !== 'none'
                        ? Number(step.approver_member_id)
                        : null,
                allow_delegation: step.allow_delegation,
                auto_skip_if_requester_is_approver:
                    step.auto_skip_if_requester_is_approver,
            })),
        }));

        if (editingWorkflow) {
            workflowForm.put(updateWorkflowRoute.url(editingWorkflow.id), {
                preserveScroll: true,
                onSuccess: () => setFormDialogOpen(false),
            });

            return;
        }

        workflowForm.post(storeWorkflowRoute.url(), {
            preserveScroll: true,
            onSuccess: () => setFormDialogOpen(false),
        });
    }

    function handleToggleStatus(workflow: WorkflowItem) {
        if (!canUpdate || togglingId !== null) {
            return;
        }

        setActionError(null);
        setTogglingId(workflow.id);
        router.patch(
            toggleWorkflowStatusRoute.url(workflow.id),
            {},
            {
                preserveScroll: true,
                onError: (errors) => {
                    setActionError(
                        (errors.workflow as string | undefined) ??
                            'Gagal mengubah status alur persetujuan.',
                    );
                },
                onFinish: () => setTogglingId(null),
            },
        );
    }

    function confirmDeleteWorkflow() {
        if (!deletingWorkflow || deleting) {
            return;
        }

        setDeleting(true);
        setActionError(null);
        router.delete(destroyWorkflowRoute.url(deletingWorkflow.id), {
            preserveScroll: true,
            onSuccess: () => setDeletingWorkflow(null),
            onError: (errors) => {
                setActionError(
                    (errors.workflow as string | undefined) ??
                        'Gagal menghapus alur persetujuan.',
                );
                setDeletingWorkflow(null);
            },
            onFinish: () => setDeleting(false),
        });
    }

    return (
        <>
            <Head title="Alur Persetujuan" />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Alur Persetujuan
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Susun rantai persetujuan berjenjang per jenis
                            pengajuan dan cakupan {unitLabel.toLowerCase()}.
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
                            Tambah Alur Persetujuan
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
                        <span className="text-muted-foreground">Aktif:</span>
                        <span className="font-semibold tabular-nums">
                            {summary.active}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">Default:</span>
                        <span className="font-semibold tabular-nums">
                            {summary.default_count}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Spesifik {unitLabel}:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.unit_scoped}
                        </span>
                    </div>
                </div>

                {actionError && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>{actionError}</AlertDescription>
                    </Alert>
                )}

                <form
                    onSubmit={handleSearchSubmit}
                    className="flex flex-col gap-3 lg:flex-row lg:items-center"
                >
                    <div className="relative flex-1">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <label htmlFor="workflow-search" className="sr-only">
                            Cari alur persetujuan
                        </label>
                        <Input
                            id="workflow-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={`Cari nama alur, kode, atau ${unitLabel.toLowerCase()}...`}
                            className="pl-9"
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={targetFilter}
                            onValueChange={(value) => {
                                setTargetFilter(value);
                                applyFilters(search, value, statusFilter);
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-48 sm:min-h-9"
                                aria-label="Filter jenis pengajuan"
                            >
                                <SelectValue placeholder="Semua Jenis" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Semua Jenis</SelectItem>
                                {targetTypeOptions.map((option) => (
                                    <SelectItem
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        <Select
                            value={statusFilter}
                            onValueChange={(value) => {
                                setStatusFilter(value);
                                applyFilters(search, targetFilter, value);
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-40 sm:min-h-9"
                                aria-label="Filter status alur"
                            >
                                <SelectValue placeholder="Semua Status" />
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

                <section aria-busy={isFiltering}>
                    {isFiltering ? (
                        <div className="flex items-center justify-center gap-2 rounded-lg border bg-card px-6 py-12 text-sm text-muted-foreground">
                            <Spinner className="size-4" aria-hidden="true" />
                            <span>Memuat daftar alur persetujuan...</span>
                        </div>
                    ) : workflows.length === 0 ? (
                        <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                            <GitBranch
                                className="mb-3 size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <h2 className="text-base font-semibold">
                                {hasActiveFilter
                                    ? 'Tidak ada alur persetujuan yang sesuai filter'
                                    : 'Belum ada alur persetujuan'}
                            </h2>
                            <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                {hasActiveFilter
                                    ? 'Ubah kata kunci pencarian, jenis pengajuan, atau filter status untuk melihat alur lain.'
                                    : 'Definisikan alur persetujuan berjenjang untuk pengajuan izin, cuti, atau koreksi presensi.'}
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
                                            Tambah Alur Pertama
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
                                                Alur Persetujuan
                                            </th>
                                            <th className="px-4 py-3">
                                                Jenis & Cakupan
                                            </th>
                                            <th className="px-4 py-3">
                                                Rantai Tahapan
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
                                        {workflows.map((workflow) => {
                                            const isToggling =
                                                togglingId === workflow.id;

                                            return (
                                                <tr
                                                    key={workflow.id}
                                                    className="hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <span className="font-medium text-foreground">
                                                                {workflow.name}
                                                            </span>
                                                            {workflow.is_default && (
                                                                <Badge variant="default">
                                                                    Default
                                                                </Badge>
                                                            )}
                                                        </div>
                                                        {workflow.code && (
                                                            <div className="mt-0.5 font-mono text-xs text-muted-foreground">
                                                                {workflow.code}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="text-sm">
                                                            {TARGET_LABELS[
                                                                workflow
                                                                    .target_type
                                                            ] ??
                                                                workflow.target_type}
                                                        </div>
                                                        <div className="text-xs text-muted-foreground">
                                                            {workflow.unit
                                                                ? workflow.unit
                                                                      .name
                                                                : 'Global Instansi'}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="flex flex-wrap gap-1.5">
                                                            {workflow.steps.map(
                                                                (step) => (
                                                                    <Badge
                                                                        key={`${workflow.id}-step-${step.step}`}
                                                                        variant="outline"
                                                                        className="text-[11px] tabular-nums"
                                                                    >
                                                                        {
                                                                            step.step
                                                                        }
                                                                        .{' '}
                                                                        {
                                                                            step.name
                                                                        }{' '}
                                                                        (
                                                                        {APPROVER_LABELS[
                                                                            step
                                                                                .approver_type
                                                                        ] ??
                                                                            step.approver_type}
                                                                        )
                                                                    </Badge>
                                                                ),
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <Badge
                                                            variant={
                                                                workflow.is_active
                                                                    ? 'default'
                                                                    : 'secondary'
                                                            }
                                                        >
                                                            {workflow.is_active
                                                                ? 'Aktif'
                                                                : 'Nonaktif'}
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
                                                                                    workflow,
                                                                                )
                                                                            }
                                                                            aria-label={
                                                                                workflow.is_active
                                                                                    ? `Nonaktifkan ${workflow.name}`
                                                                                    : `Aktifkan ${workflow.name}`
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
                                                                                    workflow,
                                                                                )
                                                                            }
                                                                            aria-label={`Ubah ${workflow.name}`}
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
                                                                            setDeletingWorkflow(
                                                                                workflow,
                                                                            )
                                                                        }
                                                                        aria-label={`Hapus ${workflow.name}`}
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
                                {workflows.map((workflow) => (
                                    <div
                                        key={workflow.id}
                                        className="space-y-3 rounded-lg border bg-card p-4"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <h2 className="font-medium">
                                                        {workflow.name}
                                                    </h2>
                                                    {workflow.is_default && (
                                                        <Badge variant="default">
                                                            Default
                                                        </Badge>
                                                    )}
                                                </div>
                                                <p className="text-xs text-muted-foreground">
                                                    {TARGET_LABELS[
                                                        workflow.target_type
                                                    ] ??
                                                        workflow.target_type}{' '}
                                                    |{' '}
                                                    {workflow.unit
                                                        ? workflow.unit.name
                                                        : 'Global Instansi'}
                                                </p>
                                            </div>
                                            <Badge
                                                variant={
                                                    workflow.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {workflow.is_active
                                                    ? 'Aktif'
                                                    : 'Nonaktif'}
                                            </Badge>
                                        </div>

                                        <div className="flex flex-wrap gap-1.5">
                                            {workflow.steps.map((step) => (
                                                <Badge
                                                    key={`${workflow.id}-m-step-${step.step}`}
                                                    variant="outline"
                                                    className="text-[11px] tabular-nums"
                                                >
                                                    {step.step}. {step.name}
                                                </Badge>
                                            ))}
                                        </div>

                                        {(canUpdate || canDelete) && (
                                            <div className="flex flex-wrap gap-2 border-t pt-3">
                                                {canUpdate && (
                                                    <>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                handleToggleStatus(
                                                                    workflow,
                                                                )
                                                            }
                                                            className="min-h-11"
                                                        >
                                                            <Power
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                            {workflow.is_active
                                                                ? 'Nonaktifkan'
                                                                : 'Aktifkan'}
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openEditDialog(
                                                                    workflow,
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
                                                            setDeletingWorkflow(
                                                                workflow,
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
                    if (!workflowForm.processing) {
                        setFormDialogOpen(open);
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {editingWorkflow
                                ? 'Ubah Alur Persetujuan'
                                : 'Tambah Alur Persetujuan'}
                        </DialogTitle>
                        <DialogDescription>
                            Atur cakupan unit, jenis pengajuan, serta urutan
                            tahapan penyetuju.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitWorkflowForm} className="space-y-5">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="wf-name">Nama Alur</Label>
                                <Input
                                    id="wf-name"
                                    value={workflowForm.data.name}
                                    onChange={(event) =>
                                        workflowForm.setData(
                                            'name',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Contoh: Persetujuan Berjenjang ASN"
                                    required
                                    autoFocus
                                />
                                <InputError message={errorMap.name} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="wf-code">Kode (Opsional)</Label>
                                <Input
                                    id="wf-code"
                                    value={workflowForm.data.code}
                                    onChange={(event) =>
                                        workflowForm.setData(
                                            'code',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Contoh: WF-CUTI-STD"
                                />
                                <InputError message={errorMap.code} />
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-3">
                            <div className="space-y-2">
                                <Label htmlFor="wf-target">
                                    Jenis Pengajuan
                                </Label>
                                <Select
                                    value={workflowForm.data.target_type}
                                    onValueChange={(value) =>
                                        workflowForm.setData(
                                            'target_type',
                                            value as WorkflowTargetType,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="wf-target"
                                        className="w-full"
                                    >
                                        <SelectValue placeholder="Pilih jenis" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {targetTypeOptions.map((option) => (
                                            <SelectItem
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errorMap.target_type} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="wf-unit">
                                    Cakupan {unitLabel}
                                </Label>
                                <Select
                                    value={workflowForm.data.unit_id}
                                    onValueChange={(value) =>
                                        workflowForm.setData('unit_id', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="wf-unit"
                                        className="w-full"
                                    >
                                        <SelectValue
                                            placeholder={`Pilih ${unitLabel.toLowerCase()}`}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">
                                            Global Instansi
                                        </SelectItem>
                                        {unitOptions.map((unit) => (
                                            <SelectItem
                                                key={unit.id}
                                                value={String(unit.id)}
                                            >
                                                {'\u00A0\u00A0'.repeat(
                                                    unit.depth,
                                                )}
                                                {unit.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errorMap.unit_id} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="wf-priority">Prioritas</Label>
                                <Input
                                    id="wf-priority"
                                    type="number"
                                    min={1}
                                    max={9999}
                                    value={workflowForm.data.priority}
                                    onChange={(event) =>
                                        workflowForm.setData(
                                            'priority',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>

                        <div className="space-y-3 rounded-lg border bg-muted/20 p-3.5">
                            <div className="flex items-center justify-between">
                                <Label>Tahapan Persetujuan Berjenjang</Label>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={addStepRow}
                                >
                                    <Plus
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    Tambah Tahap
                                </Button>
                            </div>

                            <div className="space-y-3">
                                {workflowForm.data.steps.map((step, index) => (
                                    <div
                                        key={`wf-step-row-${index}`}
                                        className="space-y-3 rounded-md border bg-background p-3"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <Badge
                                                variant="secondary"
                                                className="tabular-nums"
                                            >
                                                Tahap {index + 1}
                                            </Badge>
                                            <div className="flex items-center gap-1">
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={index === 0}
                                                    onClick={() =>
                                                        moveStepRow(index, -1)
                                                    }
                                                    aria-label={`Naikkan tahap ${index + 1}`}
                                                    className="size-8"
                                                >
                                                    <ArrowUp
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={
                                                        index ===
                                                        workflowForm.data.steps
                                                            .length -
                                                            1
                                                    }
                                                    onClick={() =>
                                                        moveStepRow(index, 1)
                                                    }
                                                    aria-label={`Turunkan tahap ${index + 1}`}
                                                    className="size-8"
                                                >
                                                    <ArrowDown
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={
                                                        workflowForm.data.steps
                                                            .length <= 1
                                                    }
                                                    onClick={() =>
                                                        removeStepRow(index)
                                                    }
                                                    aria-label={`Hapus tahap ${index + 1}`}
                                                    className="size-8 text-destructive hover:text-destructive"
                                                >
                                                    <Trash2
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </Button>
                                            </div>
                                        </div>

                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`step-name-${index}`}
                                                >
                                                    Nama Tahap
                                                </Label>
                                                <Input
                                                    id={`step-name-${index}`}
                                                    value={step.name}
                                                    onChange={(event) =>
                                                        updateStepRow(index, {
                                                            name: event.target
                                                                .value,
                                                        })
                                                    }
                                                    required
                                                />
                                                <InputError
                                                    message={
                                                        errorMap[
                                                            `steps.${index}.name`
                                                        ]
                                                    }
                                                />
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`step-type-${index}`}
                                                >
                                                    Penyetuju
                                                </Label>
                                                <Select
                                                    value={step.approver_type}
                                                    onValueChange={(value) =>
                                                        updateStepRow(index, {
                                                            approver_type:
                                                                value as WorkflowApproverType,
                                                        })
                                                    }
                                                >
                                                    <SelectTrigger
                                                        id={`step-type-${index}`}
                                                        className="w-full"
                                                    >
                                                        <SelectValue placeholder="Pilih tipe penyetuju" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {approverTypeOptions.map(
                                                            (option) => (
                                                                <SelectItem
                                                                    key={
                                                                        option.value
                                                                    }
                                                                    value={
                                                                        option.value
                                                                    }
                                                                >
                                                                    {
                                                                        option.label
                                                                    }
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </div>

                                        {step.approver_type === 'role' && (
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`step-role-${index}`}
                                                >
                                                    Pilih Peran Penyetuju
                                                </Label>
                                                <Select
                                                    value={
                                                        step.approver_role_id
                                                    }
                                                    onValueChange={(value) =>
                                                        updateStepRow(index, {
                                                            approver_role_id:
                                                                value,
                                                        })
                                                    }
                                                >
                                                    <SelectTrigger
                                                        id={`step-role-${index}`}
                                                        className="w-full"
                                                    >
                                                        <SelectValue placeholder="Pilih peran" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="none">
                                                            Pilih peran
                                                        </SelectItem>
                                                        {roleOptions.map(
                                                            (role) => (
                                                                <SelectItem
                                                                    key={
                                                                        role.id
                                                                    }
                                                                    value={
                                                                        role.id
                                                                    }
                                                                >
                                                                    {role.name}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                                <InputError
                                                    message={
                                                        errorMap[
                                                            `steps.${index}.approver_role_id`
                                                        ]
                                                    }
                                                />
                                            </div>
                                        )}

                                        {step.approver_type ===
                                            'specific_member' && (
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`step-member-${index}`}
                                                >
                                                    Pilih Pegawai Penyetuju
                                                </Label>
                                                <Select
                                                    value={
                                                        step.approver_member_id
                                                    }
                                                    onValueChange={(value) =>
                                                        updateStepRow(index, {
                                                            approver_member_id:
                                                                value,
                                                        })
                                                    }
                                                >
                                                    <SelectTrigger
                                                        id={`step-member-${index}`}
                                                        className="w-full"
                                                    >
                                                        <SelectValue placeholder="Pilih pegawai" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="none">
                                                            Pilih pegawai
                                                        </SelectItem>
                                                        {memberOptions.map(
                                                            (member) => (
                                                                <SelectItem
                                                                    key={
                                                                        member.id
                                                                    }
                                                                    value={String(
                                                                        member.id,
                                                                    )}
                                                                >
                                                                    {
                                                                        member.name
                                                                    }
                                                                    {member.nip
                                                                        ? ` (${member.nip})`
                                                                        : ''}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                                <InputError
                                                    message={
                                                        errorMap[
                                                            `steps.${index}.approver_member_id`
                                                        ]
                                                    }
                                                />
                                            </div>
                                        )}

                                        <div className="flex flex-wrap gap-4 pt-1">
                                            <div className="flex items-center gap-2">
                                                <Checkbox
                                                    id={`step-delegation-${index}`}
                                                    checked={
                                                        step.allow_delegation
                                                    }
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        updateStepRow(index, {
                                                            allow_delegation:
                                                                checked ===
                                                                true,
                                                        })
                                                    }
                                                />
                                                <Label
                                                    htmlFor={`step-delegation-${index}`}
                                                    className="cursor-pointer text-xs font-normal"
                                                >
                                                    Izinkan Plt. / delegasi
                                                    aktif
                                                </Label>
                                            </div>

                                            <div className="flex items-center gap-2">
                                                <Checkbox
                                                    id={`step-autoskip-${index}`}
                                                    checked={
                                                        step.auto_skip_if_requester_is_approver
                                                    }
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        updateStepRow(index, {
                                                            auto_skip_if_requester_is_approver:
                                                                checked ===
                                                                true,
                                                        })
                                                    }
                                                />
                                                <Label
                                                    htmlFor={`step-autoskip-${index}`}
                                                    className="cursor-pointer text-xs font-normal"
                                                >
                                                    Lewati jika pengaju adalah
                                                    penyetuju
                                                </Label>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="flex flex-wrap gap-6 pt-1">
                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="wf-default"
                                    checked={workflowForm.data.is_default}
                                    onCheckedChange={(checked) =>
                                        workflowForm.setData(
                                            'is_default',
                                            checked === true,
                                        )
                                    }
                                />
                                <Label
                                    htmlFor="wf-default"
                                    className="cursor-pointer font-normal"
                                >
                                    Jadikan alur default untuk jenis pengajuan
                                    ini
                                </Label>
                            </div>

                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="wf-active"
                                    checked={workflowForm.data.is_active}
                                    onCheckedChange={(checked) =>
                                        workflowForm.setData(
                                            'is_active',
                                            checked === true,
                                        )
                                    }
                                />
                                <Label
                                    htmlFor="wf-active"
                                    className="cursor-pointer font-normal"
                                >
                                    Alur aktif digunakan
                                </Label>
                            </div>
                        </div>
                        <InputError
                            message={errorMap.is_default ?? errorMap.is_active}
                        />

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setFormDialogOpen(false)}
                                disabled={workflowForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={workflowForm.processing}
                            >
                                {workflowForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                {editingWorkflow
                                    ? 'Simpan Perubahan'
                                    : 'Simpan Alur'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deletingWorkflow !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setDeletingWorkflow(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Hapus Alur Persetujuan</DialogTitle>
                        <DialogDescription>
                            Anda yakin ingin menghapus alur{' '}
                            <span className="font-medium text-foreground">
                                {deletingWorkflow?.name}
                            </span>
                            ? Tindakan ini tidak dapat dibatalkan.
                        </DialogDescription>
                    </DialogHeader>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingWorkflow(null)}
                            disabled={deleting}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmDeleteWorkflow}
                            disabled={deleting}
                        >
                            {deleting && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Hapus Alur
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
