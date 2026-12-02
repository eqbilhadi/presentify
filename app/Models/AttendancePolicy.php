<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $name
 * @property string|null $code
 * @property string|null $description
 * @property int|null $unit_id
 * @property string|null $target_position
 * @property string $work_pattern fixed | shift | flexi
 * @property array<string, mixed> $rules_json
 * @property array<int, array<string, mixed>>|null $custom_fields_schema
 * @property int $priority
 * @property bool $is_default
 * @property bool $is_active
 * @property-read Unit|null $unit
 */
class AttendancePolicy extends Model
{
    use Auditable;

    public const PATTERN_FIXED = 'fixed';

    public const PATTERN_SHIFT = 'shift';

    public const PATTERN_FLEXI = 'flexi';

    public const METHOD_GPS_SELFIE = 'gps_selfie';

    public const METHOD_WIFI_IP = 'wifi_ip';

    public const METHOD_QR_KIOSK = 'qr_kiosk';

    public const METHOD_BROWSER_REMOTE = 'browser_remote';

    /** @var array<int, string> */
    public const PATTERNS = [
        self::PATTERN_FIXED,
        self::PATTERN_SHIFT,
        self::PATTERN_FLEXI,
    ];

    /** @var array<int, string> */
    public const METHODS = [
        self::METHOD_GPS_SELFIE,
        self::METHOD_WIFI_IP,
        self::METHOD_QR_KIOSK,
        self::METHOD_BROWSER_REMOTE,
    ];

    public const DEFAULT_TIMEZONE = 'Asia/Jakarta';

    /** @var array<string, string> */
    public const TIMEZONE_OPTIONS = [
        'Asia/Jakarta' => 'WIB (Asia/Jakarta, UTC+7)',
        'Asia/Makassar' => 'WITA (Asia/Makassar, UTC+8)',
        'Asia/Jayapura' => 'WIT (Asia/Jayapura, UTC+9)',
    ];

    protected $table = 'att_policies';

    protected $fillable = [
        'name',
        'code',
        'description',
        'unit_id',
        'target_position',
        'work_pattern',
        'rules_json',
        'custom_fields_schema',
        'priority',
        'is_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'unit_id' => 'integer',
            'rules_json' => 'array',
            'custom_fields_schema' => 'array',
            'priority' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @param Builder<AttendancePolicy> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<AttendancePolicy> $query */
    public function scopeDefault(Builder $query): void
    {
        $query->where('is_default', true);
    }

    /** @return array<int, string> */
    public function allowedMethods(): array
    {
        $raw = $this->rules_json['allowed_methods'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            $raw,
            static fn (mixed $item): bool => is_string($item) && in_array($item, self::METHODS, true),
        ));
    }

    public static function resolveTimezone(mixed $raw = null): string
    {
        if (is_string($raw) && $raw !== '' && in_array($raw, timezone_identifiers_list(), true)) {
            return $raw;
        }

        if (function_exists('app') && app()->bound('config')) {
            $fallback = config('app.timezone', self::DEFAULT_TIMEZONE);

            if (is_string($fallback) && $fallback !== '') {
                return $fallback;
            }
        }

        $runtimeTimezone = date_default_timezone_get();

        return $runtimeTimezone !== '' ? $runtimeTimezone : self::DEFAULT_TIMEZONE;
    }

    public function timezone(): string
    {
        return self::resolveTimezone($this->rules_json['timezone'] ?? null);
    }
}
