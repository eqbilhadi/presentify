import {
    ChevronRight,
    FolderTree,
    GitBranchPlus,
    MoveRight,
    Pencil,
    Trash2,
    User,
    Users,
} from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent } from '@/components/ui/collapsible';
import { cn } from '@/lib/utils';
import type { UnitTreeNode } from '@/types';

type UnitTreeProps = {
    nodes: UnitTreeNode[];
    expandedIds: Set<number>;
    selectedUnitId: number | null;
    unitLabel: string;
    canCreate: boolean;
    canUpdate: boolean;
    canDelete: boolean;
    onToggleExpand: (id: number) => void;
    onSelect: (unit: UnitTreeNode) => void;
    onCreateChild: (parent: UnitTreeNode) => void;
    onEdit: (unit: UnitTreeNode) => void;
    onMove: (unit: UnitTreeNode) => void;
    onDelete: (unit: UnitTreeNode) => void;
};

type UnitTreeItemProps = Omit<UnitTreeProps, 'nodes'> & {
    node: UnitTreeNode;
};

function UnitTreeItem({
    node,
    expandedIds,
    selectedUnitId,
    unitLabel,
    canCreate,
    canUpdate,
    canDelete,
    onToggleExpand,
    onSelect,
    onCreateChild,
    onEdit,
    onMove,
    onDelete,
}: UnitTreeItemProps) {
    const hasChildren = node.children.length > 0;
    const isExpanded = expandedIds.has(node.id);
    const isSelected = selectedUnitId === node.id;

    return (
        <div
            role="treeitem"
            aria-expanded={hasChildren ? isExpanded : undefined}
            aria-selected={isSelected}
            className="space-y-1"
        >
            <div
                className={cn(
                    'group flex flex-col gap-2 rounded-lg border px-2.5 py-2 transition-colors sm:flex-row sm:items-center sm:justify-between',
                    isSelected
                        ? 'border-primary/40 bg-primary/5'
                        : 'border-border/70 bg-card hover:bg-muted/40',
                    !node.matches_filter && 'opacity-65',
                )}
            >
                <div className="flex min-w-0 flex-1 items-start gap-1.5 sm:items-center">
                    {hasChildren ? (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            onClick={() => onToggleExpand(node.id)}
                            aria-label={
                                isExpanded
                                    ? `Tutup sub-unit ${node.name}`
                                    : `Buka sub-unit ${node.name}`
                            }
                            aria-expanded={isExpanded}
                            className="size-10 shrink-0 sm:size-7"
                        >
                            <ChevronRight
                                className={cn(
                                    'size-4 text-muted-foreground transition-transform duration-150',
                                    isExpanded && 'rotate-90',
                                )}
                                aria-hidden="true"
                            />
                        </Button>
                    ) : (
                        <span
                            className="flex size-10 shrink-0 items-center justify-center text-muted-foreground/50 sm:size-7"
                            aria-hidden="true"
                        >
                            <FolderTree className="size-3.5" />
                        </span>
                    )}

                    <button
                        type="button"
                        onClick={() => onSelect(node)}
                        className="flex min-h-10 min-w-0 flex-1 flex-col items-start justify-center gap-1 rounded-md px-1.5 py-1 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-8"
                    >
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-sm font-medium text-foreground">
                                {node.name}
                            </span>
                            {node.code && (
                                <Badge
                                    variant="outline"
                                    className="font-mono text-[11px] font-normal"
                                >
                                    {node.code}
                                </Badge>
                            )}
                            {!node.is_active && (
                                <Badge
                                    variant="secondary"
                                    className="text-[11px]"
                                >
                                    Nonaktif
                                </Badge>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                            <span className="inline-flex items-center gap-1">
                                <User className="size-3" aria-hidden="true" />
                                {node.leader
                                    ? node.leader.name
                                    : 'Belum ada pimpinan'}
                            </span>
                            <span className="inline-flex items-center gap-1 tabular-nums">
                                <Users className="size-3" aria-hidden="true" />
                                {node.members_count} anggota
                            </span>
                            {node.children_count > 0 && (
                                <span className="tabular-nums">
                                    {node.children_count} sub-unit
                                </span>
                            )}
                        </div>
                    </button>
                </div>

                {(canCreate || canUpdate || canDelete) && (
                    <div className="flex flex-wrap items-center gap-1 pl-11 sm:pl-0">
                        {canCreate && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                onClick={() => onCreateChild(node)}
                                title={`Tambah sub-${unitLabel.toLowerCase()} di ${node.name}`}
                                aria-label={`Tambah sub-unit di ${node.name}`}
                                className="size-10 sm:size-8"
                            >
                                <GitBranchPlus
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            </Button>
                        )}
                        {canUpdate && (
                            <>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    onClick={() => onMove(node)}
                                    title={`Pindahkan posisi ${node.name}`}
                                    aria-label={`Pindahkan ${node.name}`}
                                    className="size-10 sm:size-8"
                                >
                                    <MoveRight
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    onClick={() => onEdit(node)}
                                    title={`Ubah ${node.name}`}
                                    aria-label={`Ubah ${node.name}`}
                                    className="size-10 sm:size-8"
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
                                onClick={() => onDelete(node)}
                                title={`Hapus ${node.name}`}
                                aria-label={`Hapus ${node.name}`}
                                className="size-10 text-destructive hover:text-destructive sm:size-8"
                            >
                                <Trash2 className="size-4" aria-hidden="true" />
                            </Button>
                        )}
                    </div>
                )}
            </div>

            {hasChildren && (
                <Collapsible open={isExpanded}>
                    <CollapsibleContent>
                        <div
                            role="group"
                            className="ml-4 space-y-1 border-l border-border/70 pl-3 sm:ml-5 sm:pl-4"
                        >
                            {node.children.map((child) => (
                                <UnitTreeItem
                                    key={child.id}
                                    node={child}
                                    expandedIds={expandedIds}
                                    selectedUnitId={selectedUnitId}
                                    unitLabel={unitLabel}
                                    canCreate={canCreate}
                                    canUpdate={canUpdate}
                                    canDelete={canDelete}
                                    onToggleExpand={onToggleExpand}
                                    onSelect={onSelect}
                                    onCreateChild={onCreateChild}
                                    onEdit={onEdit}
                                    onMove={onMove}
                                    onDelete={onDelete}
                                />
                            ))}
                        </div>
                    </CollapsibleContent>
                </Collapsible>
            )}
        </div>
    );
}

export function UnitTree({
    nodes,
    expandedIds,
    selectedUnitId,
    unitLabel,
    canCreate,
    canUpdate,
    canDelete,
    onToggleExpand,
    onSelect,
    onCreateChild,
    onEdit,
    onMove,
    onDelete,
}: UnitTreeProps) {
    return (
        <div
            role="tree"
            aria-label={`Hierarki ${unitLabel}`}
            className="space-y-1.5"
        >
            {nodes.map((node) => (
                <UnitTreeItem
                    key={node.id}
                    node={node}
                    expandedIds={expandedIds}
                    selectedUnitId={selectedUnitId}
                    unitLabel={unitLabel}
                    canCreate={canCreate}
                    canUpdate={canUpdate}
                    canDelete={canDelete}
                    onToggleExpand={onToggleExpand}
                    onSelect={onSelect}
                    onCreateChild={onCreateChild}
                    onEdit={onEdit}
                    onMove={onMove}
                    onDelete={onDelete}
                />
            ))}
        </div>
    );
}
