<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Kiosk;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Kiosk\StoreKioskDeviceRequest;
use App\Http\Requests\Tenant\Kiosk\UpdateKioskDeviceRequest;
use App\Models\KioskDevice;
use App\Models\Member;
use App\Models\User;
use App\Services\Kiosk\KioskManagementService;
use App\Services\Kiosk\KioskPairingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class KioskManagementController extends Controller
{
    public function __construct(
        private readonly KioskManagementService $managementService,
        private readonly KioskPairingService $pairingService,
    ) {}

    public function index(Request $request): Response
    {
        $workspace = $this->managementService->getWorkspaceData();

        return Inertia::render('tenant/kiosk/index', [
            'devices' => $workspace['devices'],
            'summary' => $workspace['summary'],
            'unitOptions' => $workspace['unit_options'],
            'pairUrl' => route('tenant.kiosk.pair'),
            'rotationBounds' => [
                'min' => KioskDevice::MIN_ROTATION_SECONDS,
                'max' => KioskDevice::MAX_ROTATION_SECONDS,
                'default' => KioskDevice::DEFAULT_ROTATION_SECONDS,
            ],
            'issuedPairingCode' => $request->session()->get('issued_kiosk_pairing_code'),
        ]);
    }

    public function store(StoreKioskDeviceRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);

        /** @var array{name: string, unit_id?: int|null, rotation_seconds: int} $validated */
        $validated = $request->validated();

        $device = $this->pairingService->createDevice(
            name: $validated['name'],
            unitId: isset($validated['unit_id']) ? (int) $validated['unit_id'] : null,
            rotationSeconds: (int) $validated['rotation_seconds'],
            actorMember: $member,
            actorUser: $user,
        );

        $issued = $this->pairingService->generatePairingCode(
            device: $device,
            createdByMember: $member,
            actorUser: $user,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Perangkat kiosk \"{$device->name}\" ditambahkan dan kode pairing siap digunakan.",
        ]);

        return to_route('tenant.kiosk.index')->with('issued_kiosk_pairing_code', [
            'device_id' => $device->id,
            'device_name' => $device->name,
            'code' => $issued['code'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
        ]);
    }

    public function update(UpdateKioskDeviceRequest $request, KioskDevice $kioskDevice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);

        /** @var array{name: string, unit_id?: int|null, rotation_seconds: int} $validated */
        $validated = $request->validated();

        $updated = $this->managementService->updateDevice(
            device: $kioskDevice,
            payload: [
                'name' => $validated['name'],
                'unit_id' => isset($validated['unit_id']) ? (int) $validated['unit_id'] : null,
                'rotation_seconds' => (int) $validated['rotation_seconds'],
            ],
            actorMember: $member,
            actorUser: $user,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Pengaturan perangkat \"{$updated->name}\" berhasil diperbarui.",
        ]);

        return to_route('tenant.kiosk.index');
    }

    public function generatePairingCode(Request $request, KioskDevice $kioskDevice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);

        $issued = $this->pairingService->generatePairingCode(
            device: $kioskDevice,
            createdByMember: $member,
            actorUser: $user,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Kode pairing baru untuk \"{$kioskDevice->name}\" berlaku selama 10 menit.",
        ]);

        return to_route('tenant.kiosk.index')->with('issued_kiosk_pairing_code', [
            'device_id' => $kioskDevice->id,
            'device_name' => $kioskDevice->name,
            'code' => $issued['code'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
        ]);
    }

    public function revoke(Request $request, KioskDevice $kioskDevice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);

        $revoked = $this->pairingService->revokeDevice(
            device: $kioskDevice,
            actorMember: $member,
            actorUser: $user,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Akses perangkat kiosk \"{$revoked->name}\" telah dicabut.",
        ]);

        return to_route('tenant.kiosk.index');
    }
}
