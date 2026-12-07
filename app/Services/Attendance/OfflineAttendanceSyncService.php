<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\Attendance;
use App\Models\Member;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class OfflineAttendanceSyncService
{
    public const MAX_OFFLINE_AGE_HOURS = 72;

    public const MAX_FUTURE_CLOCK_SKEW_MINUTES = 5;

    private const MAX_PHOTO_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly AttendanceCheckInService $checkInService,
    ) {}

    /**
     * Issues a user- and tenant-bound HMAC-SHA256 signing token for offline queue payloads.
     *
     * @return array{
     *     secret: string,
     *     algorithm: string,
     *     tenant_id: string,
     *     member_id: int,
     *     max_age_hours: int,
     *     max_future_skew_minutes: int,
     *     issued_at: string,
     *     expires_at: string,
     * }
     */
    public function issueSigningToken(User $user, Member $member, ?CarbonInterface $at = null): array
    {
        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $tenantId = $this->resolveTenantId();
        $secret = $this->deriveSigningSecret($tenantId, $user->id, $member->id);

        return [
            'secret' => $secret,
            'algorithm' => 'HMAC-SHA256',
            'tenant_id' => $tenantId,
            'member_id' => $member->id,
            'max_age_hours' => self::MAX_OFFLINE_AGE_HOURS,
            'max_future_skew_minutes' => self::MAX_FUTURE_CLOCK_SKEW_MINUTES,
            'issued_at' => $now->toIso8601String(),
            'expires_at' => $now->addHours(self::MAX_OFFLINE_AGE_HOURS)->toIso8601String(),
        ];
    }

    public static function buildCanonicalPayload(
        string $clientUuid,
        int $memberId,
        string $action,
        string $clientRecordedAt,
        ?float $latitude,
        ?float $longitude,
        ?string $deviceFingerprint,
    ): string {
        $latString = $latitude !== null ? number_format($latitude, 6, '.', '') : '';
        $lngString = $longitude !== null ? number_format($longitude, 6, '.', '') : '';

        return implode('|', [
            strtolower(trim($clientUuid)),
            (string) $memberId,
            trim($action),
            trim($clientRecordedAt),
            $latString,
            $lngString,
            trim((string) ($deviceFingerprint ?? '')),
        ]);
    }

    public static function signPayload(
        string $secret,
        string $clientUuid,
        int $memberId,
        string $action,
        string $clientRecordedAt,
        ?float $latitude,
        ?float $longitude,
        ?string $deviceFingerprint,
    ): string {
        $canonical = self::buildCanonicalPayload(
            clientUuid: $clientUuid,
            memberId: $memberId,
            action: $action,
            clientRecordedAt: $clientRecordedAt,
            latitude: $latitude,
            longitude: $longitude,
            deviceFingerprint: $deviceFingerprint,
        );

        return hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * Synchronizes a batch of offline-queued check-in / check-out items idempotently.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{
     *     summary: array{total: int, synced: int, duplicate: int, rejected: int},
     *     results: array<int, array{
     *         client_uuid: string,
     *         action: string,
     *         status: string,
     *         attendance_id: int|null,
     *         message: string,
     *         errors: array<string, array<int, string>>|null,
     *     }>,
     * }
     */
    public function syncBatch(
        User $user,
        Member $member,
        array $items,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?CarbonInterface $now = null,
    ): array {
        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $tenantId = $this->resolveTenantId();
        $secret = $this->deriveSigningSecret($tenantId, $user->id, $member->id);

        usort($items, static function (array $a, array $b): int {
            $timeA = CarbonImmutable::parse((string) $a['client_recorded_at'])->getTimestamp();
            $timeB = CarbonImmutable::parse((string) $b['client_recorded_at'])->getTimestamp();

            return $timeA <=> $timeB;
        });

        $results = [];
        $syncedCount = 0;
        $duplicateCount = 0;
        $rejectedCount = 0;

        foreach ($items as $item) {
            $result = $this->processSingleItem(
                user: $user,
                member: $member,
                item: $item,
                secret: $secret,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
                referenceNow: $referenceNow,
            );

            $results[] = $result;

            match ($result['status']) {
                'synced' => $syncedCount++,
                'duplicate' => $duplicateCount++,
                default => $rejectedCount++,
            };
        }

        return [
            'summary' => [
                'total' => count($items),
                'synced' => $syncedCount,
                'duplicate' => $duplicateCount,
                'rejected' => $rejectedCount,
            ],
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{
     *     client_uuid: string,
     *     action: string,
     *     status: string,
     *     attendance_id: int|null,
     *     message: string,
     *     errors: array<string, array<int, string>>|null,
     * }
     */
    private function processSingleItem(
        User $user,
        Member $member,
        array $item,
        string $secret,
        ?string $ipAddress,
        ?string $userAgent,
        CarbonImmutable $referenceNow,
    ): array {
        $clientUuid = strtolower(trim((string) $item['client_uuid']));
        $action = (string) $item['action'];

        $duplicate = $this->findExistingByClientUuid($member, $clientUuid, $action);
        if ($duplicate instanceof Attendance) {
            return [
                'client_uuid' => $clientUuid,
                'action' => $action,
                'status' => 'duplicate',
                'attendance_id' => $duplicate->id,
                'message' => 'Item presensi sudah pernah disinkronkan sebelumnya.',
                'errors' => null,
            ];
        }

        $clientRecordedAtRaw = (string) $item['client_recorded_at'];
        $latitude = is_numeric($item['latitude'] ?? null) ? (float) $item['latitude'] : null;
        $longitude = is_numeric($item['longitude'] ?? null) ? (float) $item['longitude'] : null;
        $deviceFingerprint = is_string($item['device_fingerprint'] ?? null)
            ? $item['device_fingerprint']
            : null;
        $providedSignature = strtolower(trim((string) $item['signature']));

        $expectedSignature = self::signPayload(
            secret: $secret,
            clientUuid: $clientUuid,
            memberId: $member->id,
            action: $action,
            clientRecordedAt: $clientRecordedAtRaw,
            latitude: $latitude,
            longitude: $longitude,
            deviceFingerprint: $deviceFingerprint,
        );

        if (! hash_equals($expectedSignature, $providedSignature)) {
            return $this->rejectedResult(
                $clientUuid,
                $action,
                'Tanda tangan HMAC payload offline tidak valid atau data telah dimodifikasi.',
                ['signature' => ['Tanda tangan HMAC payload offline tidak valid atau data telah dimodifikasi.']],
            );
        }

        $recordedAt = CarbonImmutable::parse($clientRecordedAtRaw);

        if ($recordedAt->greaterThan($referenceNow->addMinutes(self::MAX_FUTURE_CLOCK_SKEW_MINUTES))) {
            $message = 'Waktu pencatatan perangkat melampaui batas toleransi jam ke depan (maksimal 5 menit).';

            return $this->rejectedResult(
                $clientUuid,
                $action,
                $message,
                ['client_recorded_at' => [$message]],
            );
        }

        if ($recordedAt->lessThan($referenceNow->subHours(self::MAX_OFFLINE_AGE_HOURS))) {
            $message = 'Payload presensi offline telah kedaluwarsa (melebihi batas 72 jam).';

            return $this->rejectedResult(
                $clientUuid,
                $action,
                $message,
                ['client_recorded_at' => [$message]],
            );
        }

        $tempPhotoPath = null;
        $uploadedPhoto = null;

        try {
            if (is_string($item['photo_base64'] ?? null) && trim($item['photo_base64']) !== '') {
                [$uploadedPhoto, $tempPhotoPath] = $this->decodeBase64Photo($item['photo_base64'], $clientUuid);
            }

            $payload = [
                'client_uuid' => $clientUuid,
                'method' => $item['method'],
                'shift_code' => $item['shift_code'] ?? null,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'accuracy_meters' => $item['accuracy_meters'] ?? null,
                'device_fingerprint' => $deviceFingerprint,
                'device_label' => $item['device_label'] ?? null,
                'is_mock_location' => $item['is_mock_location'] ?? false,
                'liveness_meta' => $item['liveness_meta'] ?? null,
                'client_recorded_at' => $clientRecordedAtRaw,
                'notes' => $item['notes'] ?? null,
            ];

            $attendance = $action === 'check_out'
                ? $this->checkInService->checkOut(
                    member: $member,
                    payload: $payload,
                    photo: $uploadedPhoto,
                    ipAddress: $ipAddress,
                    at: $recordedAt,
                    actorUser: $user,
                    userAgent: $userAgent,
                    isOfflineSync: true,
                    offlinePayloadSignature: $providedSignature,
                )
                : $this->checkInService->checkIn(
                    member: $member,
                    payload: $payload,
                    photo: $uploadedPhoto,
                    ipAddress: $ipAddress,
                    at: $recordedAt,
                    actorUser: $user,
                    userAgent: $userAgent,
                    isOfflineSync: true,
                    offlinePayloadSignature: $providedSignature,
                );

            return [
                'client_uuid' => $clientUuid,
                'action' => $action,
                'status' => 'synced',
                'attendance_id' => $attendance->id,
                'message' => $action === 'check_out'
                    ? 'Check-out offline berhasil disinkronkan.'
                    : 'Check-in offline berhasil disinkronkan.',
                'errors' => null,
            ];
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $firstMessage = 'Item presensi offline ditolak oleh aturan integritas.';
            foreach ($errors as $messages) {
                if (is_array($messages) && isset($messages[0]) && is_string($messages[0])) {
                    $firstMessage = $messages[0];
                    break;
                }
            }

            return $this->rejectedResult($clientUuid, $action, $firstMessage, $errors);
        } finally {
            if ($tempPhotoPath !== null && is_file($tempPhotoPath)) {
                @unlink($tempPhotoPath);
            }
        }
    }

    private function findExistingByClientUuid(Member $member, string $clientUuid, string $action): ?Attendance
    {
        $byCheckIn = Attendance::query()
            ->where('client_uuid', $clientUuid)
            ->first();

        if ($byCheckIn instanceof Attendance) {
            return $byCheckIn;
        }

        if ($action === 'check_out') {
            $recentRecords = Attendance::query()
                ->where('member_id', $member->id)
                ->whereNotNull('integrity_flags')
                ->orderByDesc('id')
                ->limit(15)
                ->get(['id', 'integrity_flags']);

            foreach ($recentRecords as $record) {
                $checkOutUuid = $record->integrity_flags['offline_sync']['check_out_client_uuid'] ?? null;
                if (is_string($checkOutUuid) && strtolower($checkOutUuid) === $clientUuid) {
                    return $record;
                }
            }
        }

        return null;
    }

    /**
     * @return array{0: UploadedFile, 1: string}
     *
     * @throws ValidationException
     */
    private function decodeBase64Photo(string $rawBase64, string $clientUuid): array
    {
        $mimeType = 'image/jpeg';
        $extension = 'jpg';
        $payload = trim($rawBase64);

        if (preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,(.+)$/i', $payload, $matches) === 1) {
            $mimeType = strtolower($matches[1]) === 'image/jpg' ? 'image/jpeg' : strtolower($matches[1]);
            $extension = match ($mimeType) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => 'jpg',
            };
            $payload = $matches[2];
        }

        $binary = base64_decode($payload, true);
        if ($binary === false || $binary === '') {
            throw ValidationException::withMessages([
                'photo_base64' => 'Format foto swafoto offline tidak valid.',
            ]);
        }

        if (strlen($binary) > self::MAX_PHOTO_BYTES) {
            throw ValidationException::withMessages([
                'photo_base64' => 'Ukuran swafoto offline melebihi batas 2 MB.',
            ]);
        }

        $tempPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'presentify-offline-'.$clientUuid.'.'.$extension;
        if (file_put_contents($tempPath, $binary) === false) {
            throw ValidationException::withMessages([
                'photo_base64' => 'Gagal memproses berkas swafoto offline sementara.',
            ]);
        }

        $uploadedFile = new UploadedFile(
            path: $tempPath,
            originalName: "offline-{$clientUuid}.{$extension}",
            mimeType: $mimeType,
            test: true,
        );

        return [$uploadedFile, $tempPath];
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array{
     *     client_uuid: string,
     *     action: string,
     *     status: string,
     *     attendance_id: null,
     *     message: string,
     *     errors: array<string, array<int, string>>,
     * }
     */
    private function rejectedResult(string $clientUuid, string $action, string $message, array $errors): array
    {
        return [
            'client_uuid' => $clientUuid,
            'action' => $action,
            'status' => 'rejected',
            'attendance_id' => null,
            'message' => $message,
            'errors' => $errors,
        ];
    }

    private function resolveTenantId(): string
    {
        if (tenancy()->initialized && tenant() !== null) {
            return (string) tenant()->getTenantKey();
        }

        return 'central';
    }

    private function deriveSigningSecret(string $tenantId, int $userId, int $memberId): string
    {
        $appKey = (string) config('app.key', 'presentify-fallback-key');

        return hash_hmac('sha256', "offline-signing:{$tenantId}:{$userId}:{$memberId}", $appKey);
    }
}
