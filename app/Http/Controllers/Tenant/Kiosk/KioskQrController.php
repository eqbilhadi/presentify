<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Kiosk;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Tenant\EnsureValidKioskToken;
use App\Models\KioskDevice;
use App\Services\Kiosk\KioskQrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KioskQrController extends Controller
{
    public function __construct(
        private readonly KioskQrService $kioskQrService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var KioskDevice $device */
        $device = $request->attributes->get(EnsureValidKioskToken::REQUEST_DEVICE_ATTRIBUTE);

        return response()
            ->json($this->kioskQrService->generateQrToken($device))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }
}
