<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $workflow_id
 * @property string $approvable_type
 * @property int $approvable_id
 * @property int $step_order
 * @property string $step_name
 * @property string $approver_type
 * @property string|null $approver_role_id
 * @property int|null $assigned_member_id
 * @property int|null $acted_by_member_id
 * @property int|null $delegation_id
 * @property string $status pending | approved | rejected | skipped | cancelled
 * @property string|null $decision_notes
 * @property Carbon|null $acted_at
 * @property-read Workflow|null $workflow
 * @property-read Model $approvable
 * @property-read Member|null $assignedMember
 * @property-read Member|null $actedByMember
 * @property-read Delegation|null $delegation
 * @property-read Role|null $approverRole
 */
class Approval extends Model
{
    use Auditable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'wf_approvals';

    protected $fillable = [
        'workflow_id',
        'approvable_type',
        'approvable_id',
        'step_order',
        'step_name',
        'approver_type',
        'approver_role_id',
        'assigned_member_id',
        'acted_by_member_id',
        'delegation_id',
        'status',
        'decision_notes',
        'acted_at',
    ];

    protected function casts(): array
    {
        return [
            'workflow_id' => 'integer',
            'approvable_id' => 'integer',
            'step_order' => 'integer',
            'assigned_member_id' => 'integer',
            'acted_by_member_id' => 'integer',
            'delegation_id' => 'integer',
            'acted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Workflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class, 'workflow_id');
    }

    /** @return MorphTo<Model, $this> */
    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<Member, $this> */
    public function assignedMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'assigned_member_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function actedByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'acted_by_member_id');
    }

    /** @return BelongsTo<Delegation, $this> */
    public function delegation(): BelongsTo
    {
        return $this->belongsTo(Delegation::class, 'delegation_id');
    }

    /** @return BelongsTo<Role, $this> */
    public function approverRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'approver_role_id');
    }

    /** @param Builder<Approval> $query */
    public function scopePending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }
}
