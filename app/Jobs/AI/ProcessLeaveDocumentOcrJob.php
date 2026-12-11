<?php

declare(strict_types=1);

namespace App\Jobs\AI;

use App\Models\LeaveRequest;
use App\Models\Tenant;
use App\Services\AI\DocumentOcrService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessLeaveDocumentOcrJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(
        public readonly int $leaveRequestId,
        public readonly ?int $actorUserId = null,
        public readonly ?string $tenantId = null,
    ) {}

    public function handle(DocumentOcrService $documentOcrService): void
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
            $leaveRequest = LeaveRequest::query()->find($this->leaveRequestId);
            if (! $leaveRequest instanceof LeaveRequest) {
                return;
            }

            $documentOcrService->processLeaveRequest($leaveRequest, $this->actorUserId);
        } finally {
            if ($initializedHere && tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}
