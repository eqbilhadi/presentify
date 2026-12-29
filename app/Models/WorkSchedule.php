<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property int|null $unit_id
 * @property int|null $policy_id
 * @property array<int|string, array<string, mixed>> $weekly_days_json
 * @property bool $is_default
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Unit|null $unit
 * @property-read AttendancePolicy|null $policy
 * @property-read Collection<int, MemberSchedule> $memberSchedules
 */
class WorkSchedule extends Model
{
    use Auditable;

    public const MODE_FIXED = 'fixed';

    public const MODE_SHIFT = 'shift';

    public const MODE_FLEXI = 'flexi';

    public const MODE_OFF = 'off';

    /** @var array<int, string> */
    public const MODES = [
        self::MODE_FIXED,
        self::MODE_SHIFT,
        self::MODE_FLEXI,
        self::MODE_OFF,
    ];

    protected $table = 'att_work_schedules';

    protected $fillable = [
        'name',
        'code',
        'description',
        'unit_id',
        'policy_id',
        'weekly_days_json',
        'is_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'unit_id' => 'integer',
            'policy_id' => 'integer',
            'weekly_days_json' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function auditLabel(): string
    {
        return "{$this->name} ({$this->code})";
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

    /** @return HasMany<MemberSchedule, $this> */
    public function memberSchedules(): HasMany
    {
        return $this->hasMany(MemberSchedule::class, 'work_schedule_id');
    }

    /** @param Builder<WorkSchedule> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<WorkSchedule> $query */
    public function scopeDefault(Builder $query): void
    {
        $query->where('is_default', true);
    }
}
