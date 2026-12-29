<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\ReviewFraudAssessmentRequest;
use App\Models\AttendanceFraudAssessment;
use App\Models\User;
use App\Services\AI\AttendanceFraudScoringService;
use App\Services\Dashboard\DashboardCacheService;
use App\Services\Tenant\Dashboard\IntegrityFraudDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class FraudAssessmentController extends Controller
{
    public function __construct(
        private readonly AttendanceFraudScoringService $fraudScoringService,
        private readonly DashboardCacheService $dashboardCacheService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $this->fraudScoringService->listAssessments($request->only([
            'risk_level',
            'review_status',
            'min_score',
            'per_page',
        ]));

        return response()->json($data);
    }

    public function review(
        ReviewFraudAssessmentRequest $request,
        AttendanceFraudAssessment $assessment,
    ): RedirectResponse|JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array{review_status: string, review_notes?: string|null} $validated */
        $validated = $request->validated();

        $reviewed = $this->fraudScoringService->reviewAssessment(
            assessment: $assessment,
            reviewStatus: $validated['review_status'],
            reviewNotes: $validated['review_notes'] ?? null,
            actorUser: $actor,
        );

        $this->dashboardCacheService->invalidate(IntegrityFraudDashboardService::CACHE_SECTION);

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'assessment' => $this->fraudScoringService->formatAssessment($reviewed),
            ]);
        }

        $statusLabel = $reviewed->review_status === AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD
            ? 'Pelanggaran terkonfirmasi'
            : 'False positive';

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Tinjauan skor risiko \"{$reviewed->member->name}\" disimpan ({$statusLabel}).",
        ]);

        return back();
    }
}
