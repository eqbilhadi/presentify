<?php

declare(strict_types=1);

namespace App\Jobs\AI;

use App\Models\Attendance;
use App\Models\Tenant;
use App\Services\AI\AttendanceFraudScoringService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AnalyzeAttendanceFraudJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(
        public readonly int $attendanceId,
        public readonly ?int $actorUserId = null,
        public readonly string $trigger = 'check_in',
        public readonly ?string $tenantId = null,
    ) {}

    public function handle(AttendanceFraudScoringService $scoringService): void
    {
        $initializedHere = false;

        if (! tenancy()->initialized && is_string($this->tenantId) && $this->tenantId !== '') {
            $tenant = Tenant::query()->find($this->tenantId);
            if (! $tenant instanceof Tenant) {
                return;
            }

            tenancy()->initialize($tenant);
            $initializedHere = true;
        }

        try {
            $attendance = Attendance::query()->find($this->attendanceId);
            if (! $attendance instanceof Attendance) {
                return;
            }

            $scoringService->analyze($attendance, $this->actorUserId);
        } finally {
            if ($initializedHere && tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}
