<?php

declare(strict_types=1);

namespace App\Data\Schedule;

use App\Models\AttendancePolicy;

final readonly class ResolvedDaySchedule
{
    public const SOURCE_OVERRIDE = 'override';

    public const SOURCE_HOLIDAY = 'holiday';

    public const SOURCE_MEMBER_SCHEDULE = 'member_schedule';

    public const SOURCE_UNIT_SCHEDULE = 'unit_schedule';

    public const SOURCE_DEFAULT_SCHEDULE = 'default_schedule';

    public const SOURCE_POLICY_FALLBACK = 'policy_fallback';

    public function __construct(
        public string $date,
        public int $dayOfWeekIso,
        public string $source,
        public bool $isWorkingDay,
        public bool $isHoliday,
        public ?string $holidayName,
        public string $workPattern,
        public ?string $shiftCode,
        public ?string $shiftName,
        public ?string $startTime,
        public ?string $endTime,
        public bool $crossesMidnight,
        public int $breakMinutes,
        public ?string $earliestCheckIn,
        public ?string $latestCheckIn,
        public ?int $requiredDailyMinutes,
        public ?int $lateToleranceMinutes,
        public ?AttendancePolicy $policy,
        public ?int $workScheduleId = null,
        public ?string $workScheduleName = null,
        public ?int $overrideId = null,
        public ?string $overrideReason = null,
    ) {}

    /**
     * @return array{
     *     date: string,
     *     day_of_week_iso: int,
     *     source: string,
     *     is_working_day: bool,
     *     is_holiday: bool,
     *     holiday_name: string|null,
     *     work_pattern: string,
     *     shift_code: string|null,
     *     shift_name: string|null,
     *     start_time: string|null,
     *     end_time: string|null,
     *     crosses_midnight: bool,
     *     break_minutes: int,
     *     earliest_check_in: string|null,
     *     latest_check_in: string|null,
     *     required_daily_minutes: int|null,
     *     late_tolerance_minutes: int|null,
     *     policy_id: int|null,
     *     policy_name: string|null,
     *     work_schedule_id: int|null,
     *     work_schedule_name: string|null,
     *     override_id: int|null,
     *     override_reason: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'day_of_week_iso' => $this->dayOfWeekIso,
            'source' => $this->source,
            'is_working_day' => $this->isWorkingDay,
            'is_holiday' => $this->isHoliday,
            'holiday_name' => $this->holidayName,
            'work_pattern' => $this->workPattern,
            'shift_code' => $this->shiftCode,
            'shift_name' => $this->shiftName,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'crosses_midnight' => $this->crossesMidnight,
            'break_minutes' => $this->breakMinutes,
            'earliest_check_in' => $this->earliestCheckIn,
            'latest_check_in' => $this->latestCheckIn,
            'required_daily_minutes' => $this->requiredDailyMinutes,
            'late_tolerance_minutes' => $this->lateToleranceMinutes,
            'policy_id' => $this->policy?->id,
            'policy_name' => $this->policy?->name,
            'work_schedule_id' => $this->workScheduleId,
            'work_schedule_name' => $this->workScheduleName,
            'override_id' => $this->overrideId,
            'override_reason' => $this->overrideReason,
        ];
    }
}
