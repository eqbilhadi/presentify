<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * @property int $id
 * @property string $token_hash
 * @property int $user_id
 * @property string $target_tenant_id
 * @property int|null $impersonated_by_user_id
 * @property string|null $impersonation_reason
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property-read User|null $user
 * @property-read User|null $impersonator
 * @property-read Tenant|null $targetTenant
 */
class SsoToken extends Model
{
    use CentralConnection;

    protected $table = 'auth_sso_tokens';

    protected $fillable = [
        'token_hash',
        'user_id',
        'target_tenant_id',
        'impersonated_by_user_id',
        'impersonation_reason',
        'expires_at',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'impersonated_by_user_id' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    // Single-use: valid only before expiry and before it has been consumed
    public function isValid(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function impersonator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impersonated_by_user_id');
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function targetTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'target_tenant_id');
    }
}
