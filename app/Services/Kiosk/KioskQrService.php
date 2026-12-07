<?php

declare(strict_types=1);

namespace App\Services\Kiosk;

use App\Models\KioskDevice;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class KioskQrService
{
    public const QR_PAYLOAD_PREFIX = 'PKR1';

    public const WINDOW_TOLERANCE = 1;

    public const CODE_DIGITS = 8;

    /**
     * Generates a dynamic TOTP-based QR payload and countdown metadata for an authorized kiosk device.
     *
     * @return array{
     *     qr_token: string,
     *     qr_svg: string,
     *     device_id: string,
     *     device_name: string,
     *     unit_id: int|null,
     *     window: int,
     *     rotation_seconds: int,
     *     remaining_seconds: int,
     *     generated_at: string,
     *     expires_at: string,
     * }
     */
    public function generateQrToken(
        KioskDevice $device,
        ?CarbonInterface $now = null,
    ): array {
        if (! $device->is_active || ! $device->isPaired()) {
            throw ValidationException::withMessages([
                'kiosk_device' => 'Perangkat kiosk tidak aktif atau belum di-pairing.',
            ]);
        }

        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $rotationSeconds = $this->resolveRotationSeconds($device->rotation_seconds);
        $timestamp = $referenceNow->getTimestamp();
        $window = intdiv($timestamp, $rotationSeconds);
        $windowEnd = ($window + 1) * $rotationSeconds;
        $remainingSeconds = max(1, $windowEnd - $timestamp);

        $code = $this->computeCode($device->totp_secret, $device->id, $window);
        $qrToken = sprintf('%s.%s.%d.%s', self::QR_PAYLOAD_PREFIX, $device->id, $window, $code);

        return [
            'qr_token' => $qrToken,
            'qr_svg' => $this->renderQrSvg($qrToken),
            'device_id' => $device->id,
            'device_name' => $device->name,
            'unit_id' => $device->unit_id,
            'window' => $window,
            'rotation_seconds' => $rotationSeconds,
            'remaining_seconds' => $remainingSeconds,
            'generated_at' => $referenceNow->toIso8601String(),
            'expires_at' => CarbonImmutable::createFromTimestamp($windowEnd, $referenceNow->getTimezone())->toIso8601String(),
        ];
    }

    public function renderQrSvg(string $payload, int $size = 280): string
    {
        $svg = (new Writer(
            new ImageRenderer(
                new RendererStyle(
                    $size,
                    2,
                    null,
                    null,
                    Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(15, 23, 42)),
                ),
                new SvgImageBackEnd,
            ),
        ))->writeString($payload);

        $newlinePos = strpos($svg, "\n");

        return $newlinePos !== false ? trim(substr($svg, $newlinePos + 1)) : trim($svg);
    }

    /**
     * Validates a scanned kiosk QR token against the device's TOTP secret with +-1 window clock-drift tolerance.
     *
     * @return array{
     *     device: KioskDevice,
     *     window: int,
     *     drift_windows: int,
     * }
     */
    public function validateQrToken(
        string $qrToken,
        ?CarbonInterface $now = null,
    ): array {
        $parsed = $this->parseQrToken($qrToken);

        $device = KioskDevice::query()
            ->whereKey($parsed['device_id'])
            ->where('is_active', true)
            ->whereNotNull('paired_at')
            ->whereNotNull('token_hash')
            ->first();

        if (! $device instanceof KioskDevice) {
            throw ValidationException::withMessages([
                'kiosk_qr_token' => 'Perangkat kiosk tidak ditemukan atau sudah dinonaktifkan.',
            ]);
        }

        return $this->verifyParsedTokenAgainstDevice($device, $parsed, $now);
    }

    /**
     * Pure validation helper against a resolved KioskDevice instance (also convenient for unit testing).
     *
     * @return array{
     *     device: KioskDevice,
     *     window: int,
     *     drift_windows: int,
     * }
     */
    public function validateQrTokenForDevice(
        KioskDevice $device,
        string $qrToken,
        ?CarbonInterface $now = null,
    ): array {
        $parsed = $this->parseQrToken($qrToken);

        if (! $device->is_active || ! $device->isPaired() || $parsed['device_id'] !== $device->id) {
            throw ValidationException::withMessages([
                'kiosk_qr_token' => 'Perangkat kiosk tidak ditemukan atau sudah dinonaktifkan.',
            ]);
        }

        return $this->verifyParsedTokenAgainstDevice($device, $parsed, $now);
    }

    public function computeCode(string $totpSecret, string $deviceId, int $windowCounter): string
    {
        $hmac = hash_hmac('sha256', "{$deviceId}:{$windowCounter}", $totpSecret, true);
        $offset = ord($hmac[strlen($hmac) - 1]) & 0x0F;

        $binary = ((ord($hmac[$offset]) & 0x7F) << 24)
            | ((ord($hmac[$offset + 1]) & 0xFF) << 16)
            | ((ord($hmac[$offset + 2]) & 0xFF) << 8)
            | (ord($hmac[$offset + 3]) & 0xFF);

        $modulo = 10 ** self::CODE_DIGITS;

        return str_pad((string) ($binary % $modulo), self::CODE_DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array{device_id: string, window: int, code: string}  $parsed
     * @return array{
     *     device: KioskDevice,
     *     window: int,
     *     drift_windows: int,
     * }
     */
    private function verifyParsedTokenAgainstDevice(
        KioskDevice $device,
        array $parsed,
        ?CarbonInterface $now = null,
    ): array {
        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $rotationSeconds = $this->resolveRotationSeconds($device->rotation_seconds);
        $currentWindow = intdiv($referenceNow->getTimestamp(), $rotationSeconds);
        $driftWindows = $parsed['window'] - $currentWindow;

        if (abs($driftWindows) > self::WINDOW_TOLERANCE) {
            throw ValidationException::withMessages([
                'kiosk_qr_token' => 'Kode QR Kiosk sudah kedaluwarsa. Pindai ulang kode QR terbaru pada layar anjungan.',
            ]);
        }

        $expectedCode = $this->computeCode($device->totp_secret, $device->id, $parsed['window']);

        if (! hash_equals($expectedCode, $parsed['code'])) {
            throw ValidationException::withMessages([
                'kiosk_qr_token' => 'Token QR Kiosk tidak valid atau telah dimodifikasi.',
            ]);
        }

        return [
            'device' => $device,
            'window' => $parsed['window'],
            'drift_windows' => $driftWindows,
        ];
    }

    /**
     * @return array{device_id: string, window: int, code: string}
     */
    private function parseQrToken(string $qrToken): array
    {
        $trimmed = trim($qrToken);
        $parts = explode('.', $trimmed);

        if (count($parts) !== 4 || $parts[0] !== self::QR_PAYLOAD_PREFIX) {
            throw ValidationException::withMessages([
                'kiosk_qr_token' => 'Format token QR Kiosk tidak valid.',
            ]);
        }

        [$prefix, $deviceId, $windowRaw, $code] = $parts;

        if (
            $deviceId === ''
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $deviceId) !== 1
            || preg_match('/^\d+$/', $windowRaw) !== 1
            || preg_match('/^\d{'.self::CODE_DIGITS.'}$/', $code) !== 1
        ) {
            throw ValidationException::withMessages([
                'kiosk_qr_token' => 'Format token QR Kiosk tidak valid.',
            ]);
        }

        return [
            'device_id' => $deviceId,
            'window' => (int) $windowRaw,
            'code' => $code,
        ];
    }

    private function resolveRotationSeconds(int $configured): int
    {
        if ($configured < KioskDevice::MIN_ROTATION_SECONDS) {
            return KioskDevice::MIN_ROTATION_SECONDS;
        }

        if ($configured > KioskDevice::MAX_ROTATION_SECONDS) {
            return KioskDevice::MAX_ROTATION_SECONDS;
        }

        return $configured;
    }
}
