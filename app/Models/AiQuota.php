<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $period_month
 * @property int $monthly_token_limit
 * @property int $tokens_used
 * @property bool $is_enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiQuota extends Model
{
    use CentralConnection;

    protected $table = 'sys_ai_quotas';

    protected $fillable = [
        'tenant_id',
        'period_month',
        'monthly_token_limit',
        'tokens_used',
        'is_enabled',
    ];

    protected function casts(): array
    {
        return [
            'monthly_token_limit' => 'integer',
            'tokens_used' => 'integer',
            'is_enabled' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function remainingTokens(): int
    {
        return max(0, $this->monthly_token_limit - $this->tokens_used);
    }

    public function hasAvailableQuota(int $requiredTokens = 1): bool
    {
        if (! $this->is_enabled) {
            return false;
        }

        if ($this->monthly_token_limit === 0) {
            return false;
        }

        return ($this->tokens_used + $requiredTokens) <= $this->monthly_token_limit;
    }
}
