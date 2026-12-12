<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * @property int $id
 * @property int|null $actor_user_id
 * @property string|null $actor_name
 * @property string|null $actor_email
 * @property string|null $tenant_id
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
 * @property-read User|null $actor
 * @property-read Tenant|null $tenant
 */
class CentralAuditTrail extends Model
{
    use CentralConnection;

    public const UPDATED_AT = null;

    public const ACTION_TENANT_CREATED = 'tenant.created';

    public const ACTION_TENANT_UPDATED = 'tenant.updated';

    public const ACTION_TENANT_STATUS_TOGGLED = 'tenant.status_toggled';

    public const ACTION_TENANT_USER_ATTACHED = 'tenant.user_attached';

    public const ACTION_TENANT_USER_DETACHED = 'tenant.user_detached';

    public const ACTION_TENANT_DELETED = 'tenant.deleted';

    public const ACTION_AI_QUOTA_UPDATED = 'ai_quota.updated';

    public const ACTION_CENTRAL_USER_CREATED = 'central_user.created';

    public const ACTION_CENTRAL_USER_UPDATED = 'central_user.updated';

    public const ACTION_CENTRAL_USER_DELETED = 'central_user.deleted';

    public const ACTION_CENTRAL_ROLE_CREATED = 'central_role.created';

    public const ACTION_CENTRAL_ROLE_UPDATED = 'central_role.updated';

    public const ACTION_CENTRAL_ROLE_DELETED = 'central_role.deleted';

    public const ACTION_QUEUE_RETRIED = 'queue.job_retried';

    public const ACTION_QUEUE_DELETED = 'queue.job_deleted';

    public const ACTION_IMPERSONATION_STARTED = 'tenant.impersonation_started';

    protected $table = 'sys_audit_trails';

    protected $fillable = [
        'actor_user_id',
        'actor_name',
        'actor_email',
        'tenant_id',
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
            throw new LogicException('Catatan audit sistem Central bersifat immutable dan tidak dapat diubah.');
        });

        static::deleting(static function (): bool {
            throw new LogicException('Catatan audit sistem Central bersifat immutable dan tidak dapat dihapus.');
        });
    }

    protected function casts(): array
    {
        return [
            'actor_user_id' => 'integer',
            'before_json' => 'array',
            'after_json' => 'array',
            'metadata_json' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
