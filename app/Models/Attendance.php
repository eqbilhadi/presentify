<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string|null $client_uuid
 * @property int $member_id
 * @property int|null $unit_id
 * @property int|null $policy_id
 * @property Carbon $attendance_date
 * @property string $work_pattern fixed | shift | flexi
 * @property string|null $shift_code
 * @property Carbon|null $check_in_at
 * @property Carbon|null $check_out_at
 * @property string|null $check_in_method
 * @property string|null $check_out_method
 * @property string|null $check_in_photo_path
 * @property string|null $check_out_photo_path
 * @property string $status present | late | early_leave | absent | leave | holiday
 * @property int $late_minutes
 * @property int $early_leave_minutes
 * @property int $worked_minutes
 * @property array<string, mixed>|null $geo_data
 * @property string|null $device_fingerprint
 * @property array<string, mixed>|null $liveness_meta
 * @property array<string, mixed>|null $integrity_flags
 * @property float|null $fraud_score
 * @property bool $is_offline_sync
 * @property Carbon|null $client_recorded_at
 * @property string|null $offline_payload_signature
 * @property string|null $notes
 * @property-read Member $member
 * @property-read Unit|null $unit
 * @property-read AttendancePolicy|null $policy
 */
class Attendance extends Model
{
    use Auditable;

    public const STATUS_PRESENT = 'present';

    public const STATUS_LATE = 'late';

    public const STATUS_EARLY_LEAVE = 'early_leave';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_LEAVE = 'leave';

    public const STATUS_HOLIDAY = 'holiday';

    /** @var array<int, string> */
    public const STATUSES = [
        self::STATUS_PRESENT,
        self::STATUS_LATE,
        self::STATUS_EARLY_LEAVE,
        self::STATUS_ABSENT,
        self::STATUS_LEAVE,
        self::STATUS_HOLIDAY,
    ];

    protected $table = 'att_attendances';

    protected $fillable = [
        'client_uuid',
        'member_id',
        'unit_id',
        'policy_id',
        'attendance_date',
        'work_pattern',
        'shift_code',
        'check_in_at',
        'check_out_at',
        'check_in_method',
        'check_out_method',
        'check_in_photo_path',
        'check_out_photo_path',
        'status',
        'late_minutes',
        'early_leave_minutes',
        'worked_minutes',
        'geo_data',
        'device_fingerprint',
        'liveness_meta',
        'integrity_flags',
        'fraud_score',
        'is_offline_sync',
        'client_recorded_at',
        'offline_payload_signature',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'unit_id' => 'integer',
            'policy_id' => 'integer',
            'attendance_date' => 'date',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'late_minutes' => 'integer',
            'early_leave_minutes' => 'integer',
            'worked_minutes' => 'integer',
            'geo_data' => 'array',
            'liveness_meta' => 'array',
            'integrity_flags' => 'array',
            'fraud_score' => 'float',
            'is_offline_sync' => 'boolean',
            'client_recorded_at' => 'datetime',
        ];
    }

    public function auditLabel(): string
    {
        $date = $this->attendance_date->toDateString();

        return "{$date} (Member #{$this->member_id})";
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @return BelongsTo<AttendancePolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(AttendancePolicy::class, 'policy_id');
    }

    /** @return HasMany<LocationAnomaly, $this> */
    public function locationAnomalies(): HasMany
    {
        return $this->hasMany(LocationAnomaly::class, 'attendance_id');
    }

    /** @return HasOne<AttendanceFraudAssessment, $this> */
    public function fraudAssessment(): HasOne
    {
        return $this->hasOne(AttendanceFraudAssessment::class, 'attendance_id');
    }

    /** @param Builder<Attendance> $query */
    public function scopeBetweenDates(Builder $query, ?string $from, ?string $to): void
    {
        if ($from !== null && $from !== '') {
            $query->whereDate('attendance_date', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->whereDate('attendance_date', '<=', $to);
        }
    }
}
