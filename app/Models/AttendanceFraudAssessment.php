<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $attendance_id
 * @property int $member_id
 * @property float $risk_score
 * @property string $risk_level low | medium | high | critical
 * @property array<string, mixed>|null $signals_json
 * @property string|null $model_name
 * @property Carbon|null $analyzed_at
 * @property string $review_status pending | confirmed_fraud | false_positive
 * @property int|null $reviewed_by_member_id
 * @property Carbon|null $reviewed_at
 * @property string|null $review_notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Attendance $attendance
 * @property-read Member $member
 * @property-read Member|null $reviewedByMember
 */
class AttendanceFraudAssessment extends Model
{
    public const RISK_LOW = 'low';

    public const RISK_MEDIUM = 'medium';

    public const RISK_HIGH = 'high';

    public const RISK_CRITICAL = 'critical';

    public const REVIEW_PENDING = 'pending';

    public const REVIEW_CONFIRMED_FRAUD = 'confirmed_fraud';

    public const REVIEW_FALSE_POSITIVE = 'false_positive';

    /** @var array<int, string> */
    public const RISK_LEVELS = [
        self::RISK_LOW,
        self::RISK_MEDIUM,
        self::RISK_HIGH,
        self::RISK_CRITICAL,
    ];

    /** @var array<int, string> */
    public const REVIEW_STATUSES = [
        self::REVIEW_PENDING,
        self::REVIEW_CONFIRMED_FRAUD,
        self::REVIEW_FALSE_POSITIVE,
    ];

    protected $table = 'att_fraud_assessments';

    protected $fillable = [
        'attendance_id',
        'member_id',
        'risk_score',
        'risk_level',
        'signals_json',
        'model_name',
        'analyzed_at',
        'review_status',
        'reviewed_by_member_id',
        'reviewed_at',
        'review_notes',
    ];

    protected function casts(): array
    {
        return [
            'attendance_id' => 'integer',
            'member_id' => 'integer',
            'risk_score' => 'float',
            'signals_json' => 'array',
            'analyzed_at' => 'datetime',
            'reviewed_by_member_id' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public static function resolveRiskLevel(float $score): string
    {
        if ($score >= 80.0) {
            return self::RISK_CRITICAL;
        }

        if ($score >= 55.0) {
            return self::RISK_HIGH;
        }

        if ($score >= 25.0) {
            return self::RISK_MEDIUM;
        }

        return self::RISK_LOW;
    }

    /** @return BelongsTo<Attendance, $this> */
    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class, 'attendance_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function reviewedByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'reviewed_by_member_id');
    }
}
