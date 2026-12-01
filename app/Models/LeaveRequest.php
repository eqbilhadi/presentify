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
 * @property string $request_type leave | sick | official_travel | permit
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property int $total_days
 * @property string|null $reason
 * @property array<string, mixed>|null $custom_data
 * @property array<string, mixed>|null $ocr_payload
 * @property string|null $attachment_path
 * @property string $status draft | pending | approved | rejected | cancelled
 * @property int $current_step
 * @property Carbon|null $submitted_at
 * @property Carbon|null $decided_at
 * @property-read Member $member
 * @property-read Unit|null $unit
 * @property-read AttendancePolicy|null $policy
 * @property-read Workflow|null $workflow
 * @property-read Collection<int, Approval> $approvals
 */
class LeaveRequest extends Model
{
    use Auditable;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const TYPE_LEAVE = 'leave';

    public const TYPE_SICK = 'sick';

    public const TYPE_OFFICIAL_TRAVEL = 'official_travel';

    public const TYPE_PERMIT = 'permit';

    protected $table = 'att_leave_requests';

    protected $fillable = [
        'member_id',
        'unit_id',
        'policy_id',
        'workflow_id',
        'request_type',
        'start_date',
        'end_date',
        'total_days',
        'reason',
        'custom_data',
        'ocr_payload',
        'attachment_path',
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
            'start_date' => 'date',
            'end_date' => 'date',
            'total_days' => 'integer',
            'custom_data' => 'array',
            'ocr_payload' => 'array',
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

    /** @return MorphMany<Approval, $this> */
    public function approvals(): MorphMany
    {
        return $this->morphMany(Approval::class, 'approvable')->orderBy('step_order');
    }
}
