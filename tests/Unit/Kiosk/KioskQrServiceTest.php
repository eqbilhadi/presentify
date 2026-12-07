<?php

declare(strict_types=1);

use App\Models\KioskDevice;
use App\Services\Kiosk\KioskQrService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

function makePairedKioskDevice(int $rotationSeconds = 20): KioskDevice
{
    $device = new KioskDevice;
    $device->id = (string) Str::ulid();
    $device->name = 'Anjungan Lobi Uji';
    $device->unit_id = 1;
    $device->totp_secret = bin2hex(random_bytes(32));
    $device->token_hash = hash('sha256', 'ksk_unit_test_token');
    $device->rotation_seconds = $rotationSeconds;
    $device->is_active = true;
    $device->paired_at = CarbonImmutable::parse('2026-12-07 07:00:00', 'Asia/Jakarta');

    return $device;
}

it('rotates TOTP QR tokens per window and reports accurate remaining countdown seconds', function (): void {
    $service = new KioskQrService;
    $device = makePairedKioskDevice(20);

    // 1700000000 % 20 == 0 -> start of window
    $t0 = CarbonImmutable::createFromTimestamp(1700000000);
    $t1 = CarbonImmutable::createFromTimestamp(1700000014); // 6s left in same window
    $t2 = CarbonImmutable::createFromTimestamp(1700000020); // next window

    $payload0 = $service->generateQrToken($device, $t0);
    $payload1 = $service->generateQrToken($device, $t1);
    $payload2 = $service->generateQrToken($device, $t2);

    expect($payload0['qr_token'])->toBe($payload1['qr_token'])
        ->and($payload0['remaining_seconds'])->toBe(20)
        ->and($payload1['remaining_seconds'])->toBe(6)
        ->and($payload2['window'])->toBe($payload0['window'] + 1)
        ->and($payload2['qr_token'])->not->toBe($payload0['qr_token']);
});

it('validates active QR tokens within +-1 window tolerance and rejects expired or tampered tokens', function (): void {
    $service = new KioskQrService;
    $device = makePairedKioskDevice(20);

    $baseTime = CarbonImmutable::createFromTimestamp(1700000005);
    $generated = $service->generateQrToken($device, $baseTime);

    // Exact window (drift = 0)
    $exact = $service->validateQrTokenForDevice($device, $generated['qr_token'], $baseTime);
    expect($exact['drift_windows'])->toBe(0);

    // Previous window accepted (+20s later -> provided is -1 window)
    $previousAccepted = $service->validateQrTokenForDevice($device, $generated['qr_token'], $baseTime->addSeconds(20));
    expect($previousAccepted['drift_windows'])->toBe(-1);

    // Next window accepted (-20s earlier -> provided is +1 window)
    $nextAccepted = $service->validateQrTokenForDevice($device, $generated['qr_token'], $baseTime->subSeconds(20));
    expect($nextAccepted['drift_windows'])->toBe(1);

    // Expired screenshot token (2 windows / 40s later) -> rejected
    expect(fn () => $service->validateQrTokenForDevice($device, $generated['qr_token'], $baseTime->addSeconds(40)))
        ->toThrow(ValidationException::class, 'kedaluwarsa');

    // Tampered TOTP code -> rejected
    $parts = explode('.', $generated['qr_token']);
    $tamperedCode = $parts[3] === '00000000' ? '11111111' : '00000000';
    $tampered = implode('.', [$parts[0], $parts[1], $parts[2], $tamperedCode]);
    expect(fn () => $service->validateQrTokenForDevice($device, $tampered, $baseTime))
        ->toThrow(ValidationException::class, 'tidak valid');

    // Malformed payload -> rejected
    expect(fn () => $service->validateQrTokenForDevice($device, 'INVALID_PAYLOAD', $baseTime))
        ->toThrow(ValidationException::class, 'Format token QR Kiosk tidak valid');
});
