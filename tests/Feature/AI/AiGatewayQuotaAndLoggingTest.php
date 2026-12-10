<?php

declare(strict_types=1);

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AI\AiGatewayService;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\Drivers\MockAiDriver;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\AI\Exceptions\AiQuotaExceededException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    MockAiDriver::resetFake();

    if (tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');

    foreach ($createdTenants as $tenant) {
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

/**
 * @param  array<int, Tenant>  $createdTenants
 */
function createAiTestTenant(array &$createdTenants, string $prefix = 'ai'): Tenant
{
    $slug = $prefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

it('creates tenant quota automatically, tracks token usage, and logs to central db even inside tenant context', function () use (&$createdTenants): void {
    $tenant = createAiTestTenant($createdTenants, 'aia');
    $user = User::factory()->create();

    tenancy()->initialize($tenant);

    $gateway = app(AiGatewayService::class);
    $response = $gateway->generateText(
        feature: AiUsageLog::FEATURE_COMMAND_BAR,
        prompt: 'Tampilkan ringkasan kehadiran unit IT hari ini',
        userId: $user->id,
        options: [
            'mock_prompt_tokens' => 30,
            'mock_completion_tokens' => 20,
        ],
    );

    expect($response->totalTokens())->toBe(50);

    $quota = AiQuota::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_month', now()->format('Y-m'))
        ->first();

    expect($quota)->not->toBeNull()
        ->and($quota->tokens_used)->toBe(50)
        ->and($quota->is_enabled)->toBeTrue();

    $log = AiUsageLog::query()
        ->where('tenant_id', $tenant->id)
        ->latest('id')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($user->id)
        ->and($log->feature)->toBe(AiUsageLog::FEATURE_COMMAND_BAR)
        ->and($log->prompt_tokens)->toBe(30)
        ->and($log->completion_tokens)->toBe(20)
        ->and($log->status)->toBe(AiUsageLog::STATUS_SUCCESS)
        ->and($log->error_message)->toBeNull();
});

it('enforces monthly token quota and isolates quotas between tenants', function () use (&$createdTenants): void {
    $tenantA = createAiTestTenant($createdTenants, 'aib');
    $tenantB = createAiTestTenant($createdTenants, 'aic');
    $period = now()->format('Y-m');

    AiQuota::query()->create([
        'tenant_id' => $tenantA->id,
        'period_month' => $period,
        'monthly_token_limit' => 100,
        'tokens_used' => 100,
        'is_enabled' => true,
    ]);

    AiQuota::query()->create([
        'tenant_id' => $tenantB->id,
        'period_month' => $period,
        'monthly_token_limit' => 1000,
        'tokens_used' => 0,
        'is_enabled' => true,
    ]);

    $gateway = app(AiGatewayService::class);

    expect(fn () => $gateway->generateJson(
        feature: AiUsageLog::FEATURE_POLICY_DRAFT,
        prompt: 'Buat aturan jam kerja 08:00-17:00',
        tenantId: $tenantA->id,
    ))->toThrow(AiQuotaExceededException::class, 'Kuota token AI bulanan instansi telah habis.');

    $quotaLog = AiUsageLog::query()
        ->where('tenant_id', $tenantA->id)
        ->latest('id')
        ->first();

    expect($quotaLog)->not->toBeNull()
        ->and($quotaLog->status)->toBe(AiUsageLog::STATUS_QUOTA_EXCEEDED);

    $responseB = $gateway->generateJson(
        feature: AiUsageLog::FEATURE_POLICY_DRAFT,
        prompt: 'Buat aturan jam kerja 08:00-17:00',
        schema: ['required' => ['name', 'work_pattern']],
        tenantId: $tenantB->id,
        options: [
            'mock_prompt_tokens' => 40,
            'mock_completion_tokens' => 25,
        ],
    );

    expect($responseB->json)->toHaveKeys(['name', 'work_pattern']);

    $quotaB = AiQuota::query()
        ->where('tenant_id', $tenantB->id)
        ->where('period_month', $period)
        ->firstOrFail();

    expect($quotaB->tokens_used)->toBe(65);
});

it('rejects disabled tenant ai quota and logs failed json schema validation without consuming tokens', function () use (&$createdTenants): void {
    $tenant = createAiTestTenant($createdTenants, 'aid');
    $period = now()->format('Y-m');

    $quota = AiQuota::query()->create([
        'tenant_id' => $tenant->id,
        'period_month' => $period,
        'monthly_token_limit' => 5000,
        'tokens_used' => 10,
        'is_enabled' => false,
    ]);

    $gateway = app(AiGatewayService::class);

    expect(fn () => $gateway->generateText(
        feature: AiUsageLog::FEATURE_COMMAND_BAR,
        prompt: 'Cek status',
        tenantId: $tenant->id,
    ))->toThrow(AiQuotaExceededException::class, 'dinonaktifkan');

    $quota->update(['is_enabled' => true]);

    MockAiDriver::fake(fn (): AiResponse => new AiResponse(
        text: '{"incomplete":true}',
        json: ['incomplete' => true],
        model: 'mock-fake',
        promptTokens: 15,
        completionTokens: 10,
    ));

    expect(fn () => $gateway->generateJson(
        feature: AiUsageLog::FEATURE_OCR_DOCUMENT,
        prompt: 'Ekstrak surat',
        schema: ['required' => ['document_type']],
        tenantId: $tenant->id,
    ))->toThrow(AiGatewayException::class, 'document_type');

    $quota->refresh();
    expect($quota->tokens_used)->toBe(10);

    $failedLog = AiUsageLog::query()
        ->where('tenant_id', $tenant->id)
        ->where('status', AiUsageLog::STATUS_FAILED)
        ->latest('id')
        ->first();

    expect($failedLog)->not->toBeNull()
        ->and($failedLog->feature)->toBe(AiUsageLog::FEATURE_OCR_DOCUMENT)
        ->and($failedLog->error_message)->toContain('document_type');
});

it('executes vision analysis and records usage in central logs', function () use (&$createdTenants): void {
    $tenant = createAiTestTenant($createdTenants, 'aie');
    $gateway = app(AiGatewayService::class);

    $response = $gateway->analyzeVision(
        feature: AiUsageLog::FEATURE_FRAUD_SCORING,
        prompt: 'Deteksi pantulan layar pada foto presensi',
        mimeType: 'image/webp',
        base64Content: base64_encode('sample-webp-payload'),
        tenantId: $tenant->id,
        options: [
            'mock_prompt_tokens' => 80,
            'mock_completion_tokens' => 35,
        ],
    );

    expect($response->json)->toBeArray()
        ->and($response->json['status'] ?? null)->toBe('ok');

    $quota = AiQuota::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_month', now()->format('Y-m'))
        ->firstOrFail();

    expect($quota->tokens_used)->toBe(115);
});
