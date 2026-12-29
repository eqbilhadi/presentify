<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $member_id
 * @property int|null $work_schedule_id
 * @property array<int|string, array<string, mixed>>|null $custom_weekly_days_json
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property string|null $notes
 * @property int|null $assigned_by_member_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 * @property-read WorkSchedule|null $workSchedule
 * @property-read Member|null $assignedByMember
 */
class MemberSchedule extends Model
{
    use Auditable;

    protected $table = 'att_member_schedules';

    protected $fillable = [
        'member_id',
        'work_schedule_id',
        'custom_weekly_days_json',
        'effective_from',
        'effective_to',
        'notes',
        'assigned_by_member_id',
    ];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'work_schedule_id' => 'integer',
            'custom_weekly_days_json' => 'array',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'assigned_by_member_id' => 'integer',
        ];
    }

    public function auditLabel(): string
    {
        return "Jadwal Pegawai #{$this->member_id} (mulai {$this->effective_from->toDateString()})";
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<WorkSchedule, $this> */
    public function workSchedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class, 'work_schedule_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function assignedByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'assigned_by_member_id');
    }

    /** @param Builder<MemberSchedule> $query */
    public function scopeEffectiveOn(Builder $query, CarbonInterface|string $date): void
    {
        $dateString = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        $query->whereDate('effective_from', '<=', $dateString)
            ->where(static function (Builder $sub) use ($dateString): void {
                $sub->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $dateString);
            });
    }
}
