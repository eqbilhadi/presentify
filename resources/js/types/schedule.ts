export type ScheduleDayMode = 'fixed' | 'shift' | 'flexi' | 'off';

export type DayIsoKey = '1' | '2' | '3' | '4' | '5' | '6' | '7';

export type WeeklyDayConfig = {
    is_working_day: boolean;
    mode: ScheduleDayMode;
    start_time: string | null;
    end_time: string | null;
    break_minutes: number;
    crosses_midnight: boolean;
    shift_code: string | null;
    earliest_check_in: string | null;
    latest_check_in: string | null;
    required_daily_minutes: number | null;
    late_tolerance_minutes: number | null;
};

export type WeeklyDaysMap = Record<DayIsoKey, WeeklyDayConfig>;

export type WorkScheduleUnitRef = {
    id: number;
    name: string;
    code: string | null;
    depth: number;
    path: string;
};

export type WorkSchedulePolicyRef = {
    id: number;
    name: string;
    code: string | null;
    work_pattern: string;
};

export type WorkSchedulePolicyShiftOption = {
    code: string;
    name: string;
    start_time: string;
    end_time: string;
    crosses_midnight: boolean;
};

export type WorkSchedulePolicyOption = {
    id: number;
    name: string;
    code: string | null;
    work_pattern: string;
    is_default: boolean;
    shifts: WorkSchedulePolicyShiftOption[];
};

export type WorkScheduleItem = {
    id: number;
    name: string;
    code: string;
    description: string | null;
    unit_id: number | null;
    unit: WorkScheduleUnitRef | null;
    policy_id: number | null;
    policy: WorkSchedulePolicyRef | null;
    weekly_days_json: WeeklyDaysMap;
    is_default: boolean;
    is_active: boolean;
    assigned_members_count: number;
};

export type WorkScheduleSummary = {
    total: number;
    active: number;
    default_count: number;
    unit_scoped: number;
};

export type HolidayType = 'national' | 'joint_leave' | 'company';

export type HolidayItem = {
    id: number;
    holiday_date: string;
    effective_date: string;
    name: string;
    holiday_type: HolidayType;
    is_recurring: boolean;
    unit_id: number | null;
    unit: WorkScheduleUnitRef | null;
    notes: string | null;
};

export type HolidaySummary = {
    total: number;
    national_count: number;
    joint_leave_count: number;
    company_count: number;
    recurring_count: number;
};
