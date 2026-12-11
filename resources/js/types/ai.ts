import type {
    AttendancePolicyRules,
    AttendanceWorkPattern,
} from './attendance';

export type AiCommandQueryCellValue = string | number | boolean | null;

export type AiCommandQueryRow = Record<string, AiCommandQueryCellValue>;

export type AiCommandQueryResult = {
    question: string;
    sql: string;
    explanation: string;
    summary: string;
    columns: string[];
    rows: AiCommandQueryRow[];
    row_count: number;
    max_rows: number;
    execution_ms: number;
    model: string;
};

export type AiPolicyDraftPayload = {
    name: string;
    code: string | null;
    description: string | null;
    unit_id: number | null;
    target_position: string | null;
    work_pattern: AttendanceWorkPattern;
    priority: number;
    is_default: boolean;
    is_active: boolean;
    rules_json: AttendancePolicyRules;
    custom_fields_schema?: null;
};

export type AiCommandPolicyDraftResult = {
    instruction: string;
    summary: string;
    draft: AiPolicyDraftPayload;
    warnings: string[];
    model: string;
};

export type StoredAiPolicyDraft = {
    instruction: string;
    summary: string;
    warnings: string[];
    draft: AiPolicyDraftPayload;
    createdAt: number;
};

export type AiFeatureKey =
    | 'fraud_scoring'
    | 'ocr_document'
    | 'command_bar'
    | 'policy_draft';

export type AiUsageStatus = 'success' | 'failed' | 'quota_exceeded';

export type CentralAiQuotaSummary = {
    total_tenants: number;
    ai_enabled_tenants: number;
    near_or_over_limit_tenants: number;
    total_tokens_used: number;
    total_token_limit: number;
    total_requests: number;
    success_requests: number;
    failed_requests: number;
    quota_exceeded_requests: number;
};

export type CentralAiFeatureBreakdown = {
    feature: AiFeatureKey;
    requests: number;
    tokens: number;
    avg_latency_ms: number;
};

export type CentralAiTenantQuotaItem = {
    tenant_id: string;
    name: string;
    slug: string;
    is_active: boolean;
    contact_email: string | null;
    period_month: string;
    has_quota_record: boolean;
    monthly_token_limit: number;
    tokens_used: number;
    remaining_tokens: number;
    usage_percent: number;
    is_enabled: boolean;
    requests_count: number;
    failed_count: number;
    last_used_at: string | null;
};

export type CentralAiUsageLogItem = {
    id: number;
    tenant_id: string;
    tenant_name: string;
    tenant_slug: string | null;
    user_id: number | null;
    user_name: string | null;
    feature: string;
    model: string;
    prompt_tokens: number;
    completion_tokens: number;
    total_tokens: number;
    latency_ms: number;
    status: string;
    error_message: string | null;
    created_at: string | null;
};

export type CentralAiTenantOption = {
    id: string;
    name: string;
    slug: string;
};

export type CentralAiQuotaFilters = {
    period_month: string;
    search: string;
    log_tenant_id: string;
    log_feature: string;
    log_status: string;
};
