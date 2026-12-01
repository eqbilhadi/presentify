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
 * @property int $from_member_id
 * @property int $to_member_id
 * @property int $unit_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string|null $notes
 * @property bool $is_active
 * @property-read Member $fromMember
 * @property-read Member $toMember
 * @property-read Unit $unit
 */
class Delegation extends Model
{
    use Auditable;

    protected $table = 'org_delegations';

    protected $fillable = [
        'from_member_id',
        'to_member_id',
        'unit_id',
        'starts_at',
        'ends_at',
        'notes',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'from_member_id' => 'integer',
            'to_member_id' => 'integer',
            'unit_id' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function fromMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'from_member_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function toMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'to_member_id');
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @param Builder<Delegation> $query */
    public function scopeActiveAt(Builder $query, ?CarbonInterface $at = null): void
    {
        $point = $at ?? now();

        $query->where('is_active', true)
            ->where('starts_at', '<=', $point)
            ->where('ends_at', '>=', $point);
    }

    public function isCurrentlyActive(?CarbonInterface $at = null): bool
    {
        $point = $at ?? now();

        return $this->is_active
            && $this->starts_at->lessThanOrEqualTo($point)
            && $this->ends_at->greaterThanOrEqualTo($point);
    }
}
