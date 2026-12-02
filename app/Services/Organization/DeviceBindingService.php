<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class DeviceBindingService
{
    public function __construct(
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * Validates that the incoming device fingerprint matches the member's bound device (if bound).
     *
     * @throws ValidationException
     */
    public function assertMatchesBoundDevice(Member $member, ?string $incomingFingerprint): void
    {
        $normalizedIncoming = $this->normalizeFingerprint($incomingFingerprint);
        $activeDevice = $this->findActiveDevice($member);
        $boundFingerprint = $this->resolveBoundFingerprint($member, $activeDevice);

        if ($boundFingerprint === null) {
            return;
        }

        if ($normalizedIncoming === null) {
            throw ValidationException::withMessages([
                'device_fingerprint' => 'Identitas perangkat wajib dikirim karena akun Anda sudah terikat pada perangkat terdaftar.',
            ]);
        }

        if (! hash_equals($boundFingerprint, $normalizedIncoming)) {
            $deviceHint = $activeDevice instanceof MemberDevice && is_string($activeDevice->device_label) && $activeDevice->device_label !== ''
                ? " ({$activeDevice->device_label})"
                : '';

            throw ValidationException::withMessages([
                'device_fingerprint' => "Presensi ditolak: akun Anda sudah terikat pada perangkat lain{$deviceHint}. Hubungi admin instansi untuk melakukan reset perangkat.",
            ]);
        }
    }

    /**
     * Auto-binds a device on first attendance or updates last_seen_at for a matching bound device.
     */
    public function bindOrTouchDevice(
        Member $member,
        ?string $incomingFingerprint,
        ?string $deviceLabel = null,
        ?string $userAgent = null,
        ?CarbonInterface $at = null,
        ?User $actorUser = null,
    ): ?MemberDevice {
        $normalizedIncoming = $this->normalizeFingerprint($incomingFingerprint);

        if ($normalizedIncoming === null) {
            return null;
        }

        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $cleanLabel = $this->normalizeBoundedString($deviceLabel, 150) ?? $this->inferDeviceLabel($userAgent);
        $cleanAgent = $this->normalizeBoundedString($userAgent, 500);

        $activeDevice = $this->findActiveDevice($member);
        $boundFingerprint = $this->resolveBoundFingerprint($member, $activeDevice);

        if ($boundFingerprint !== null) {
            if (! hash_equals($boundFingerprint, $normalizedIncoming)) {
                throw ValidationException::withMessages([
                    'device_fingerprint' => 'Presensi ditolak: perangkat tidak cocok dengan perangkat terikat.',
                ]);
            }

            if ($activeDevice instanceof MemberDevice) {
                $updates = ['last_seen_at' => $now];

                if ($activeDevice->device_label === null && $cleanLabel !== null) {
                    $updates['device_label'] = $cleanLabel;
                }

                if ($cleanAgent !== null && $activeDevice->user_agent !== $cleanAgent) {
                    $updates['user_agent'] = $cleanAgent;
                }

                $activeDevice->update($updates);

                return $activeDevice->refresh();
            }

            return MemberDevice::query()->create([
                'member_id' => $member->id,
                'fingerprint_hash' => $boundFingerprint,
                'device_label' => $cleanLabel,
                'user_agent' => $cleanAgent,
                'bound_at' => $now,
                'last_seen_at' => $now,
            ]);
        }

        Member::withoutAuditing(function () use ($member, $normalizedIncoming): void {
            $member->update(['device_fingerprint' => $normalizedIncoming]);
        });

        /** @var MemberDevice $device */
        $device = MemberDevice::query()->create([
            'member_id' => $member->id,
            'fingerprint_hash' => $normalizedIncoming,
            'device_label' => $cleanLabel,
            'user_agent' => $cleanAgent,
            'bound_at' => $now,
            'last_seen_at' => $now,
        ]);

        $this->auditTrailService->record(
            action: AuditTrail::ACTION_CREATED,
            auditableType: MemberDevice::class,
            auditableId: $device->id,
            auditableLabel: $cleanLabel !== null ? "{$member->name} ({$cleanLabel})" : $member->name,
            summary: "Perangkat otomatis ditautkan pada presensi pertama pegawai {$member->name}.",
            after: [
                'member_id' => $member->id,
                'device_label' => $cleanLabel,
                'bound_at' => $now->toIso8601String(),
            ],
            metadata: [
                'event' => 'device_auto_bound',
                'member_id' => $member->id,
                'device_label' => $cleanLabel,
            ],
            actorUser: $actorUser,
            actorMember: $member,
        );

        return $device;
    }

    public function findActiveDevice(Member $member): ?MemberDevice
    {
        return MemberDevice::query()
            ->where('member_id', $member->id)
            ->active()
            ->latest('id')
            ->first();
    }

    private function resolveBoundFingerprint(Member $member, ?MemberDevice $activeDevice): ?string
    {
        if ($activeDevice instanceof MemberDevice && $activeDevice->fingerprint_hash !== '') {
            return $activeDevice->fingerprint_hash;
        }

        return $this->normalizeFingerprint($member->device_fingerprint);
    }

    private function normalizeFingerprint(?string $value): ?string
    {
        return $this->normalizeBoundedString($value, 128);
    }

    private function normalizeBoundedString(?string $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }

    private function inferDeviceLabel(?string $userAgent): ?string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return null;
        }

        $ua = strtolower($userAgent);

        $browser = match (true) {
            str_contains($ua, 'edg/') => 'Edge',
            str_contains($ua, 'opr/') || str_contains($ua, 'opera') => 'Opera',
            str_contains($ua, 'chrome/') || str_contains($ua, 'crios/') => 'Chrome',
            str_contains($ua, 'firefox/') || str_contains($ua, 'fxios/') => 'Firefox',
            str_contains($ua, 'safari/') => 'Safari',
            default => 'Browser',
        };

        $os = match (true) {
            str_contains($ua, 'iphone') => 'iPhone',
            str_contains($ua, 'ipad') => 'iPad',
            str_contains($ua, 'android') => 'Android',
            str_contains($ua, 'windows') => 'Windows',
            str_contains($ua, 'macintosh') || str_contains($ua, 'mac os') => 'macOS',
            str_contains($ua, 'linux') => 'Linux',
            default => 'Perangkat',
        };

        return "{$browser} di {$os}";
    }
}
