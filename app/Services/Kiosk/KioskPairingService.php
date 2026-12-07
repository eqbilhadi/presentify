<?php

declare(strict_types=1);

namespace App\Services\Kiosk;

use App\Models\KioskDevice;
use App\Models\KioskPairingCode;
use App\Models\Member;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KioskPairingService
{
    public const PAIRING_CODE_LENGTH = 6;

    public const PAIRING_CODE_TTL_MINUTES = 10;

    public const KIOSK_TOKEN_PREFIX = 'ksk_';

    private const HEARTBEAT_THROTTLE_SECONDS = 30;

    public function __construct(
        private readonly AuditTrailService $auditTrailService,
    ) {}

    public function createDevice(
        string $name,
        ?int $unitId = null,
        int $rotationSeconds = KioskDevice::DEFAULT_ROTATION_SECONDS,
        ?Member $actorMember = null,
        ?User $actorUser = null,
    ): KioskDevice {
        $normalizedName = trim($name);
        if ($normalizedName === '') {
            throw ValidationException::withMessages([
                'name' => 'Nama perangkat kiosk wajib diisi.',
            ]);
        }

        if (
            $rotationSeconds < KioskDevice::MIN_ROTATION_SECONDS
            || $rotationSeconds > KioskDevice::MAX_ROTATION_SECONDS
        ) {
            throw ValidationException::withMessages([
                'rotation_seconds' => sprintf(
                    'Interval rotasi QR harus antara %d hingga %d detik.',
                    KioskDevice::MIN_ROTATION_SECONDS,
                    KioskDevice::MAX_ROTATION_SECONDS,
                ),
            ]);
        }

        $device = KioskDevice::query()->create([
            'name' => $normalizedName,
            'unit_id' => $unitId,
            'totp_secret' => bin2hex(random_bytes(32)),
            'rotation_seconds' => $rotationSeconds,
            'is_active' => true,
        ]);

        $this->auditTrailService->record(
            action: 'kiosk_device_created',
            auditableType: KioskDevice::class,
            auditableId: $device->id,
            auditableLabel: $device->name,
            summary: "Perangkat kiosk '{$device->name}' didaftarkan.",
            after: [
                'name' => $device->name,
                'unit_id' => $device->unit_id,
                'rotation_seconds' => $device->rotation_seconds,
                'is_active' => $device->is_active,
            ],
            actorUser: $actorUser,
            actorMember: $actorMember,
        );

        return $device;
    }

    /**
     * Generates a single-use 6-digit pairing code valid for 10 minutes.
     *
     * @return array{
     *     code: string,
     *     pairing_code: KioskPairingCode,
     *     expires_at: CarbonImmutable,
     * }
     */
    public function generatePairingCode(
        KioskDevice $device,
        ?Member $createdByMember = null,
        ?User $actorUser = null,
        ?CarbonInterface $now = null,
    ): array {
        if (! $device->is_active) {
            throw ValidationException::withMessages([
                'kiosk_device' => 'Perangkat kiosk tidak aktif dan tidak dapat dibuatkan kode pairing.',
            ]);
        }

        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $expiresAt = $referenceNow->addMinutes(self::PAIRING_CODE_TTL_MINUTES);

        /** @var array{code: string, pairing_code: KioskPairingCode} $created */
        $created = DB::transaction(function () use ($device, $createdByMember, $referenceNow, $expiresAt): array {
            KioskPairingCode::query()
                ->where('kiosk_device_id', $device->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', $referenceNow)
                ->update(['expires_at' => $referenceNow]);

            [$plainCode, $codeHash] = $this->generateUniqueSixDigitCode();

            $pairingCode = KioskPairingCode::query()->create([
                'code_hash' => $codeHash,
                'kiosk_device_id' => $device->id,
                'expires_at' => $expiresAt,
                'created_by_member_id' => $createdByMember?->id,
            ]);

            return [
                'code' => $plainCode,
                'pairing_code' => $pairingCode,
            ];
        });

        $this->auditTrailService->record(
            action: 'kiosk_pairing_code_generated',
            auditableType: KioskDevice::class,
            auditableId: $device->id,
            auditableLabel: $device->name,
            summary: "Kode pairing 6-digit dibuat untuk perangkat kiosk '{$device->name}'.",
            metadata: [
                'pairing_code_id' => $created['pairing_code']->id,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            actorUser: $actorUser,
            actorMember: $createdByMember,
        );

        return [
            'code' => $created['code'],
            'pairing_code' => $created['pairing_code'],
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Exchanges a valid 6-digit pairing code for a scoped SHA-256 hashed kiosk token.
     *
     * @return array{
     *     token: string,
     *     scopes: array<int, string>,
     *     device: KioskDevice,
     * }
     */
    public function claimPairingCode(
        string $rawCode,
        ?CarbonInterface $now = null,
    ): array {
        $normalized = preg_replace('/[\s-]+/', '', trim($rawCode)) ?? '';

        if (preg_match('/^\d{'.self::PAIRING_CODE_LENGTH.'}$/', $normalized) !== 1) {
            throw ValidationException::withMessages([
                'code' => 'Kode pairing harus berupa 6 digit angka.',
            ]);
        }

        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $codeHash = self::hashSecret($normalized);

        /** @var array{token: string, device: KioskDevice} $paired */
        $paired = DB::transaction(function () use ($codeHash, $referenceNow): array {
            $pairingCode = KioskPairingCode::query()
                ->where('code_hash', $codeHash)
                ->lockForUpdate()
                ->first();

            if (! $pairingCode instanceof KioskPairingCode) {
                throw ValidationException::withMessages([
                    'code' => 'Kode pairing kiosk tidak valid.',
                ]);
            }

            if ($pairingCode->isUsed()) {
                throw ValidationException::withMessages([
                    'code' => 'Kode pairing kiosk sudah pernah digunakan.',
                ]);
            }

            if ($pairingCode->isExpired($referenceNow)) {
                throw ValidationException::withMessages([
                    'code' => 'Kode pairing kiosk sudah kedaluwarsa. Minta admin membuat kode baru.',
                ]);
            }

            $device = KioskDevice::query()
                ->whereKey($pairingCode->kiosk_device_id)
                ->lockForUpdate()
                ->first();

            if (! $device instanceof KioskDevice || ! $device->is_active) {
                throw ValidationException::withMessages([
                    'code' => 'Perangkat kiosk tidak aktif atau telah dicabut.',
                ]);
            }

            $plainToken = self::KIOSK_TOKEN_PREFIX.bin2hex(random_bytes(32));

            $pairingCode->used_at = $referenceNow;
            $pairingCode->save();

            $device->token_hash = self::hashSecret($plainToken);
            $device->paired_at = $referenceNow;
            $device->last_heartbeat_at = $referenceNow;
            $device->save();

            return [
                'token' => $plainToken,
                'device' => $device,
            ];
        });

        $device = $paired['device']->fresh('unit') ?? $paired['device'];

        $this->auditTrailService->record(
            action: 'kiosk_device_paired',
            auditableType: KioskDevice::class,
            auditableId: $device->id,
            auditableLabel: $device->name,
            summary: "Perangkat kiosk '{$device->name}' berhasil di-pairing.",
            after: [
                'paired_at' => $referenceNow->toIso8601String(),
                'scopes' => KioskDevice::ALLOWED_SCOPES,
            ],
        );

        return [
            'token' => $paired['token'],
            'scopes' => KioskDevice::ALLOWED_SCOPES,
            'device' => $device,
        ];
    }

    public function authenticateToken(
        string $plainToken,
        ?CarbonInterface $now = null,
    ): ?KioskDevice {
        $trimmed = trim($plainToken);

        if ($trimmed === '' || ! str_starts_with($trimmed, self::KIOSK_TOKEN_PREFIX)) {
            return null;
        }

        $tokenHash = self::hashSecret($trimmed);

        $device = KioskDevice::query()
            ->where('token_hash', $tokenHash)
            ->where('is_active', true)
            ->whereNotNull('paired_at')
            ->first();

        if (! $device instanceof KioskDevice) {
            return null;
        }

        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        if (
            $device->last_heartbeat_at === null
            || $device->last_heartbeat_at->diffInSeconds($referenceNow) >= self::HEARTBEAT_THROTTLE_SECONDS
        ) {
            $device->last_heartbeat_at = $referenceNow;
            $device->save();
        }

        return $device;
    }

    public function revokeDevice(
        KioskDevice $device,
        ?Member $actorMember = null,
        ?User $actorUser = null,
        ?CarbonInterface $now = null,
    ): KioskDevice {
        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        $before = [
            'is_active' => $device->is_active,
            'is_paired' => $device->isPaired(),
        ];

        DB::transaction(function () use ($device, $referenceNow): void {
            $device->is_active = false;
            $device->token_hash = null;
            $device->save();

            KioskPairingCode::query()
                ->where('kiosk_device_id', $device->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', $referenceNow)
                ->update(['expires_at' => $referenceNow]);
        });

        $this->auditTrailService->record(
            action: 'kiosk_device_revoked',
            auditableType: KioskDevice::class,
            auditableId: $device->id,
            auditableLabel: $device->name,
            summary: "Akses perangkat kiosk '{$device->name}' dicabut.",
            before: $before,
            after: [
                'is_active' => false,
                'is_paired' => false,
            ],
            actorUser: $actorUser,
            actorMember: $actorMember,
        );

        return $device->fresh('unit') ?? $device;
    }

    public static function hashSecret(string $value): string
    {
        return hash('sha256', $value);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function generateUniqueSixDigitCode(): array
    {
        for ($attempt = 0; $attempt < 15; $attempt++) {
            $plainCode = str_pad((string) random_int(0, 999999), self::PAIRING_CODE_LENGTH, '0', STR_PAD_LEFT);
            $codeHash = self::hashSecret($plainCode);

            $exists = KioskPairingCode::query()
                ->where('code_hash', $codeHash)
                ->exists();

            if (! $exists) {
                return [$plainCode, $codeHash];
            }
        }

        throw ValidationException::withMessages([
            'code' => 'Gagal menghasilkan kode pairing unik. Silakan coba kembali.',
        ]);
    }
}
