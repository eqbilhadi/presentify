export type UnitLeaderSummary = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
};

export type UnitTreeNode = {
    id: number;
    parent_id: number | null;
    path: string;
    depth: number;
    name: string;
    code: string | null;
    leader_member_id: number | null;
    leader: UnitLeaderSummary | null;
    is_active: boolean;
    children_count: number;
    members_count: number;
    matches_filter: boolean;
    children: UnitTreeNode[];
};

export type UnitParentOption = {
    id: number;
    parent_id: number | null;
    path: string;
    depth: number;
    name: string;
    code: string | null;
    is_active: boolean;
};

export type UnitTreeSummary = {
    total_units: number;
    active_units: number;
    root_units: number;
    max_depth: number;
};

export type MemberUnitRef = {
    id: number;
    name: string;
    code: string | null;
    depth: number;
    path: string;
};

export type MemberRoleRef = {
    id: string;
    name: string;
};

export type MemberListItem = {
    id: number;
    global_user_id: number;
    name: string;
    email: string | null;
    nip: string | null;
    position: string | null;
    unit_id: number | null;
    unit: MemberUnitRef | null;
    device_fingerprint: string | null;
    active_device?: {
        device_label: string | null;
        bound_at: string | null;
        last_seen_at: string | null;
    } | null;
    status: string;
    is_active: boolean;
    roles: MemberRoleRef[];
    role_ids: string[];
};

export type MemberSummary = {
    total_members: number;
    active_members: number;
    unassigned_unit: number;
    bound_devices: number;
};

export type MemberUnitOption = {
    id: number;
    name: string;
    code: string | null;
    depth: number;
    path: string;
    is_active: boolean;
};

export type MemberRoleOption = {
    id: string;
    name: string;
};

export type AvailableTenantUserOption = {
    user_id: number;
    name: string;
    email: string;
    roles: MemberRoleRef[];
    role_ids: string[];
};

export type DelegationRuntimeState =
    | 'active_now'
    | 'upcoming'
    | 'expired'
    | 'revoked';

export type DelegationMemberRef = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
};

export type DelegationListItem = {
    id: number;
    from_member_id: number;
    to_member_id: number;
    unit_id: number;
    starts_at: string;
    ends_at: string;
    starts_at_local: string;
    ends_at_local: string;
    notes: string | null;
    is_active: boolean;
    runtime_state: DelegationRuntimeState;
    from_member: DelegationMemberRef;
    to_member: DelegationMemberRef;
    unit: MemberUnitRef;
};

export type DelegationSummary = {
    total: number;
    active_now: number;
    upcoming: number;
    inactive_or_expired: number;
};

export type DelegationMemberOption = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
    unit_name: string | null;
};
