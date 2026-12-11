<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Services\AI\Contracts\AiDriverInterface;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\Drivers\GeminiAiDriver;
use App\Services\AI\Drivers\MockAiDriver;
use App\Services\AI\Drivers\OpenAiCompatibleAiDriver;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\AI\Exceptions\AiQuotaExceededException;
use Illuminate\Support\Facades\DB;
use Throwable;

class AiGatewayService
{
    private readonly AiDriverInterface $driver;

    public function __construct(?AiDriverInterface $driver = null)
    {
        $this->driver = $driver ?? $this->resolveDriver();
    }

    public function driver(): AiDriverInterface
    {
        return $this->driver;
    }

    public function resolveDriver(?string $driverName = null): AiDriverInterface
    {
        $name = strtolower(trim($driverName ?? (string) config('ai.default', 'mock')));
        $timeout = (int) config('ai.timeout', 30);

        return match ($name) {
            'gemini' => new GeminiAiDriver(
                apiKey: is_string(config('ai.drivers.gemini.api_key')) ? config('ai.drivers.gemini.api_key') : null,
                baseUrl: (string) config('ai.drivers.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'),
                model: (string) config('ai.drivers.gemini.model', 'gemini-3.5-flash-lite'),
                timeoutSeconds: $timeout,
            ),
            'openai_compatible' => new OpenAiCompatibleAiDriver(
                apiKey: is_string(config('ai.drivers.openai_compatible.api_key')) ? config('ai.drivers.openai_compatible.api_key') : null,
                baseUrl: (string) config('ai.drivers.openai_compatible.base_url', 'https://api.openai.com/v1'),
                model: (string) config('ai.drivers.openai_compatible.model', 'gpt-4o-mini'),
                timeoutSeconds: $timeout,
            ),
            'mock' => new MockAiDriver(
                model: (string) config('ai.drivers.mock.model', 'mock-deterministic-v1'),
            ),
            default => throw new AiGatewayException("Driver AI [{$name}] tidak dikenali."),
        };
    }

    public function currentPeriodMonth(): string
    {
        return now()->format('Y-m');
    }

    public function getOrCreateQuota(?string $tenantId = null, ?string $periodMonth = null): AiQuota
    {
        $resolvedTenantId = $this->resolveTenantId($tenantId);
        $resolvedPeriod = $periodMonth ?? $this->currentPeriodMonth();

        return AiQuota::query()->firstOrCreate(
            [
                'tenant_id' => $resolvedTenantId,
                'period_month' => $resolvedPeriod,
            ],
            [
                'monthly_token_limit' => (int) config('ai.default_monthly_token_limit', 500000),
                'tokens_used' => 0,
                'is_enabled' => true,
            ],
        );
    }

    public function checkQuota(?string $tenantId = null, int $estimatedTokens = 1, ?string $periodMonth = null): AiQuota
    {
        $quota = $this->getOrCreateQuota($tenantId, $periodMonth);

        if (! $quota->is_enabled) {
            throw new AiQuotaExceededException('Layanan AI dinonaktifkan untuk instansi ini.');
        }

        if (! $quota->hasAvailableQuota($estimatedTokens)) {
            throw new AiQuotaExceededException('Kuota token AI bulanan instansi telah habis.');
        }

        return $quota;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function generateText(
        string $feature,
        string $prompt,
        ?string $systemPrompt = null,
        ?string $tenantId = null,
        ?int $userId = null,
        array $options = [],
    ): AiResponse {
        return $this->execute(
            feature: $feature,
            tenantId: $tenantId,
            userId: $userId,
            callback: fn (AiDriverInterface $driver): AiResponse => $driver->generateText($prompt, $systemPrompt, $options),
            options: $options,
        );
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $options
     */
    public function generateJson(
        string $feature,
        string $prompt,
        array $schema = [],
        ?string $systemPrompt = null,
        ?string $tenantId = null,
        ?int $userId = null,
        array $options = [],
    ): AiResponse {
        /** @var array<int, string> $requiredKeys */
        $requiredKeys = array_values(array_filter(
            is_array($schema['required'] ?? null) ? $schema['required'] : [],
            static fn (mixed $item): bool => is_string($item) && $item !== '',
        ));

        return $this->execute(
            feature: $feature,
            tenantId: $tenantId,
            userId: $userId,
            callback: fn (AiDriverInterface $driver): AiResponse => $driver->generateJson($prompt, $schema, $systemPrompt, $options),
            requireJson: true,
            requiredKeys: $requiredKeys,
            options: $options,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function analyzeVision(
        string $feature,
        string $prompt,
        string $mimeType,
        string $base64Content,
        ?string $systemPrompt = null,
        ?string $tenantId = null,
        ?int $userId = null,
        array $options = [],
    ): AiResponse {
        $expectJson = (bool) ($options['expect_json'] ?? true);

        /** @var array<int, string> $requiredKeys */
        $requiredKeys = array_values(array_filter(
            is_array($options['required_keys'] ?? null) ? $options['required_keys'] : [],
            static fn (mixed $item): bool => is_string($item) && $item !== '',
        ));

        return $this->execute(
            feature: $feature,
            tenantId: $tenantId,
            userId: $userId,
            callback: fn (AiDriverInterface $driver): AiResponse => $driver->analyzeDocumentOrImage(
                $prompt,
                $mimeType,
                $base64Content,
                $systemPrompt,
                $options,
            ),
            requireJson: $expectJson,
            requiredKeys: $requiredKeys,
            options: $options,
        );
    }

    /**
     * @param  callable(AiDriverInterface): AiResponse  $callback
     * @param  array<int, string>  $requiredKeys
     * @param  array<string, mixed>  $options
     */
    private function execute(
        string $feature,
        ?string $tenantId,
        ?int $userId,
        callable $callback,
        bool $requireJson = false,
        array $requiredKeys = [],
        array $options = [],
    ): AiResponse {
        $this->assertValidFeature($feature);

        $resolvedTenantId = $this->resolveTenantId($tenantId);
        $resolvedUserId = $userId ?? (auth()->check() ? (int) auth()->id() : null);
        $periodMonth = $this->currentPeriodMonth();
        $modelLabel = is_string($options['model'] ?? null) && $options['model'] !== ''
            ? $options['model']
            : $this->driver->defaultModel();

        try {
            $quota = $this->checkQuota($resolvedTenantId, 1, $periodMonth);
        } catch (AiQuotaExceededException $exception) {
            $this->logUsage(
                tenantId: $resolvedTenantId,
                userId: $resolvedUserId,
                feature: $feature,
                model: $modelLabel,
                promptTokens: 0,
                completionTokens: 0,
                latencyMs: 0,
                status: AiUsageLog::STATUS_QUOTA_EXCEEDED,
                errorMessage: $exception->getMessage(),
            );

            throw $exception;
        }

        $startTime = hrtime(true);

        try {
            $response = $callback($this->driver);

            if ($requireJson) {
                $this->assertValidJsonResponse($response, $requiredKeys);
            }

            $latencyMs = $this->calculateLatencyMs($startTime);
            $this->recordSuccess($quota, $resolvedTenantId, $resolvedUserId, $feature, $response, $latencyMs);

            return $response;
        } catch (Throwable $exception) {
            $latencyMs = $this->calculateLatencyMs($startTime);
            $this->logUsage(
                tenantId: $resolvedTenantId,
                userId: $resolvedUserId,
                feature: $feature,
                model: $modelLabel,
                promptTokens: 0,
                completionTokens: 0,
                latencyMs: $latencyMs,
                status: AiUsageLog::STATUS_FAILED,
                errorMessage: $exception->getMessage(),
            );

            if ($exception instanceof AiGatewayException) {
                throw $exception;
            }

            throw new AiGatewayException($exception->getMessage(), previous: $exception);
        }
    }

    private function resolveTenantId(?string $tenantId): string
    {
        if (is_string($tenantId) && $tenantId !== '') {
            return $tenantId;
        }

        $activeKey = tenant()?->getTenantKey();
        if (is_string($activeKey) && $activeKey !== '') {
            return $activeKey;
        }

        throw new AiGatewayException('Konteks tenant aktif diperlukan untuk memanggil AI Gateway.');
    }

    private function assertValidFeature(string $feature): void
    {
        /** @var array<int, string> $allowedFeatures */
        $allowedFeatures = config('ai.features', []);

        if (! in_array($feature, $allowedFeatures, true)) {
            throw new AiGatewayException("Fitur AI [{$feature}] tidak terdaftar.");
        }
    }

    /**
     * @param  array<int, string>  $requiredKeys
     */
    private function assertValidJsonResponse(AiResponse $response, array $requiredKeys): void
    {
        if (! is_array($response->json)) {
            throw new AiGatewayException('Respons AI tidak mengandung payload JSON yang valid.');
        }

        foreach ($requiredKeys as $key) {
            if (! array_key_exists($key, $response->json)) {
                throw new AiGatewayException("Respons JSON AI tidak memiliki field wajib [{$key}].");
            }
        }
    }

    private function calculateLatencyMs(int $startTimeNs): int
    {
        return max(0, (int) round((hrtime(true) - $startTimeNs) / 1_000_000));
    }

    private function recordSuccess(
        AiQuota $quota,
        string $tenantId,
        ?int $userId,
        string $feature,
        AiResponse $response,
        int $latencyMs,
    ): void {
        $centralConnection = (string) config('tenancy.database.central_connection', config('database.default'));

        DB::connection($centralConnection)->transaction(function () use (
            $quota,
            $tenantId,
            $userId,
            $feature,
            $response,
            $latencyMs,
        ): void {
            $totalTokens = $response->totalTokens();
            if ($totalTokens > 0) {
                AiQuota::query()
                    ->whereKey($quota->id)
                    ->increment('tokens_used', $totalTokens);
            }

            $this->logUsage(
                tenantId: $tenantId,
                userId: $userId,
                feature: $feature,
                model: $response->model,
                promptTokens: $response->promptTokens,
                completionTokens: $response->completionTokens,
                latencyMs: $latencyMs,
                status: AiUsageLog::STATUS_SUCCESS,
            );
        });
    }

    private function logUsage(
        string $tenantId,
        ?int $userId,
        string $feature,
        string $model,
        int $promptTokens,
        int $completionTokens,
        int $latencyMs,
        string $status,
        ?string $errorMessage = null,
    ): void {
        AiUsageLog::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'feature' => $feature,
            'model' => $model,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'latency_ms' => $latencyMs,
            'status' => $status,
            'error_message' => $errorMessage,
        ]);
    }
}
