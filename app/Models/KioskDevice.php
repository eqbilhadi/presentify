<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $name
 * @property int|null $unit_id
 * @property string|null $token_hash
 * @property string $totp_secret
 * @property int $rotation_seconds
 * @property bool $is_active
 * @property CarbonImmutable|null $paired_at
 * @property CarbonImmutable|null $last_heartbeat_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Unit|null $unit
 * @property-read Collection<int, KioskPairingCode> $pairingCodes
 */
class KioskDevice extends Model
{
    use HasUlids;

    public const DEFAULT_ROTATION_SECONDS = 20;

    public const MIN_ROTATION_SECONDS = 15;

    public const MAX_ROTATION_SECONDS = 30;

    /** @var array<int, string> */
    public const ALLOWED_SCOPES = [
        'kiosk.qr.display',
        'kiosk.scan',
    ];

    protected $table = 'kiosk_devices';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'name',
        'unit_id',
        'token_hash',
        'totp_secret',
        'rotation_seconds',
        'is_active',
        'paired_at',
        'last_heartbeat_at',
    ];

    protected $hidden = [
        'token_hash',
        'totp_secret',
    ];

    protected function casts(): array
    {
        return [
            'unit_id' => 'integer',
            'rotation_seconds' => 'integer',
            'is_active' => 'boolean',
            'paired_at' => 'immutable_datetime',
            'last_heartbeat_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /**
     * @return HasMany<KioskPairingCode, $this>
     */
    public function pairingCodes(): HasMany
    {
        return $this->hasMany(KioskPairingCode::class, 'kiosk_device_id');
    }

    public function isPaired(): bool
    {
        return $this->token_hash !== null && $this->paired_at !== null;
    }
}
