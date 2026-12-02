<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $global_user_id References central DB users.id
 * @property string|null $nip
 * @property string|null $device_fingerprint
 * @property string $name
 * @property string|null $position
 * @property int|null $unit_id
 * @property string $status active | inactive | suspended
 * @property bool $is_active
 * @property array<string, mixed>|null $meta
 * @property-read Unit|null $unit
 */
class Member extends Model
{
    use Auditable;
    use SoftDeletes;

    protected $table = 'org_members';

    protected $fillable = [
        'global_user_id',
        'nip',
        'device_fingerprint',
        'name',
        'position',
        'unit_id',
        'status',
        'is_active',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'global_user_id' => 'integer',
            'unit_id' => 'integer',
            'is_active' => 'boolean',
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @return HasMany<MemberDevice, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(MemberDevice::class, 'member_id');
    }

    /** @return HasOne<MemberDevice, $this> */
    public function activeDevice(): HasOne
    {
        return $this->hasOne(MemberDevice::class, 'member_id')
            ->whereNull('revoked_at')
            ->latestOfMany('id');
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Role::class,
            'rbac_model_has_roles',
            'model_id',
            'role_id',
        )->wherePivot('model_type', self::class);
    }

    /** @param Builder<Member> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true)->where('status', 'active');
    }

    public static function findActiveForUser(User|int $user): ?self
    {
        $userId = $user instanceof User ? $user->id : $user;

        return self::query()
            ->where('global_user_id', $userId)
            ->active()
            ->first();
    }
}
