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
