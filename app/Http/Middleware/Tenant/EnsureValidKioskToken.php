<?php

declare(strict_types=1);

namespace App\Http\Middleware\Tenant;

use App\Models\KioskDevice;
use App\Services\Kiosk\KioskPairingService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidKioskToken
{
    public const REQUEST_DEVICE_ATTRIBUTE = 'kiosk_device';

    public const REQUEST_SCOPES_ATTRIBUTE = 'kiosk_scopes';

    public const TOKEN_HEADER = 'X-Kiosk-Token';

    public const TOKEN_COOKIE = 'kiosk_token';

    public function __construct(
        private readonly KioskPairingService $pairingService,
    ) {}

    public function handle(Request $request, Closure $next, string ...$requiredScopes): Response
    {
        $plainToken = $this->extractToken($request);

        if ($plainToken === null) {
            return $this->unauthorizedResponse($request, 'Token perangkat kiosk diperlukan.');
        }

        $device = $this->pairingService->authenticateToken($plainToken);

        if (! $device instanceof KioskDevice) {
            return $this->unauthorizedResponse($request, 'Token perangkat kiosk tidak valid atau telah dicabut.');
        }

        $grantedScopes = KioskDevice::ALLOWED_SCOPES;

        foreach ($requiredScopes as $scope) {
            if (! in_array($scope, $grantedScopes, true)) {
                return response()->json([
                    'message' => 'Token perangkat kiosk tidak memiliki izin untuk aksi ini.',
                ], Response::HTTP_FORBIDDEN);
            }
        }

        $request->attributes->set(self::REQUEST_DEVICE_ATTRIBUTE, $device);
        $request->attributes->set(self::REQUEST_SCOPES_ATTRIBUTE, $grantedScopes);

        return $next($request);
    }

    private function unauthorizedResponse(Request $request, string $message): Response
    {
        if (! $request->expectsJson() && Route::has('tenant.kiosk.pair')) {
            return redirect()
                ->route('tenant.kiosk.pair')
                ->withCookie(Cookie::forget(self::TOKEN_COOKIE));
        }

        return response()->json([
            'message' => $message,
        ], Response::HTTP_UNAUTHORIZED);
    }

    private function extractToken(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && trim($bearer) !== '') {
            return trim($bearer);
        }

        $headerToken = $request->header(self::TOKEN_HEADER);
        if (is_string($headerToken) && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        $cookieToken = $request->cookie(self::TOKEN_COOKIE);
        if (is_string($cookieToken) && trim($cookieToken) !== '') {
            return trim($cookieToken);
        }

        return null;
    }
}
