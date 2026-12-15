export type QueueMonitorSummary = {
    pending_count: number;
    reserved_count: number;
    failed_count: number;
    queues_count: number;
    queue_driver: string;
};

export type FailedJobItem = {
    id: number;
    uuid: string;
    connection: string;
    queue: string;
    display_name: string;
    short_name: string;
    tenant_id: string | null;
    tenant_name: string | null;
    exception_summary: string;
    exception_full: string;
    payload_meta: Record<string, unknown>;
    failed_at: string;
};

export type PendingJobItem = {
    id: number;
    uuid: string | null;
    queue: string;
    display_name: string;
    short_name: string;
    tenant_id: string | null;
    tenant_name: string | null;
    attempts: number;
    is_reserved: boolean;
    reserved_at: string | null;
    available_at: string;
    created_at: string;
};

export type QueueMonitorFilters = {
    queue: string;
    search: string;
};
