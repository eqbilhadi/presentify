<?php

declare(strict_types=1);

use App\Services\AI\AiGatewayService;
use App\Services\AI\Drivers\GeminiAiDriver;
use App\Services\AI\Drivers\MockAiDriver;
use App\Services\AI\Drivers\OpenAiCompatibleAiDriver;
use App\Services\AI\Exceptions\AiGatewayException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

afterEach(function (): void {
    MockAiDriver::resetFake();
});

it('resolves configured ai drivers and rejects unknown drivers', function (): void {
    $gateway = new AiGatewayService;

    expect($gateway->resolveDriver('mock'))->toBeInstanceOf(MockAiDriver::class)
        ->and($gateway->resolveDriver('gemini'))->toBeInstanceOf(GeminiAiDriver::class)
        ->and($gateway->resolveDriver('openai_compatible'))->toBeInstanceOf(OpenAiCompatibleAiDriver::class);

    expect(fn () => $gateway->resolveDriver('unknown_provider'))
        ->toThrow(AiGatewayException::class, 'Driver AI [unknown_provider] tidak dikenali.');
});

it('generates deterministic text, json, and vision responses via mock driver', function (): void {
    $driver = new MockAiDriver('mock-test-v1');

    $textResponse = $driver->generateText('Ringkas presensi hari ini');
    expect($textResponse->model)->toBe('mock-test-v1')
        ->and($textResponse->text)->toContain('Ringkas presensi hari ini')
        ->and($textResponse->totalTokens())->toBeGreaterThan(0);

    $jsonResponse = $driver->generateJson('Buat draf policy', [
        'required' => ['name', 'work_pattern'],
    ]);
    expect($jsonResponse->json)->toBeArray()
        ->and($jsonResponse->json)->toHaveKeys(['status', 'summary', 'name', 'work_pattern']);

    $visionResponse = $driver->analyzeDocumentOrImage(
        prompt: 'Periksa foto selfie',
        mimeType: 'image/jpeg',
        base64Content: base64_encode('fake-image-bytes'),
    );
    expect($visionResponse->json)->toBeArray()
        ->and($visionResponse->json['mime_type'] ?? null)->toBe('image/jpeg')
        ->and($visionResponse->json['status'] ?? null)->toBe('ok');
});

it('parses gemini api responses and fails cleanly when api key is missing', function (): void {
    $unconfigured = new GeminiAiDriver(
        apiKey: null,
        baseUrl: 'https://generativelanguage.googleapis.com/v1beta',
        model: 'gemini-2.5-flash',
    );

    expect(fn () => $unconfigured->generateText('Halo'))
        ->toThrow(AiGatewayException::class, 'GEMINI_API_KEY');

    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => '{"risk_score":15,"summary":"Normal"}'],
                        ],
                    ],
                ],
            ],
            'usageMetadata' => [
                'promptTokenCount' => 42,
                'candidatesTokenCount' => 18,
            ],
        ], 200),
    ]);

    $driver = new GeminiAiDriver(
        apiKey: 'test-gemini-key',
        baseUrl: 'https://generativelanguage.googleapis.com/v1beta',
        model: 'gemini-2.5-flash',
    );

    $response = $driver->generateJson('Analisis risiko');

    expect($response->json)->toBe(['risk_score' => 15, 'summary' => 'Normal'])
        ->and($response->promptTokens)->toBe(42)
        ->and($response->completionTokens)->toBe(18)
        ->and($response->totalTokens())->toBe(60);
});

it('parses openai compatible api responses and handles http errors', function (): void {
    Http::fake([
        'https://api.openai.com/*' => Http::sequence()
            ->push([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Ringkasan kehadiran selesai.',
                        ],
                    ],
                ],
                'usage' => [
                    'prompt_tokens' => 25,
                    'completion_tokens' => 12,
                ],
            ], 200)
            ->push(['error' => 'Unauthorized'], 401),
    ]);

    $driver = new OpenAiCompatibleAiDriver(
        apiKey: 'test-openai-key',
        baseUrl: 'https://api.openai.com/v1',
        model: 'gpt-4o-mini',
    );

    $response = $driver->generateText('Buat ringkasan');

    expect($response->text)->toBe('Ringkasan kehadiran selesai.')
        ->and($response->promptTokens)->toBe(25)
        ->and($response->completionTokens)->toBe(12);

    expect(fn () => $driver->generateText('Buat ringkasan'))
        ->toThrow(AiGatewayException::class, 'HTTP 401');
});
