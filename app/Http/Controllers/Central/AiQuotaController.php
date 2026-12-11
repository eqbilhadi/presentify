<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\UpdateTenantAiQuotaRequest;
use App\Models\Tenant;
use App\Services\AI\CentralAiQuotaManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AiQuotaController extends Controller
{
    public function __construct(
        private readonly CentralAiQuotaManagementService $quotaManagementService,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $periodMonth = is_string($request->query('period_month')) ? $request->query('period_month') : null;
        $search = is_string($request->query('search')) ? $request->query('search') : null;
        $logTenantId = is_string($request->query('log_tenant_id')) ? $request->query('log_tenant_id') : null;
        $logFeature = is_string($request->query('log_feature')) ? $request->query('log_feature') : null;
        $logStatus = is_string($request->query('log_status')) ? $request->query('log_status') : null;

        $data = $this->quotaManagementService->getWorkspaceData(
            periodMonth: $periodMonth,
            search: $search,
            logTenantId: $logTenantId,
            logFeature: $logFeature,
            logStatus: $logStatus,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($data);
        }

        return Inertia::render('central/ai-quotas/index', $data);
    }

    public function update(UpdateTenantAiQuotaRequest $request, Tenant $tenant): RedirectResponse|JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $periodMonth = is_string($validated['period_month'] ?? null) ? $validated['period_month'] : null;
        $monthlyLimit = is_numeric($validated['monthly_token_limit'] ?? null) ? (int) $validated['monthly_token_limit'] : 0;
        $isEnabled = filter_var($validated['is_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $resetUsage = filter_var($validated['reset_usage'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $tokensUsed = array_key_exists('tokens_used', $validated) && is_numeric($validated['tokens_used'])
            ? (int) $validated['tokens_used']
            : null;

        $quota = $this->quotaManagementService->updateTenantQuota($tenant, [
            'period_month' => $periodMonth,
            'monthly_token_limit' => $monthlyLimit,
            'is_enabled' => $isEnabled,
            'reset_usage' => $resetUsage,
            'tokens_used' => $tokensUsed,
        ]);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => "Kuota AI instansi \"{$tenant->name}\" berhasil diperbarui.",
                'quota' => [
                    'tenant_id' => $quota->tenant_id,
                    'period_month' => $quota->period_month,
                    'monthly_token_limit' => $quota->monthly_token_limit,
                    'tokens_used' => $quota->tokens_used,
                    'remaining_tokens' => $quota->remainingTokens(),
                    'is_enabled' => $quota->is_enabled,
                ],
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Kuota AI instansi \"{$tenant->name}\" periode {$quota->period_month} berhasil diperbarui.",
        ]);

        return to_route('central.ai-quotas.index', [
            'period_month' => $quota->period_month,
        ]);
    }
}
