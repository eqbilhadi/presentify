<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Workflow;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Workflow\ProcessApprovalRequest;
use App\Models\Approval;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\User;
use App\Services\Workflow\ApprovalExecutionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ApprovalInboxController extends Controller
{
    public function __construct(
        private readonly ApprovalExecutionService $approvalExecutionService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);

        $tab = $request->string('tab')->toString();
        $normalizedTab = in_array($tab, ['pending', 'history'], true) ? $tab : 'pending';
        $search = $request->string('search')->toString();
        $requestType = $request->string('request_type')->toString();
        $allowedTypes = [
            LeaveRequest::TYPE_LEAVE,
            LeaveRequest::TYPE_SICK,
            LeaveRequest::TYPE_OFFICIAL_TRAVEL,
            LeaveRequest::TYPE_PERMIT,
            'overtime',
            'attendance_correction',
        ];
        $normalizedType = in_array($requestType, $allowedTypes, true) ? $requestType : 'all';

        $inbox = $this->approvalExecutionService->getInboxData(
            $member,
            $normalizedTab,
            $search !== '' ? $search : null,
            $normalizedType,
        );

        return Inertia::render('tenant/workflow/approvals/index', [
            'currentMember' => $inbox['current_member'],
            'items' => $inbox['items'],
            'summary' => $inbox['summary'],
            'activeDelegations' => $inbox['active_delegations'],
            'requestTypeOptions' => $inbox['request_type_options'],
            'filters' => [
                'tab' => $normalizedTab,
                'search' => $search,
                'request_type' => $normalizedType,
            ],
        ]);
    }

    public function decide(ProcessApprovalRequest $request, Approval $approval): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $actor = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        /** @var array{action: string, decision_notes?: string|null} $payload */
        $payload = $request->validated();

        $decided = $this->approvalExecutionService->processDecision(
            $actor,
            $approval,
            $payload['action'],
            $payload['decision_notes'] ?? null,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $decided->status === Approval::STATUS_APPROVED
                ? "Langkah \"{$decided->step_name}\" berhasil disetujui."
                : "Langkah \"{$decided->step_name}\" ditolak.",
        ]);

        $referer = $request->headers->get('referer');

        if (is_string($referer) && str_contains($referer, '/dashboard/approvals')) {
            return to_route('tenant.dashboard.approvals');
        }

        return to_route('tenant.approvals.index');
    }
}
