<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Kiosk;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Tenant\EnsureValidKioskToken;
use App\Http\Requests\Tenant\Kiosk\ClaimKioskPairingRequest;
use App\Http\Requests\Tenant\Kiosk\KioskScanAttendanceRequest;
use App\Models\KioskDevice;
use App\Models\Tenant;
use App\Services\Kiosk\KioskManagementService;
use App\Services\Kiosk\KioskPairingService;
use App\Services\Kiosk\KioskQrService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Inertia\Inertia;
use Inertia\Response;

class KioskDisplayController extends Controller
{
    private const KIOSK_COOKIE_MINUTES = 525600;

    public function __construct(
        private readonly KioskPairingService $pairingService,
        private readonly KioskQrService $qrService,
        private readonly KioskManagementService $managementService,
    ) {}

    public function pair(Request $request): Response|RedirectResponse
    {
        $cookieToken = $request->cookie(EnsureValidKioskToken::TOKEN_COOKIE);
        if (is_string($cookieToken) && $this->pairingService->authenticateToken($cookieToken) instanceof KioskDevice) {
            return to_route('tenant.kiosk.display');
        }

        return Inertia::render('tenant/kiosk/pair', [
            'tenantBranding' => $this->resolveTenantBranding(),
        ]);
    }

    public function claim(ClaimKioskPairingRequest $request): RedirectResponse|JsonResponse
    {
        $claimed = $this->pairingService->claimPairingCode($request->string('code')->toString());

        $cookie = Cookie::make(
            name: EnsureValidKioskToken::TOKEN_COOKIE,
            value: $claimed['token'],
            minutes: self::KIOSK_COOKIE_MINUTES,
            path: '/',
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );

        if ($request->expectsJson()) {
            return response()
                ->json([
                    'message' => 'Perangkat kiosk berhasil dipasangkan.',
                    'token' => $claimed['token'],
                    'scopes' => $claimed['scopes'],
                    'device' => [
                        'id' => $claimed['device']->id,
                        'name' => $claimed['device']->name,
                        'rotation_seconds' => $claimed['device']->rotation_seconds,
                    ],
                ])
                ->withCookie($cookie);
        }

        return to_route('tenant.kiosk.display')->withCookie($cookie);
    }

    public function display(Request $request): Response
    {
        /** @var KioskDevice $device */
        $device = $request->attributes->get(EnsureValidKioskToken::REQUEST_DEVICE_ATTRIBUTE);
        $device->loadMissing('unit:id,name,code');

        return Inertia::render('tenant/kiosk/display', [
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
                'unit_name' => $device->unit?->name,
                'rotation_seconds' => $device->rotation_seconds,
                'paired_at' => $device->paired_at?->toIso8601String(),
            ],
            'initialQr' => $this->qrService->generateQrToken($device),
            'tenantBranding' => $this->resolveTenantBranding(),
            'serverTime' => CarbonImmutable::now()->toIso8601String(),
        ]);
    }

    public function scan(KioskScanAttendanceRequest $request): JsonResponse
    {
        /** @var KioskDevice $device */
        $device = $request->attributes->get(EnsureValidKioskToken::REQUEST_DEVICE_ATTRIBUTE);

        $result = $this->managementService->recordSharedKioskScan(
            device: $device,
            identifier: $request->string('identifier')->toString(),
            mode: $request->string('mode', 'auto')->toString(),
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json($result);
    }

    public function unpair(): RedirectResponse
    {
        return to_route('tenant.kiosk.pair')
            ->withCookie(Cookie::forget(EnsureValidKioskToken::TOKEN_COOKIE));
    }

    /**
     * @return array{name: string, logo_url: string|null, tagline: string|null}
     */
    private function resolveTenantBranding(): array
    {
        $activeTenant = tenancy()->initialized && tenant() instanceof Tenant ? tenant() : null;

        return [
            'name' => $activeTenant instanceof Tenant ? $activeTenant->name : (string) config('app.name', 'Presentify'),
            'logo_url' => $activeTenant instanceof Tenant ? $activeTenant->logoUrl() : null,
            'tagline' => $activeTenant instanceof Tenant ? $activeTenant->tagline : null,
        ];
    }
}
