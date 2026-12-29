<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\CheckInRequest;
use App\Http\Requests\Tenant\Attendance\CheckOutRequest;
use App\Models\Member;
use App\Models\User;
use App\Services\Attendance\AttendanceCheckInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;

class CheckInController extends Controller
{
    public function __construct(
        private readonly AttendanceCheckInService $checkInService,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);
        $workspace = $this->checkInService->getWorkspaceData($member);

        if ($request->expectsJson()) {
            return response()->json($workspace);
        }

        return Inertia::render('tenant/attendance/check-in', [
            'currentMember' => $workspace['current_member'],
            'activePolicy' => $workspace['active_policy'],
            'todaySchedule' => $workspace['today_schedule'],
            'todayAttendance' => $workspace['today_attendance'],
            'recentHistory' => $workspace['recent_history'],
            'serverTime' => $workspace['server_time'],
        ]);
    }

    public function checkIn(CheckInRequest $request): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = $this->checkInService->resolveActiveMemberForUser($user);

        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $photo = $request->file('photo');

        $attendance = $this->checkInService->checkIn(
            member: $member,
            payload: $payload,
            photo: $photo instanceof UploadedFile ? $photo : null,
            ipAddress: $request->ip(),
            actorUser: $user,
            userAgent: $request->userAgent(),
        );

        $message = 'Check-in berhasil dicatat.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'attendance' => $this->checkInService->formatAttendance($attendance),
            ], 201);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $message,
        ]);

        return to_route('tenant.attendance.check-in.index');
    }

    public function checkOut(CheckOutRequest $request): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = $this->checkInService->resolveActiveMemberForUser($user);

        /** @var array<string, mixed> $payload */
        $payload = $request->validated();
        $photo = $request->file('photo');

        $attendance = $this->checkInService->checkOut(
            member: $member,
            payload: $payload,
            photo: $photo instanceof UploadedFile ? $photo : null,
            ipAddress: $request->ip(),
            actorUser: $user,
            userAgent: $request->userAgent(),
        );

        $message = 'Check-out berhasil dicatat.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'attendance' => $this->checkInService->formatAttendance($attendance),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $message,
        ]);

        return to_route('tenant.attendance.check-in.index');
    }
}
