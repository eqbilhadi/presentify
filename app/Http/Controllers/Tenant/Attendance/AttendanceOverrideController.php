<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\OverrideAttendanceRequest;
use App\Models\User;
use App\Services\Attendance\AttendanceOverrideService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class AttendanceOverrideController extends Controller
{
    public function __construct(
        private readonly AttendanceOverrideService $attendanceOverrideService,
    ) {}

    public function __invoke(OverrideAttendanceRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();

        $attendance = $this->attendanceOverrideService->override(
            payload: $payload,
            actorUser: $actor,
        );

        $memberName = $attendance->member->name;

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Catatan kehadiran \"{$memberName}\" pada {$attendance->attendance_date->toDateString()} berhasil dikoreksi.",
        ]);

        return back();
    }
}
