<?php

declare(strict_types=1);

namespace App\Services\Kiosk;

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\KioskDevice;
use App\Models\Member;
use App\Models\Unit;
use App\Models\User;
use App\Services\Attendance\AttendanceCheckInService;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class KioskManagementService
{
    private const HEARTBEAT_ONLINE_MINUTES = 5;

    public function __construct(
        private readonly KioskPairingService $pairingService,
        private readonly KioskQrService $qrService,
        private readonly AttendanceCheckInService $checkInService,
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * @return array{
     *     devices: array<int, array<string, mixed>>,
     *     summary: array{total: int, active_paired: int, waiting_pair: int, revoked: int},
     *     unit_options: array<int, array{id: int, name: string, code: string|null}>,
     * }
     */
    public function getWorkspaceData(?CarbonInterface $now = null): array
    {
        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        $devices = KioskDevice::query()
            ->with([
                'unit:id,name,code',
                'pairingCodes' => static function ($query) use ($referenceNow): void {
                    $query->whereNull('used_at')
                        ->where('expires_at', '>', $referenceNow)
                        ->orderByDesc('id');
                },
            ])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $activePaired = 0;
        $waitingPair = 0;
        $revoked = 0;

        $formattedDevices = $devices->map(function (KioskDevice $device) use (
            $referenceNow,
            &$activePaired,
            &$waitingPair,
            &$revoked,
        ): array {
            $isPaired = $device->isPaired();

            if (! $device->is_active) {
                $revoked++;
            } elseif ($isPaired) {
                $activePaired++;
            } else {
                $waitingPair++;
            }

            $heartbeatStatus = 'never';
            if ($device->last_heartbeat_at instanceof CarbonImmutable) {
                $heartbeatStatus = $device->last_heartbeat_at->diffInMinutes($referenceNow) <= self::HEARTBEAT_ONLINE_MINUTES
                    ? 'online'
                    : 'idle';
            }

            $activePairingCode = $device->pairingCodes->first();

            return [
                'id' => $device->id,
                'name' => $device->name,
                'unit_id' => $device->unit_id,
                'unit' => $device->unit instanceof Unit ? [
                    'id' => $device->unit->id,
                    'name' => $device->unit->name,
                    'code' => $device->unit->code,
                ] : null,
                'rotation_seconds' => $device->rotation_seconds,
                'is_active' => $device->is_active,
                'is_paired' => $isPaired,
                'paired_at' => $device->paired_at?->toIso8601String(),
                'last_heartbeat_at' => $device->last_heartbeat_at?->toIso8601String(),
                'heartbeat_status' => $heartbeatStatus,
                'has_active_pairing_code' => $activePairingCode !== null,
                'pairing_code_expires_at' => $activePairingCode?->expires_at->toIso8601String(),
                'created_at' => $device->created_at?->toIso8601String(),
            ];
        })->values()->all();

        $unitOptions = Unit::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(static fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => $unit->name,
                'code' => $unit->code,
            ])
            ->values()
            ->all();

        return [
            'devices' => $formattedDevices,
            'summary' => [
                'total' => count($formattedDevices),
                'active_paired' => $activePaired,
                'waiting_pair' => $waitingPair,
                'revoked' => $revoked,
            ],
            'unit_options' => $unitOptions,
        ];
    }

    /**
     * @param  array{name: string, unit_id?: int|null, rotation_seconds: int}  $payload
     */
    public function updateDevice(
        KioskDevice $device,
        array $payload,
        ?Member $actorMember = null,
        ?User $actorUser = null,
    ): KioskDevice {
        $before = [
            'name' => $device->name,
            'unit_id' => $device->unit_id,
            'rotation_seconds' => $device->rotation_seconds,
        ];

        $device->name = trim($payload['name']);
        $device->unit_id = $payload['unit_id'] ?? null;
        $device->rotation_seconds = (int) $payload['rotation_seconds'];
        $device->save();

        $this->auditTrailService->record(
            action: 'kiosk_device_updated',
            auditableType: KioskDevice::class,
            auditableId: $device->id,
            auditableLabel: $device->name,
            summary: "Pengaturan perangkat kiosk '{$device->name}' diperbarui.",
            before: $before,
            after: [
                'name' => $device->name,
                'unit_id' => $device->unit_id,
                'rotation_seconds' => $device->rotation_seconds,
            ],
            actorUser: $actorUser,
            actorMember: $actorMember,
        );

        return $device->fresh('unit') ?? $device;
    }

    /**
     * Records an alternating shared-kiosk check-in or check-out for an employee identified by NIP or email.
     *
     * @return array{
     *     action: string,
     *     member_name: string,
     *     member_nip: string|null,
     *     status: string,
     *     recorded_at: string|null,
     *     worked_minutes: int,
     *     message: string,
     * }
     */
    public function recordSharedKioskScan(
        KioskDevice $device,
        string $identifier,
        string $mode = 'auto',
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?CarbonInterface $now = null,
    ): array {
        $normalized = trim($identifier);
        if ($normalized === '') {
            throw ValidationException::withMessages([
                'identifier' => 'Masukkan NIP atau email pegawai terlebih dahulu.',
            ]);
        }

        $member = $this->resolveActiveMemberByIdentifier($normalized);

        if (! $member instanceof Member) {
            throw ValidationException::withMessages([
                'identifier' => 'Pegawai aktif dengan NIP atau email tersebut tidak ditemukan.',
            ]);
        }

        $referenceNow = $now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $liveQr = $this->qrService->generateQrToken($device, $referenceNow);

        $resolvedAction = $mode;
        if ($resolvedAction === 'auto') {
            $todayAttendance = Attendance::query()
                ->where('member_id', $member->id)
                ->whereDate('attendance_date', $referenceNow->setTimezone(AttendancePolicy::resolveTimezone())->toDateString())
                ->first();

            $resolvedAction = ($todayAttendance instanceof Attendance && $todayAttendance->check_in_at !== null && $todayAttendance->check_out_at === null)
                ? 'check_out'
                : 'check_in';
        }

        $payload = [
            'method' => AttendancePolicy::METHOD_QR_KIOSK,
            'kiosk_qr_token' => $liveQr['qr_token'],
        ];

        $attendance = $resolvedAction === 'check_out'
            ? $this->checkInService->checkOut(
                member: $member,
                payload: $payload,
                ipAddress: $ipAddress,
                at: $referenceNow,
                userAgent: $userAgent,
                skipDeviceBinding: true,
            )
            : $this->checkInService->checkIn(
                member: $member,
                payload: $payload,
                ipAddress: $ipAddress,
                at: $referenceNow,
                userAgent: $userAgent,
                skipDeviceBinding: true,
            );

        $recordedAt = $resolvedAction === 'check_out'
            ? $attendance->check_out_at?->toIso8601String()
            : $attendance->check_in_at?->toIso8601String();

        return [
            'action' => $resolvedAction,
            'member_name' => $member->name,
            'member_nip' => $member->nip,
            'status' => $attendance->status,
            'recorded_at' => $recordedAt,
            'worked_minutes' => $attendance->worked_minutes,
            'message' => $resolvedAction === 'check_out'
                ? "Check-out {$member->name} berhasil dicatat melalui anjungan {$device->name}."
                : "Check-in {$member->name} berhasil dicatat melalui anjungan {$device->name}.",
        ];
    }

    public function pairingService(): KioskPairingService
    {
        return $this->pairingService;
    }

    private function resolveActiveMemberByIdentifier(string $identifier): ?Member
    {
        $byNip = Member::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->where('nip', $identifier)
            ->first();

        if ($byNip instanceof Member) {
            return $byNip;
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($identifier)])
            ->first();

        if (! $user instanceof User) {
            return null;
        }

        return Member::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->where('global_user_id', $user->id)
            ->first();
    }
}
