<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\OcrPreviewRequest;
use App\Http\Requests\Tenant\Attendance\StoreLeaveRequestRequest;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\User;
use App\Services\AI\DocumentOcrService;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\AI\Exceptions\AiQuotaExceededException;
use App\Services\Workflow\ApprovalExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveRequestController extends Controller
{
    public function __construct(
        private readonly ApprovalExecutionService $approvalExecutionService,
        private readonly DocumentOcrService $documentOcrService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $member = Member::findActiveForUser($user);

        $status = $request->string('status')->toString();
        $allowedStatuses = [
            LeaveRequest::STATUS_PENDING,
            LeaveRequest::STATUS_APPROVED,
            LeaveRequest::STATUS_REJECTED,
            LeaveRequest::STATUS_CANCELLED,
        ];
        $normalizedStatus = in_array($status, $allowedStatuses, true) ? $status : 'all';
        $search = $request->string('search')->toString();

        $workspace = $this->approvalExecutionService->getLeaveWorkspaceData(
            $member,
            $normalizedStatus,
            $search !== '' ? $search : null,
        );

        return Inertia::render('tenant/attendance/leave-requests/index', [
            'currentMember' => $workspace['current_member'],
            'leaveRequests' => $workspace['leave_requests'],
            'summary' => $workspace['summary'],
            'activePolicy' => $workspace['active_policy'],
            'resolvedWorkflow' => $workspace['resolved_workflow'],
            'requestTypeOptions' => $workspace['request_type_options'],
            'filters' => [
                'status' => $normalizedStatus,
                'search' => $search,
            ],
        ]);
    }

    public function store(StoreLeaveRequestRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requester = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        /**
         * @var array{
         *     request_type: string,
         *     start_date: string,
         *     end_date: string,
         *     reason: string,
         *     custom_data?: array<string, mixed>|null,
         * } $payload
         */
        $payload = $request->validated();

        $attachment = $request->file('attachment');
        $uploadedAttachment = $attachment instanceof UploadedFile ? $attachment : null;

        $leaveRequest = $this->approvalExecutionService->submitLeaveRequest(
            requester: $requester,
            data: $payload,
            attachment: $uploadedAttachment,
            actorUser: $user,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $leaveRequest->status === LeaveRequest::STATUS_APPROVED
                ? 'Pengajuan izin langsung disetujui otomatis.'
                : 'Pengajuan izin berhasil dikirim ke alur persetujuan.',
        ]);

        return to_route('tenant.leave-requests.index');
    }

    public function ocrPreview(OcrPreviewRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requester = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        $attachment = $request->file('attachment');
        if (! $attachment instanceof UploadedFile) {
            return response()->json([
                'message' => 'Berkas lampiran surat wajib diunggah.',
            ], 422);
        }

        /** @var array{request_type?: string|null, start_date?: string|null, end_date?: string|null} $validated */
        $validated = $request->validated();

        try {
            $payload = $this->documentOcrService->previewUploadedDocument(
                file: $attachment,
                expectedStartDate: $validated['start_date'] ?? null,
                expectedEndDate: $validated['end_date'] ?? null,
                requestType: $validated['request_type'] ?? null,
                memberName: $requester->name,
                actorUserId: $user->id,
            );

            return response()->json([
                'ocr' => $payload,
            ]);
        } catch (AiQuotaExceededException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 429);
        } catch (AiGatewayException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function downloadAttachment(Request $request, LeaveRequest $leaveRequest): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $actor = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        if (! $this->approvalExecutionService->canMemberAccessLeaveAttachment($actor, $leaveRequest, $user)) {
            abort(403, 'Anda tidak berwenang mengakses lampiran pengajuan ini.');
        }

        $path = $leaveRequest->attachment_path;
        if (! is_string($path) || trim($path) === '' || ! Storage::disk('local')->exists($path)) {
            abort(404, 'Lampiran surat tidak ditemukan.');
        }

        $headers = [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
        ];

        if ($request->boolean('inline')) {
            return Storage::disk('local')->response($path, basename($path), $headers);
        }

        return Storage::disk('local')->download($path, basename($path), $headers);
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $actor = $this->approvalExecutionService->resolveActiveMemberForUser($user);

        $this->approvalExecutionService->cancelLeaveRequest($actor, $leaveRequest);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Pengajuan izin berhasil dibatalkan.',
        ]);

        return to_route('tenant.leave-requests.index');
    }
}
