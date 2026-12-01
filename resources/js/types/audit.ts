export type AuditAction =
    | 'created'
    | 'updated'
    | 'deleted'
    | 'restored'
    | (string & {});

export type AuditTrailItem = {
    id: number;
    actor_user_id: number | null;
    actor_member_id: number | null;
    actor_name: string;
    actor_position: string | null;
    actor_nip: string | null;
    action: AuditAction;
    auditable_type: string;
    entity_label: string;
    auditable_id: string | null;
    auditable_label: string | null;
    summary: string | null;
    before_json: Record<string, unknown> | null;
    after_json: Record<string, unknown> | null;
    metadata_json: Record<string, unknown> | null;
    ip_address: string | null;
    user_agent: string | null;
    created_at: string;
};

export type AuditPagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

export type AuditSummary = {
    total: number;
    today_count: number;
    mutation_count: number;
    deleted_count: number;
    distinct_actors: number;
};

export type AuditFilterOption = {
    value: string;
    label: string;
};
