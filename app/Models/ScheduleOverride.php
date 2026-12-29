<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $member_id
 * @property Carbon $schedule_date
 * @property string $override_type working | off | shift
 * @property string|null $shift_code
 * @property string|null $start_time
 * @property string|null $end_time
 * @property int $break_minutes
 * @property bool $crosses_midnight
 * @property int|null $policy_id
 * @property string|null $reason
 * @property int|null $assigned_by_member_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 * @property-read AttendancePolicy|null $policy
 * @property-read Member|null $assignedByMember
 */
class ScheduleOverride extends Model
{
    use Auditable;

    public const TYPE_WORKING = 'working';

    public const TYPE_OFF = 'off';

    public const TYPE_SHIFT = 'shift';

    /** @var array<int, string> */
    public const TYPES = [
        self::TYPE_WORKING,
        self::TYPE_OFF,
        self::TYPE_SHIFT,
    ];

    protected $table = 'att_schedule_overrides';

    protected $fillable = [
        'member_id',
        'schedule_date',
        'override_type',
        'shift_code',
        'start_time',
        'end_time',
        'break_minutes',
        'crosses_midnight',
        'policy_id',
        'reason',
        'assigned_by_member_id',
    ];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'schedule_date' => 'date',
            'break_minutes' => 'integer',
            'crosses_midnight' => 'boolean',
            'policy_id' => 'integer',
            'assigned_by_member_id' => 'integer',
        ];
    }

    public function auditLabel(): string
    {
        return "Roster {$this->schedule_date->toDateString()} (Pegawai #{$this->member_id})";
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<AttendancePolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(AttendancePolicy::class, 'policy_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function assignedByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'assigned_by_member_id');
    }
}
