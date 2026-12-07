<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $code_hash
 * @property string $kiosk_device_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property int|null $created_by_member_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read KioskDevice $kioskDevice
 * @property-read Member|null $createdByMember
 */
class KioskPairingCode extends Model
{
    protected $table = 'kiosk_pairing_codes';

    protected $fillable = [
        'code_hash',
        'kiosk_device_id',
        'expires_at',
        'used_at',
        'created_by_member_id',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'created_by_member_id' => 'integer',
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<KioskDevice, $this>
     */
    public function kioskDevice(): BelongsTo
    {
        return $this->belongsTo(KioskDevice::class, 'kiosk_device_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function createdByMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by_member_id');
    }

    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }

    public function isExpired(?CarbonInterface $now = null): bool
    {
        $reference = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        return $this->expires_at->lessThanOrEqualTo($reference);
    }
}
