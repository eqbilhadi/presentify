<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $member_id
 * @property string $fingerprint_hash
 * @property string|null $device_label
 * @property string|null $user_agent
 * @property Carbon $bound_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by_member_id
 * @property string|null $revoke_reason
 * @property-read Member $member
 * @property-read Member|null $revokedByMember
 */
class MemberDevice extends Model
{
    protected $table = 'org_member_devices';

    protected $fillable = [
        'member_id',
        'fingerprint_hash',
        'device_label',
        'user_agent',
        'bound_at',
        'last_seen_at',
        'revoked_at',
        'revoked_by_member_id',
        'revoke_reason',
    ];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'bound_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
            'revoked_by_member_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function revokedByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'revoked_by_member_id');
    }

    /** @param Builder<MemberDevice> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }
}
