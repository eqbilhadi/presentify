<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\OfflineSyncBatchRequest;
use App\Models\User;
use App\Services\Attendance\AttendanceCheckInService;
use App\Services\Attendance\OfflineAttendanceSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfflineSyncController extends Controller
{
    public function __construct(
        private readonly AttendanceCheckInService $checkInService,
        private readonly OfflineAttendanceSyncService $offlineSyncService,
    ) {}

    public function token(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = $this->checkInService->resolveActiveMemberForUser($user);

        return response()->json(
            $this->offlineSyncService->issueSigningToken($user, $member),
        );
    }

    public function sync(OfflineSyncBatchRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = $this->checkInService->resolveActiveMemberForUser($user);

        /** @var array<int, array<string, mixed>> $items */
        $items = $request->validated('items');

        $result = $this->offlineSyncService->syncBatch(
            user: $user,
            member: $member,
            items: $items,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json($result);
    }
}
