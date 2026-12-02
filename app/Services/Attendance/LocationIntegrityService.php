<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\LocationAnomaly;
use App\Models\Member;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class LocationIntegrityService
{
    public const MAX_PLAUSIBLE_SPEED_KMH = 900.0;

    public const MIN_IMPOSSIBLE_TRAVEL_DISTANCE_METERS = 2000.0;

    public const BYPASS_GEOFENCE_PERMISSION = 'attendance.bypass_geofence';

    public function __construct(
        private readonly PolicyEvaluatorService $policyEvaluatorService,
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * Evaluates location, office IP, mock-GPS hint, and impossible travel constraints.
     * Persists unresolved anomalies and throws ValidationException on violations unless bypassed.
     *
     * @return array{
     *     distance_meters: float|null,
     *     geofence_bypassed: bool,
     *     anomalies: array<int, string>,
     *     bypass_meta: array<string, mixed>|null,
     * }
     *
     * @throws ValidationException
     */
    public function validateAndEnforce(
        Member $member,
        AttendancePolicy $policy,
        string $method,
        CarbonInterface $at,
        ?string $ipAddress = null,
        ?float $latitude = null,
        ?float $longitude = null,
        bool $isMockLocation = false,
        ?User $actorUser = null,
        ?Attendance $existingAttendance = null,
        string $action = 'check_in',
    ): array {
        if (! $this->policyEvaluatorService->isMethodAllowed($policy, $method)) {
            throw ValidationException::withMessages([
                'method' => "Metode presensi \"{$method}\" tidak diizinkan pada kebijakan \"{$policy->name}\".",
            ]);
        }

        if ($isMockLocation) {
            $this->logRejectedAnomaly(
                member: $member,
                attendance: $existingAttendance,
                type: LocationAnomaly::TYPE_MOCK_LOCATION,
                distanceMeters: null,
                speedKmh: null,
                meta: [
                    'action' => $action,
                    'method' => $method,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'ip_address' => $ipAddress,
                ],
            );

            throw ValidationException::withMessages([
                'latitude' => 'Lokasi tiruan (mock location) terdeteksi pada perangkat Anda. Nonaktifkan aplikasi GPS palsu sebelum presensi.',
            ]);
        }

        if ($method === AttendancePolicy::METHOD_WIFI_IP) {
            $this->enforceOfficeIp(
                member: $member,
                policy: $policy,
                ipAddress: $ipAddress,
                action: $action,
                existingAttendance: $existingAttendance,
            );
        }

        if ($latitude !== null && $longitude !== null) {
            $this->enforceImpossibleTravel(
                member: $member,
                latitude: $latitude,
                longitude: $longitude,
                at: $at,
                action: $action,
                method: $method,
                existingAttendance: $existingAttendance,
            );
        }

        $geofence = is_array($policy->rules_json['geofence'] ?? null)
            ? $policy->rules_json['geofence']
            : [];
        $geofenceEnabled = (bool) ($geofence['enabled'] ?? false);

        if ($method !== AttendancePolicy::METHOD_GPS_SELFIE || ! $geofenceEnabled) {
            return [
                'distance_meters' => null,
                'geofence_bypassed' => false,
                'anomalies' => [],
                'bypass_meta' => null,
            ];
        }

        $geoResult = $this->policyEvaluatorService->evaluateGeofence($policy, $latitude, $longitude);
        $distanceMeters = $geoResult['distance_meters'];

        if ($geoResult['within']) {
            return [
                'distance_meters' => $distanceMeters,
                'geofence_bypassed' => false,
                'anomalies' => [],
                'bypass_meta' => null,
            ];
        }

        if ($this->canBypassGeofence($member, $actorUser)) {
            return [
                'distance_meters' => $distanceMeters,
                'geofence_bypassed' => true,
                'anomalies' => ['geofence_bypass'],
                'bypass_meta' => [
                    'action' => $action,
                    'method' => $method,
                    'distance_meters' => $distanceMeters,
                    'radius_meters' => $geoResult['radius_meters'],
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'ip_address' => $ipAddress,
                    'permission' => self::BYPASS_GEOFENCE_PERMISSION,
                ],
            ];
        }

        $this->logRejectedAnomaly(
            member: $member,
            attendance: $existingAttendance,
            type: LocationAnomaly::TYPE_OUTSIDE_GEOFENCE,
            distanceMeters: $distanceMeters,
            speedKmh: null,
            meta: [
                'action' => $action,
                'method' => $method,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'radius_meters' => $geoResult['radius_meters'],
                'ip_address' => $ipAddress,
            ],
        );

        $message = $distanceMeters === null
            ? 'Koordinat lokasi GPS wajib tersedia saat geofence aktif.'
            : sprintf(
                'Lokasi berada di luar radius geofence (jarak %.0f m, batas %d m).',
                $distanceMeters,
                (int) $geoResult['radius_meters'],
            );

        throw ValidationException::withMessages([
            'method' => $message,
        ]);
    }

    /**
     * Evaluates impossible travel against the member's latest recorded coordinate point before `$at`.
     *
     * @return array{
     *     impossible: bool,
     *     distance_meters: float|null,
     *     speed_kmh: float|null,
     *     elapsed_seconds: int|null,
     *     previous_at: string|null,
     *     previous_attendance_id: int|null,
     * }
     */
    public function detectImpossibleTravel(
        Member $member,
        float $latitude,
        float $longitude,
        CarbonInterface $at,
    ): array {
        $previousPoint = $this->findLatestCoordinatePointBefore($member, $at);

        if ($previousPoint === null) {
            return [
                'impossible' => false,
                'distance_meters' => null,
                'speed_kmh' => null,
                'elapsed_seconds' => null,
                'previous_at' => null,
                'previous_attendance_id' => null,
            ];
        }

        $distanceMeters = round(
            $this->policyEvaluatorService->haversineDistanceMeters(
                $previousPoint['latitude'],
                $previousPoint['longitude'],
                $latitude,
                $longitude,
            ),
            2,
        );

        $referenceAt = CarbonImmutable::instance($at);
        $elapsedSeconds = max(1, (int) $previousPoint['recorded_at']->diffInSeconds($referenceAt));
        $speedKmh = round(($distanceMeters / 1000.0) / ($elapsedSeconds / 3600.0), 2);

        $isImpossible = $distanceMeters >= self::MIN_IMPOSSIBLE_TRAVEL_DISTANCE_METERS
            && $speedKmh > self::MAX_PLAUSIBLE_SPEED_KMH;

        return [
            'impossible' => $isImpossible,
            'distance_meters' => $distanceMeters,
            'speed_kmh' => $speedKmh,
            'elapsed_seconds' => $elapsedSeconds,
            'previous_at' => $previousPoint['recorded_at']->toIso8601String(),
            'previous_attendance_id' => $previousPoint['attendance_id'],
        ];
    }

    /**
     * Records a resolved anomaly and audit trail when `attendance.bypass_geofence` is exercised.
     *
     * @param  array<string, mixed>  $bypassMeta
     */
    public function recordAuditedBypass(
        Attendance $attendance,
        Member $member,
        array $bypassMeta,
        ?User $actorUser = null,
    ): LocationAnomaly {
        $distanceMeters = is_numeric($bypassMeta['distance_meters'] ?? null)
            ? (float) $bypassMeta['distance_meters']
            : null;

        /** @var LocationAnomaly $anomaly */
        $anomaly = LocationAnomaly::query()->create([
            'member_id' => $member->id,
            'attendance_id' => $attendance->id,
            'anomaly_type' => LocationAnomaly::TYPE_OUTSIDE_GEOFENCE,
            'distance_meters' => $distanceMeters,
            'speed_kmh' => null,
            'meta_json' => array_merge($bypassMeta, ['bypassed' => true]),
            'resolved_at' => now(),
            'resolved_by_member_id' => $member->id,
        ]);

        $distanceLabel = $distanceMeters !== null
            ? sprintf('jarak %.0f m', $distanceMeters)
            : 'tanpa koordinat GPS';

        $this->auditTrailService->record(
            action: AuditTrail::ACTION_CREATED,
            auditableType: LocationAnomaly::class,
            auditableId: $anomaly->id,
            auditableLabel: "Bypass Geofence ({$attendance->auditLabel()})",
            summary: "Pengecualian geofence ({$distanceLabel}) digunakan oleh {$member->name} pada {$bypassMeta['action']}.",
            after: [
                'attendance_id' => $attendance->id,
                'anomaly_type' => $anomaly->anomaly_type,
                'distance_meters' => $anomaly->distance_meters,
                'bypassed' => true,
            ],
            metadata: [
                'event' => 'geofence_bypass',
                'permission' => self::BYPASS_GEOFENCE_PERMISSION,
                'attendance_id' => $attendance->id,
                'action' => $bypassMeta['action'] ?? null,
                'radius_meters' => $bypassMeta['radius_meters'] ?? null,
            ],
            actorUser: $actorUser,
            actorMember: $member,
        );

        return $anomaly;
    }

    public function canBypassGeofence(Member $member, ?User $actorUser = null): bool
    {
        $user = $actorUser;

        if (! $user instanceof User && $member->global_user_id > 0) {
            $user = User::query()->find($member->global_user_id);
        }

        if (! $user instanceof User) {
            return false;
        }

        return $user->can(self::BYPASS_GEOFENCE_PERMISSION);
    }

    private function enforceOfficeIp(
        Member $member,
        AttendancePolicy $policy,
        ?string $ipAddress,
        string $action,
        ?Attendance $existingAttendance,
    ): void {
        if ($ipAddress === null || trim($ipAddress) === '') {
            $this->logRejectedAnomaly(
                member: $member,
                attendance: $existingAttendance,
                type: LocationAnomaly::TYPE_INVALID_IP,
                distanceMeters: null,
                speedKmh: null,
                meta: [
                    'action' => $action,
                    'method' => AttendancePolicy::METHOD_WIFI_IP,
                    'ip_address' => $ipAddress,
                    'reason' => 'missing_ip',
                ],
            );

            throw ValidationException::withMessages([
                'method' => 'Alamat IP perangkat tidak terdeteksi untuk presensi WiFi/IP kantor.',
            ]);
        }

        if (! $this->policyEvaluatorService->isIpAllowed($policy, $ipAddress)) {
            $this->logRejectedAnomaly(
                member: $member,
                attendance: $existingAttendance,
                type: LocationAnomaly::TYPE_INVALID_IP,
                distanceMeters: null,
                speedKmh: null,
                meta: [
                    'action' => $action,
                    'method' => AttendancePolicy::METHOD_WIFI_IP,
                    'ip_address' => $ipAddress,
                    'allowed_ips' => $policy->rules_json['allowed_ips'] ?? [],
                ],
            );

            throw ValidationException::withMessages([
                'method' => "Alamat IP {$ipAddress} berada di luar daftar jaringan kantor yang diizinkan.",
            ]);
        }
    }

    private function enforceImpossibleTravel(
        Member $member,
        float $latitude,
        float $longitude,
        CarbonInterface $at,
        string $action,
        string $method,
        ?Attendance $existingAttendance,
    ): void {
        $travelCheck = $this->detectImpossibleTravel($member, $latitude, $longitude, $at);

        if (! $travelCheck['impossible']) {
            return;
        }

        $distanceMeters = (float) $travelCheck['distance_meters'];
        $speedKmh = (float) $travelCheck['speed_kmh'];

        $this->logRejectedAnomaly(
            member: $member,
            attendance: $existingAttendance,
            type: LocationAnomaly::TYPE_IMPOSSIBLE_TRAVEL,
            distanceMeters: $distanceMeters,
            speedKmh: $speedKmh,
            meta: [
                'action' => $action,
                'method' => $method,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'elapsed_seconds' => $travelCheck['elapsed_seconds'],
                'previous_at' => $travelCheck['previous_at'],
                'previous_attendance_id' => $travelCheck['previous_attendance_id'],
            ],
        );

        throw ValidationException::withMessages([
            'latitude' => sprintf(
                'Anomali perpindahan lokasi tidak wajar terdeteksi (%.1f km dalam %d detik, ~%.0f km/jam).',
                $distanceMeters / 1000.0,
                (int) $travelCheck['elapsed_seconds'],
                $speedKmh,
            ),
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function logRejectedAnomaly(
        Member $member,
        ?Attendance $attendance,
        string $type,
        ?float $distanceMeters,
        ?float $speedKmh,
        array $meta,
    ): void {
        if (! tenancy()->initialized) {
            return;
        }

        LocationAnomaly::query()->create([
            'member_id' => $member->id,
            'attendance_id' => $attendance?->id,
            'anomaly_type' => $type,
            'distance_meters' => $distanceMeters,
            'speed_kmh' => $speedKmh,
            'meta_json' => $meta,
        ]);
    }

    /**
     * @return array{
     *     attendance_id: int,
     *     latitude: float,
     *     longitude: float,
     *     recorded_at: CarbonImmutable,
     * }|null
     */
    private function findLatestCoordinatePointBefore(Member $member, CarbonInterface $at): ?array
    {
        $referenceAt = CarbonImmutable::instance($at);

        $records = Attendance::query()
            ->where('member_id', $member->id)
            ->whereNotNull('geo_data')
            ->orderByDesc('check_in_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['id', 'check_in_at', 'check_out_at', 'geo_data']);

        $best = null;

        foreach ($records as $record) {
            $geo = $record->geo_data;
            if (! is_array($geo)) {
                continue;
            }

            $candidates = [
                ['point' => $geo['check_out'] ?? null, 'timestamp' => $record->check_out_at],
                ['point' => $geo['check_in'] ?? null, 'timestamp' => $record->check_in_at],
            ];

            foreach ($candidates as $candidate) {
                $point = $candidate['point'];
                $timestamp = $candidate['timestamp'];

                if (! is_array($point) || ! $timestamp instanceof CarbonInterface) {
                    continue;
                }

                $lat = is_numeric($point['latitude'] ?? null) ? (float) $point['latitude'] : null;
                $lng = is_numeric($point['longitude'] ?? null) ? (float) $point['longitude'] : null;

                if ($lat === null || $lng === null) {
                    continue;
                }

                $recordedAt = CarbonImmutable::instance($timestamp);
                if ($recordedAt->greaterThanOrEqualTo($referenceAt)) {
                    continue;
                }

                if ($best === null || $recordedAt->greaterThan($best['recorded_at'])) {
                    $best = [
                        'attendance_id' => $record->id,
                        'latitude' => $lat,
                        'longitude' => $lng,
                        'recorded_at' => $recordedAt,
                    ];
                }
            }
        }

        return $best;
    }
}
