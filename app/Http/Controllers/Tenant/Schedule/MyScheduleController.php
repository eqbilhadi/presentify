<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Schedule;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Schedule\RosterManagementService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MyScheduleController extends Controller
{
    public function __construct(
        private readonly RosterManagementService $rosterManagementService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $actor */
        $actor = $request->user();
        $weekStart = $request->string('week_start')->toString();

        $payload = $this->rosterManagementService->getPersonalWeeklySchedule(
            actor: $actor,
            rawWeekStart: $weekStart !== '' ? $weekStart : null,
        );

        return Inertia::render('tenant/schedules/mine', [
            'member' => $payload['member'],
            'weekStart' => $payload['week_start'],
            'weekEnd' => $payload['week_end'],
            'previousWeekStart' => $payload['previous_week_start'],
            'nextWeekStart' => $payload['next_week_start'],
            'timezone' => $payload['timezone'],
            'currentMemberSchedule' => $payload['current_member_schedule'],
            'days' => $payload['days'],
            'summary' => $payload['summary'],
        ]);
    }
}
