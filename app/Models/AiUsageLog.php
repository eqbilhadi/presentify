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
 * @property int|null $user_id
 * @property string $feature
 * @property string $model
 * @property int $prompt_tokens
 * @property int $completion_tokens
 * @property int $latency_ms
 * @property string $status
 * @property string|null $error_message
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiUsageLog extends Model
{
    use CentralConnection;

    public const FEATURE_FRAUD_SCORING = 'fraud_scoring';

    public const FEATURE_OCR_DOCUMENT = 'ocr_document';

    public const FEATURE_COMMAND_BAR = 'command_bar';

    public const FEATURE_POLICY_DRAFT = 'policy_draft';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_QUOTA_EXCEEDED = 'quota_exceeded';

    protected $table = 'sys_ai_usage_logs';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'feature',
        'model',
        'prompt_tokens',
        'completion_tokens',
        'latency_ms',
        'status',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'latency_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function totalTokens(): int
    {
        return $this->prompt_tokens + $this->completion_tokens;
    }
}
