<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\AI;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\AI\CommandPolicyDraftRequest;
use App\Http\Requests\Tenant\AI\CommandQueryRequest;
use App\Models\User;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\AI\Exceptions\AiQuotaExceededException;
use App\Services\AI\Exceptions\InvalidAiSqlException;
use App\Services\AI\TextToPolicyService;
use App\Services\AI\TextToQueryService;
use Illuminate\Http\JsonResponse;

class CommandBarController extends Controller
{
    public function __construct(
        private readonly TextToQueryService $textToQueryService,
        private readonly TextToPolicyService $textToPolicyService,
    ) {}

    public function query(CommandQueryRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{question: string} $validated */
        $validated = $request->validated();

        try {
            $result = $this->textToQueryService->executeQuery(
                question: $validated['question'],
                actorUser: $user,
            );

            return response()->json($result);
        } catch (AiQuotaExceededException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 429);
        } catch (InvalidAiSqlException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        } catch (AiGatewayException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function policyDraft(CommandPolicyDraftRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{instruction: string} $validated */
        $validated = $request->validated();

        try {
            $result = $this->textToPolicyService->generateDraft(
                instruction: $validated['instruction'],
                actorUser: $user,
            );

            return response()->json($result);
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
}
