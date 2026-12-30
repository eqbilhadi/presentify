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

export type ScheduleSource =
    | 'override'
    | 'holiday'
    | 'member_schedule'
    | 'unit_schedule'
    | 'default_schedule'
    | 'policy_fallback';

export type ScheduleOverrideType = 'working' | 'shift' | 'off';

export type ResolvedDayScheduleItem = {
    date: string;
    day_of_week_iso: number;
    source: ScheduleSource;
    is_working_day: boolean;
    is_holiday: boolean;
    holiday_name: string | null;
    work_pattern: ScheduleDayMode;
    shift_code: string | null;
    shift_name: string | null;
    start_time: string | null;
    end_time: string | null;
    crosses_midnight: boolean;
    break_minutes: number;
    earliest_check_in: string | null;
    latest_check_in: string | null;
    required_daily_minutes: number | null;
    late_tolerance_minutes: number | null;
    policy_id: number | null;
    policy_name: string | null;
    work_schedule_id: number | null;
    work_schedule_name: string | null;
    override_id: number | null;
    override_reason: string | null;
};

export type RosterDayHeader = {
    date: string;
    day_of_week_iso: number;
    short_label: string;
    label: string;
    is_weekend: boolean;
    is_today: boolean;
};

export type RosterMemberInfo = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
    unit_id: number | null;
    unit_name: string | null;
};

export type CurrentMemberScheduleInfo = {
    id: number;
    work_schedule_id: number | null;
    work_schedule_name: string | null;
    work_schedule_code: string | null;
    has_custom_days: boolean;
    custom_weekly_days_json: WeeklyDaysMap | null;
    effective_from: string;
    effective_to: string | null;
    notes: string | null;
};

export type RosterMatrixRow = {
    member: RosterMemberInfo;
    current_member_schedule: CurrentMemberScheduleInfo | null;
    days: Record<string, ResolvedDayScheduleItem>;
};

export type RosterSummary = {
    total_members: number;
    override_cells_count: number;
    holiday_cells_count: number;
    working_cells_count: number;
    off_cells_count: number;
};

export type RosterTemplateOption = {
    id: number;
    name: string;
    code: string;
    unit_id: number | null;
    unit_name: string | null;
    is_default: boolean;
    weekly_days_json: WeeklyDaysMap;
};

export type RosterShiftOption = {
    code: string;
    name: string;
    start_time: string;
    end_time: string;
    crosses_midnight: boolean;
    policy_id: number;
    policy_name: string;
};

export type RosterImportResult = {
    imported: number;
    skipped: number;
    errors: Array<{
        row: number;
        message: string;
    }>;
};

export type PersonalScheduleMemberInfo = {
    id: number;
    name: string;
    nip: string | null;
    position: string | null;
    unit_name: string | null;
};

export type PersonalCurrentScheduleInfo = {
    work_schedule_name: string | null;
    work_schedule_code: string | null;
    has_custom_days: boolean;
    effective_from: string;
    effective_to: string | null;
};

export type PersonalScheduleDayItem = ResolvedDayScheduleItem & {
    short_label: string;
    label: string;
    is_weekend: boolean;
    is_today: boolean;
};

export type PersonalScheduleSummary = {
    working_days_count: number;
    off_days_count: number;
    holiday_days_count: number;
    override_days_count: number;
    total_required_minutes: number;
};
