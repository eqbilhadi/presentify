import type { MemberUnitRef } from './organization';

export type AttendanceWorkPattern = 'fixed' | 'shift' | 'flexi';

export type AttendanceMethod =
    | 'gps_selfie'
    | 'wifi_ip'
    | 'qr_kiosk'
    | 'browser_remote';

export type FixedScheduleRule = {
    start_time: string;
    end_time: string;
    break_minutes?: number;
};

export type ShiftScheduleRule = {
    code: string;
    name: string;
    start_time: string;
    end_time: string;
    crosses_midnight: boolean;
};

export type FlexiScheduleRule = {
    required_daily_minutes: number;
    earliest_check_in: string;
    latest_check_in: string;
};

export type GeofenceRule = {
    enabled: boolean;
    latitude: number | null;
    longitude: number | null;
    radius_meters: number;
};

export type AttendancePolicyRules = {
    timezone?: string;
    allowed_methods: AttendanceMethod[];
    working_days: number[];
    late_tolerance_minutes: number;
    monthly_late_tolerance_minutes: number;
    fixed?: FixedScheduleRule;
    shifts?: ShiftScheduleRule[];
    flexi?: FlexiScheduleRule;
    geofence?: GeofenceRule;
    allowed_ips?: string[];
};

export type AttendancePolicyItem = {
    id: number;
    name: string;
    code: string | null;
    description: string | null;
    unit_id: number | null;
    unit: MemberUnitRef | null;
    target_position: string | null;
    work_pattern: AttendanceWorkPattern;
    rules_json: AttendancePolicyRules;
    custom_fields_count: number;
    priority: number;
    is_default: boolean;
    is_active: boolean;
};

export type AttendancePolicySummary = {
    total: number;
    active: number;
    default_count: number;
    unit_scoped: number;
};

export type PolicyOptionItem = {
    value: string;
    label: string;
    description: string;
};

export type CustomFieldType =
    | 'text'
    | 'textarea'
    | 'number'
    | 'date'
    | 'select'
    | 'checkbox'
    | 'file';

export type PolicyLeaveRequestType =
    | 'leave'
    | 'sick'
    | 'official_travel'
    | 'permit';

export type CustomFieldOption = {
    value: string;
    label: string;
};

export type CustomFieldValidation = {
    min: number | null;
    max: number | null;
    max_length: number | null;
};

export type CustomFieldDefinition = {
    key: string;
    label: string;
    type: CustomFieldType;
    required: boolean;
    request_types?: PolicyLeaveRequestType[];
    placeholder: string | null;
    help_text: string | null;
    options: CustomFieldOption[];
    validation: CustomFieldValidation;
    order: number;
};

export type CustomFieldPreset = {
    key: string;
    label: string;
    description: string;
    fields: CustomFieldDefinition[];
};

export type CustomFieldSchemaEditorData = {
    policy: {
        id: number;
        name: string;
        code: string | null;
        work_pattern: AttendanceWorkPattern;
        is_default: boolean;
        is_active: boolean;
    };
    fields: CustomFieldDefinition[];
    json_schema: Record<string, unknown>;
    field_type_options: PolicyOptionItem[];
    request_type_options: { value: PolicyLeaveRequestType; label: string }[];
    presets: CustomFieldPreset[];
};

export type AttendanceStatus =
    | 'present'
    | 'late'
    | 'early_leave'
    | 'absent'
    | 'leave'
    | 'holiday';

export type FraudRiskLevel = 'low' | 'medium' | 'high' | 'critical';

export type FraudReviewStatus =
    | 'pending'
    | 'confirmed_fraud'
    | 'false_positive';

export type FraudMechanicalTimingSignal = {
    triggered?: boolean;
    score?: number;
    sample_size?: number;
    std_dev_seconds?: number | null;
    summary?: string;
};

export type FraudLocationAnomalySignal = {
    triggered?: boolean;
    score?: number;
    anomaly_types?: string[];
    recent_unresolved_count?: number;
    summary?: string;
};

export type FraudLivenessSignal = {
    triggered?: boolean;
    score?: number;
    duration_ms?: number | null;
    confidence?: number | null;
    std_dev_ms?: number | null;
    summary?: string;
};

export type FraudVisionSignal = {
    status?: string;
    triggered?: boolean;
    score?: number;
    photo_path?: string | null;
    screen_moire_detected?: boolean;
    screen_moire_score?: number;
    scene_mismatch_detected?: boolean;
    scene_mismatch_score?: number;
    summary?: string;
    error?: string | null;
};

export type FraudSignalsPayload = {
    mechanical_timing?: FraudMechanicalTimingSignal;
    location_anomalies?: FraudLocationAnomalySignal;
    uniform_liveness?: FraudLivenessSignal;
    vision?: FraudVisionSignal;
};

export type AttendanceFraudAssessmentSummary = {
    id: number;
    risk_score: number;
    risk_level: FraudRiskLevel;
    signals: FraudSignalsPayload;
    model_name: string | null;
    analyzed_at: string | null;
    review_status: FraudReviewStatus;
    reviewed_by_name: string | null;
    reviewed_at: string | null;
    review_notes: string | null;
};

export type AttendanceReportRecord = {
    id: number;
    attendance_date: string;
    member_id: number;
    member_name: string;
    member_nip: string | null;
    unit_name: string;
    policy_name: string;
    work_pattern: string;
    status: AttendanceStatus;
    status_label: string;
    check_in_at: string | null;
    check_out_at: string | null;
    check_in_method: string | null;
    check_in_method_label: string;
    late_minutes: number;
    early_leave_minutes: number;
    worked_minutes: number;
    overtime_minutes?: number;
    fraud_score: number | null;
    fraud_assessment?: AttendanceFraudAssessmentSummary | null;
    is_offline_sync: boolean;
    is_overridden?: boolean;
    override_reason?: string | null;
    notes: string | null;
};

export type AttendanceReportPagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

export type AttendanceReportSummary = {
    total_records: number;
    present_count: number;
    late_count: number;
    leave_count: number;
    absent_count: number;
    on_time_rate: number;
    total_late_minutes: number;
    average_worked_minutes: number;
};

export type AttendanceUnitBreakdownItem = {
    unit_id: number | null;
    unit_name: string;
    total: number;
    present: number;
    late: number;
    leave_or_absent: number;
    total_late_minutes: number;
    on_time_rate: number;
};

export type AttendanceReportColumnOption = {
    key: string;
    label: string;
};

export type AttendanceReportMemberOption = {
    id: number;
    name: string;
    nip: string | null;
};

export type AttendanceReportUnitOption = {
    id: number;
    name: string;
    code: string | null;
    depth: number;
    path: string;
};

export type AttendanceCheckInMember = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
    has_bound_device?: boolean;
    bound_device_label?: string | null;
    unit: {
        id: number;
        name: string;
        code: string | null;
    } | null;
};

export type AttendanceActivePolicy = {
    id: number;
    name: string;
    code: string | null;
    work_pattern: AttendanceWorkPattern;
    allowed_methods: AttendanceMethod[];
    rules_json: AttendancePolicyRules;
};

export type AttendanceEvaluationFlags = {
    status: string;
    raw_late_minutes: number;
    tolerated_late_minutes: number;
    unexcused_late_minutes: number;
    consumed_monthly_tolerance_minutes: number;
    remaining_monthly_tolerance_minutes: number;
    monthly_quota_exceeded: boolean;
    matched_shift_code: string | null;
    matched_shift_name: string | null;
    scheduled_start_at: string | null;
    scheduled_end_at: string | null;
    required_daily_minutes: number | null;
    target_duration_met: boolean | null;
    overtime_minutes: number | null;
};

export type AttendanceRecordItem = {
    id: number;
    client_uuid: string | null;
    attendance_date: string;
    work_pattern: AttendanceWorkPattern;
    shift_code: string | null;
    check_in_at: string | null;
    check_out_at: string | null;
    check_in_method: AttendanceMethod | null;
    check_out_method: AttendanceMethod | null;
    has_check_in_photo: boolean;
    has_check_out_photo: boolean;
    status: AttendanceStatus;
    late_minutes: number;
    early_leave_minutes: number;
    worked_minutes: number;
    is_offline_sync: boolean;
    integrity_flags: {
        evaluation?: AttendanceEvaluationFlags;
        anomalies?: unknown[];
    } | null;
    notes: string | null;
};

export type LivenessMetaPayload = {
    passed: boolean;
    confidence: number;
    challenges: string[];
    duration_ms: number;
};
