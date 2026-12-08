<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string|null $code
 * @property string|null $description
 * @property string $target_type leave_request | attendance_correction
 * @property int|null $unit_id
 * @property array<int, array<string, mixed>> $steps_json
 * @property int $priority
 * @property bool $is_default
 * @property bool $is_active
 * @property-read Unit|null $unit
 * @property-read Collection<int, LeaveRequest> $leaveRequests
 * @property-read Collection<int, Approval> $approvals
 */
class Workflow extends Model
{
    use Auditable;

    public const TARGET_LEAVE_REQUEST = 'leave_request';

    public const TARGET_OVERTIME_REQUEST = 'overtime_request';

    public const TARGET_ATTENDANCE_CORRECTION = 'attendance_correction';

    public const APPROVER_UNIT_LEADER = 'unit_leader';

    public const APPROVER_PARENT_UNIT_LEADER = 'parent_unit_leader';

    public const APPROVER_ROLE = 'role';

    public const APPROVER_SPECIFIC_MEMBER = 'specific_member';

    /** @var array<int, string> */
    public const TARGET_TYPES = [
        self::TARGET_LEAVE_REQUEST,
        self::TARGET_OVERTIME_REQUEST,
        self::TARGET_ATTENDANCE_CORRECTION,
    ];

    /** @var array<int, string> */
    public const APPROVER_TYPES = [
        self::APPROVER_UNIT_LEADER,
        self::APPROVER_PARENT_UNIT_LEADER,
        self::APPROVER_ROLE,
        self::APPROVER_SPECIFIC_MEMBER,
    ];

    protected $table = 'wf_workflows';

    protected $fillable = [
        'name',
        'code',
        'description',
        'target_type',
        'unit_id',
        'steps_json',
        'priority',
        'is_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'unit_id' => 'integer',
            'steps_json' => 'array',
            'priority' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'workflow_id');
    }

    /** @return HasMany<Approval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(Approval::class, 'workflow_id');
    }

    /** @param Builder<Workflow> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<Workflow> $query */
    public function scopeDefault(Builder $query): void
    {
        $query->where('is_default', true);
    }
}
