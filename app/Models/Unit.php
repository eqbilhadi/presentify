<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use App\Observers\UnitObserver;
use App\Services\Organization\UnitHierarchyService;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $parent_id
 * @property string $path Materialized path of unit IDs, e.g. "1/4/12"
 * @property int $depth Zero-based hierarchy depth
 * @property string $name
 * @property string|null $code
 * @property int|null $leader_member_id
 * @property bool $is_active
 * @property-read Unit|null $parent
 * @property-read Collection<int, Unit> $children
 * @property-read Member|null $leader
 * @property-read Collection<int, Member> $members
 */
#[ObservedBy([UnitObserver::class])]
class Unit extends Model
{
    use Auditable;

    protected $table = 'org_units';

    protected $fillable = [
        'parent_id',
        'path',
        'depth',
        'name',
        'code',
        'leader_member_id',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'depth' => 'integer',
            'leader_member_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Unit, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }

    /** @return BelongsTo<Member, $this> */
    public function leader(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'leader_member_id');
    }

    /** @return HasMany<Member, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class, 'unit_id');
    }

    /** @param Builder<Unit> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<Unit> $query */
    public function scopeDescendantsOf(Builder $query, self $unit, bool $includeSelf = false): void
    {
        app(UnitHierarchyService::class)->applyDescendantsScope($query, $unit, $includeSelf);
    }

    /** @param Builder<Unit> $query */
    public function scopeAncestorsOf(Builder $query, self $unit, bool $includeSelf = false): void
    {
        app(UnitHierarchyService::class)->applyAncestorsScope($query, $unit, $includeSelf);
    }
}
