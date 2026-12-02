<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $member_id
 * @property int|null $attendance_id
 * @property string $anomaly_type outside_geofence | invalid_ip | impossible_travel | mock_location
 * @property float|null $distance_meters
 * @property float|null $speed_kmh
 * @property array<string, mixed>|null $meta_json
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by_member_id
 * @property-read Member $member
 * @property-read Attendance|null $attendance
 * @property-read Member|null $resolvedByMember
 */
class LocationAnomaly extends Model
{
    public const TYPE_OUTSIDE_GEOFENCE = 'outside_geofence';

    public const TYPE_INVALID_IP = 'invalid_ip';

    public const TYPE_IMPOSSIBLE_TRAVEL = 'impossible_travel';

    public const TYPE_MOCK_LOCATION = 'mock_location';

    /** @var array<int, string> */
    public const TYPES = [
        self::TYPE_OUTSIDE_GEOFENCE,
        self::TYPE_INVALID_IP,
        self::TYPE_IMPOSSIBLE_TRAVEL,
        self::TYPE_MOCK_LOCATION,
    ];

    protected $table = 'att_location_anomalies';

    protected $fillable = [
        'member_id',
        'attendance_id',
        'anomaly_type',
        'distance_meters',
        'speed_kmh',
        'meta_json',
        'resolved_at',
        'resolved_by_member_id',
    ];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'attendance_id' => 'integer',
            'distance_meters' => 'float',
            'speed_kmh' => 'float',
            'meta_json' => 'array',
            'resolved_at' => 'datetime',
            'resolved_by_member_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<Attendance, $this> */
    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class, 'attendance_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function resolvedByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'resolved_by_member_id');
    }
}
