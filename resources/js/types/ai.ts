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
