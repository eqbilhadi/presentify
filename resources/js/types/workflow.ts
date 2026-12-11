import type { CustomFieldDefinition } from './attendance';
import type { MemberRoleOption, MemberUnitRef } from './organization';

export type WorkflowTargetType =
    | 'leave_request'
    | 'overtime_request'
    | 'attendance_correction';

export type WorkflowApproverType =
    | 'unit_leader'
    | 'parent_unit_leader'
    | 'role'
    | 'specific_member';

export type WorkflowStepDefinition = {
    step: number;
    name: string;
    approver_type: WorkflowApproverType;
    approver_role_id: string | null;
    approver_member_id: number | null;
    allow_delegation: boolean;
    auto_skip_if_requester_is_approver: boolean;
};

export type WorkflowItem = {
    id: number;
    name: string;
    code: string | null;
    description: string | null;
    target_type: WorkflowTargetType;
    unit_id: number | null;
    unit: MemberUnitRef | null;
    steps: WorkflowStepDefinition[];
    priority: number;
    is_default: boolean;
    is_active: boolean;
};

export type WorkflowSummary = {
    total: number;
    active: number;
    default_count: number;
    unit_scoped: number;
};

export type WorkflowMemberOption = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
};

export type WorkflowTargetOption = {
    value: WorkflowTargetType;
    label: string;
};

export type WorkflowApproverOption = {
    value: WorkflowApproverType;
    label: string;
    description: string;
};

export type WorkflowRoleOption = MemberRoleOption;

export type LeaveRequestType = 'leave' | 'sick' | 'official_travel' | 'permit';

export type ApprovalRequestType =
    | LeaveRequestType
    | 'overtime'
    | 'attendance_correction';

export type AttendanceCorrectionType =
    | 'missed_check_in'
    | 'missed_check_out'
    | 'time_adjustment'
    | 'status_correction';

export type AttendanceCorrectionTypeOption = {
    value: AttendanceCorrectionType;
    label: string;
};

export type AttendanceCorrectionRequestItem = {
    id: number;
    attendance_date: string;
    correction_type: AttendanceCorrectionType;
    requested_check_in_time: string | null;
    requested_check_out_time: string | null;
    requested_status: string | null;
    reason: string;
    status: LeaveRequestStatus;
    current_step: number;
    submitted_at: string | null;
    decided_at: string | null;
    member: {
        id: number;
        name: string;
        nip: string | null;
        position: string | null;
    };
    unit: MemberUnitRef | null;
    workflow_name: string | null;
    approvals: ApprovalTimelineStep[];
};

export type AttendanceCorrectionSummary = {
    total: number;
    pending: number;
    approved: number;
    rejected: number;
};

export type OvertimeRequestType = 'workday' | 'weekend' | 'holiday';

export type OvertimeTypeOption = {
    value: OvertimeRequestType;
    label: string;
};

export type OvertimeRequestItem = {
    id: number;
    overtime_date: string;
    start_time: string;
    end_time: string;
    duration_minutes: number;
    approved_minutes: number | null;
    overtime_type: OvertimeRequestType;
    reason: string;
    status: LeaveRequestStatus;
    current_step: number;
    submitted_at: string | null;
    decided_at: string | null;
    member: {
        id: number;
        name: string;
        nip: string | null;
        position: string | null;
    };
    unit: MemberUnitRef | null;
    workflow_name: string | null;
    approvals: ApprovalTimelineStep[];
};

export type OvertimeWorkspaceSummary = {
    total: number;
    pending: number;
    approved: number;
    approved_minutes: number;
};

export type LeaveRequestStatus =
    | 'draft'
    | 'pending'
    | 'approved'
    | 'rejected'
    | 'cancelled';

export type ApprovalStepStatus =
    | 'pending'
    | 'approved'
    | 'rejected'
    | 'skipped'
    | 'cancelled';

export type CurrentMemberContext = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
    unit_name: string | null;
};

export type ApprovalTimelineStep = {
    id: number;
    step_order: number;
    step_name: string;
    approver_type: WorkflowApproverType;
    status: ApprovalStepStatus;
    assigned_member_name: string | null;
    approver_role_name: string | null;
    acted_by_member_name: string | null;
    delegation_from_name: string | null;
    decision_notes: string | null;
    acted_at: string | null;
};

export type LeaveRequestMemberRef = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
};

export type LeaveRequestUnitRef = {
    id: number;
    name: string;
    code: string | null;
};

export type LeaveOcrDocumentType =
    | 'sick_letter'
    | 'official_travel_order'
    | 'leave_letter'
    | 'permit_letter'
    | 'other';

export type LeaveOcrPayload = {
    status?: 'completed' | 'failed';
    document_type?: LeaveOcrDocumentType;
    suggested_request_type?: LeaveRequestType;
    document_number?: string | null;
    issuer_name?: string | null;
    extracted_start_date?: string | null;
    extracted_end_date?: string | null;
    patient_or_employee_name?: string | null;
    summary_reason?: string | null;
    confidence?: number;
    date_mismatch?: boolean;
    date_mismatch_reason?: string | null;
    model_name?: string | null;
    processed_at?: string | null;
    error?: string | null;
};

export type LeaveRequestItem = {
    id: number;
    request_type: LeaveRequestType;
    start_date: string;
    end_date: string;
    total_days: number;
    reason: string | null;
    custom_data: Record<string, string | number | boolean | null> | null;
    custom_fields_schema: CustomFieldDefinition[];
    has_attachment?: boolean;
    attachment_name?: string | null;
    ocr_payload?: LeaveOcrPayload | null;
    status: LeaveRequestStatus;
    current_step: number;
    submitted_at: string | null;
    decided_at: string | null;
    member: LeaveRequestMemberRef;
    unit: LeaveRequestUnitRef | null;
    workflow_name: string | null;
    approvals: ApprovalTimelineStep[];
};

export type ApprovalInboxItem = {
    id: number;
    step_order: number;
    total_steps: number;
    step_name: string;
    approver_type: WorkflowApproverType;
    status: ApprovalStepStatus;
    decision_notes: string | null;
    acted_at: string | null;
    can_act: boolean;
    via_delegation: boolean;
    via_all_units_permission?: boolean;
    delegation_from_name: string | null;
    approvable_kind?: 'leave' | 'overtime' | 'attendance_correction';
    overtime_request?: OvertimeRequestItem;
    correction_request?: AttendanceCorrectionRequestItem;
    leave_request: Omit<LeaveRequestItem, 'request_type'> & {
        request_type: ApprovalRequestType;
    };
};

export type ApprovalInboxSummary = {
    pending_count: number;
    delegated_pending_count: number;
    approved_by_me: number;
    rejected_by_me: number;
};

export type ActiveDelegationSummary = {
    id: number;
    from_member_name: string;
    from_member_position: string | null;
    unit_name: string;
    ends_at: string;
};

export type LeaveWorkspaceSummary = {
    total: number;
    pending: number;
    approved: number;
    rejected: number;
};

export type LeaveRequestTypeOption = {
    value: ApprovalRequestType;
    label: string;
};

export type ActivePolicyLeaveContext = {
    id: number;
    name: string;
    code: string | null;
    custom_fields_schema: CustomFieldDefinition[];
};

export type ResolvedWorkflowPreviewStep = {
    step: number;
    name: string;
    approver_type: WorkflowApproverType;
    approver_role_name: string | null;
    allow_delegation: boolean;
};

export type ResolvedWorkflowPreview = {
    id: number;
    name: string;
    code: string | null;
    steps: ResolvedWorkflowPreviewStep[];
};
