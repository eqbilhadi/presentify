<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $member_id
 * @property int|null $unit_id
 * @property int|null $policy_id
 * @property int|null $workflow_id
 * @property int|null $attendance_id
 * @property Carbon $attendance_date
 * @property string $correction_type missed_check_in | missed_check_out | time_adjustment | status_correction
 * @property string|null $requested_check_in_time
 * @property string|null $requested_check_out_time
 * @property string|null $requested_status
 * @property string $reason
 * @property string $status draft | pending | approved | rejected | cancelled
 * @property int $current_step
 * @property Carbon|null $submitted_at
 * @property Carbon|null $decided_at
 * @property-read Member $member
 * @property-read Unit|null $unit
 * @property-read AttendancePolicy|null $policy
 * @property-read Workflow|null $workflow
 * @property-read Attendance|null $attendance
 * @property-read Collection<int, Approval> $approvals
 */
class AttendanceCorrectionRequest extends Model
{
    use Auditable;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const TYPE_MISSED_CHECK_IN = 'missed_check_in';

    public const TYPE_MISSED_CHECK_OUT = 'missed_check_out';

    public const TYPE_TIME_ADJUSTMENT = 'time_adjustment';

    public const TYPE_STATUS_CORRECTION = 'status_correction';

    /** @var array<int, string> */
    public const TYPES = [
        self::TYPE_MISSED_CHECK_IN,
        self::TYPE_MISSED_CHECK_OUT,
        self::TYPE_TIME_ADJUSTMENT,
        self::TYPE_STATUS_CORRECTION,
    ];

    protected $table = 'att_correction_requests';

    protected $fillable = [
        'member_id',
        'unit_id',
        'policy_id',
        'workflow_id',
        'attendance_id',
        'attendance_date',
        'correction_type',
        'requested_check_in_time',
        'requested_check_out_time',
        'requested_status',
        'reason',
        'status',
        'current_step',
        'submitted_at',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'unit_id' => 'integer',
            'policy_id' => 'integer',
            'workflow_id' => 'integer',
            'attendance_id' => 'integer',
            'attendance_date' => 'date',
            'current_step' => 'integer',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @return BelongsTo<AttendancePolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(AttendancePolicy::class, 'policy_id');
    }

    /** @return BelongsTo<Workflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class, 'workflow_id');
    }

    /** @return BelongsTo<Attendance, $this> */
    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class, 'attendance_id');
    }

    /** @return MorphMany<Approval, $this> */
    public function approvals(): MorphMany
    {
        return $this->morphMany(Approval::class, 'approvable')->orderBy('step_order');
    }
}
