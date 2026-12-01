<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int|null $actor_user_id
 * @property int|null $actor_member_id
 * @property string|null $actor_name
 * @property string $action
 * @property string $auditable_type
 * @property string|null $auditable_id
 * @property string|null $auditable_label
 * @property string|null $summary
 * @property array<string, mixed>|null $before_json
 * @property array<string, mixed>|null $after_json
 * @property array<string, mixed>|null $metadata_json
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon $created_at
 * @property-read Member|null $actorMember
 */
class AuditTrail extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_CREATED = 'created';

    public const ACTION_UPDATED = 'updated';

    public const ACTION_DELETED = 'deleted';

    public const ACTION_RESTORED = 'restored';

    protected $table = 'log_audit_trails';

    protected $fillable = [
        'actor_user_id',
        'actor_member_id',
        'actor_name',
        'action',
        'auditable_type',
        'auditable_id',
        'auditable_label',
        'summary',
        'before_json',
        'after_json',
        'metadata_json',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): bool {
            throw new LogicException('Catatan audit bersifat immutable dan tidak dapat diubah.');
        });

        static::deleting(static function (): bool {
            throw new LogicException('Catatan audit bersifat immutable dan tidak dapat dihapus.');
        });
    }

    protected function casts(): array
    {
        return [
            'actor_user_id' => 'integer',
            'actor_member_id' => 'integer',
            'before_json' => 'array',
            'after_json' => 'array',
            'metadata_json' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function actorMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'actor_member_id');
    }
}
