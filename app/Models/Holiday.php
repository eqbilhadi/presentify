<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon $holiday_date
 * @property string $name
 * @property string $holiday_type national | joint_leave | company
 * @property bool $is_recurring
 * @property int|null $unit_id
 * @property string|null $notes
 * @property int|null $created_by_member_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Unit|null $unit
 * @property-read Member|null $createdByMember
 */
class Holiday extends Model
{
    use Auditable;

    public const TYPE_NATIONAL = 'national';

    public const TYPE_JOINT_LEAVE = 'joint_leave';

    public const TYPE_COMPANY = 'company';

    /** @var array<int, string> */
    public const TYPES = [
        self::TYPE_NATIONAL,
        self::TYPE_JOINT_LEAVE,
        self::TYPE_COMPANY,
    ];

    protected $table = 'att_holidays';

    protected $fillable = [
        'holiday_date',
        'name',
        'holiday_type',
        'is_recurring',
        'unit_id',
        'notes',
        'created_by_member_id',
    ];

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date',
            'is_recurring' => 'boolean',
            'unit_id' => 'integer',
            'created_by_member_id' => 'integer',
        ];
    }

    public function auditLabel(): string
    {
        return "{$this->name} ({$this->holiday_date->toDateString()})";
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function createdByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by_member_id');
    }
}
