<?php

declare(strict_types=1);

namespace App\Services\AI\Drivers;

use App\Services\AI\Contracts\AiDriverInterface;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\Exceptions\AiGatewayException;
use Illuminate\Support\Facades\Http;

class GeminiAiDriver implements AiDriverInterface
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $baseUrl,
        private readonly string $model,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function driverName(): string
    {
        return 'gemini';
    }

    public function defaultModel(): string
    {
        return $this->model;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function generateText(string $prompt, ?string $systemPrompt = null, array $options = []): AiResponse
    {
        return $this->sendGenerateContentRequest(
            parts: [['text' => $prompt]],
            systemPrompt: $systemPrompt,
            expectJson: false,
            options: $options,
        );
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $options
     */
    public function generateJson(string $prompt, array $schema = [], ?string $systemPrompt = null, array $options = []): AiResponse
    {
        return $this->sendGenerateContentRequest(
            parts: [['text' => $prompt]],
            systemPrompt: $systemPrompt,
            expectJson: true,
            options: $options,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function analyzeDocumentOrImage(
        string $prompt,
        string $mimeType,
        string $base64Content,
        ?string $systemPrompt = null,
        array $options = [],
    ): AiResponse {
        return $this->sendGenerateContentRequest(
            parts: [
                ['text' => $prompt],
                [
                    'inlineData' => [
                        'mimeType' => $mimeType,
                        'data' => $base64Content,
                    ],
                ],
            ],
            systemPrompt: $systemPrompt,
            expectJson: (bool) ($options['expect_json'] ?? true),
            options: $options,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     * @param  array<string, mixed>  $options
     */
    private function sendGenerateContentRequest(
        array $parts,
        ?string $systemPrompt,
        bool $expectJson,
        array $options,
    ): AiResponse {
        if (! is_string($this->apiKey) || trim($this->apiKey) === '') {
            throw new AiGatewayException('Konfigurasi GEMINI_API_KEY belum diisi.');
        }

        $overrideModel = $options['model'] ?? null;
        $model = is_string($overrideModel) && $overrideModel !== '' ? $overrideModel : $this->model;

        $body = [
            'contents' => [
                ['parts' => $parts],
            ],
        ];

        if ($systemPrompt !== null && trim($systemPrompt) !== '') {
            $body['systemInstruction'] = [
                'parts' => [['text' => $systemPrompt]],
            ];
        }

        if ($expectJson) {
            $body['generationConfig'] = [
                'responseMimeType' => 'application/json',
            ];
        }

        $url = rtrim($this->baseUrl, '/')."/models/{$model}:generateContent?key={$this->apiKey}";

        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->post($url, $body);

        if ($response->failed()) {
            $apiMessage = data_get($response->json(), 'error.message');
            $suffix = is_string($apiMessage) && trim($apiMessage) !== ''
                ? ': '.trim($apiMessage)
                : '';

            throw new AiGatewayException('Permintaan ke Gemini API gagal: HTTP '.$response->status().$suffix);
        }

        /** @var array<string, mixed> $data */
        $data = $response->json() ?? [];
        $text = data_get($data, 'candidates.0.content.parts.0.text');
        if (! is_string($text)) {
            throw new AiGatewayException('Respons Gemini API tidak memuat teks kandidat yang valid.');
        }

        $decoded = null;
        if ($expectJson) {
            $parsed = json_decode($text, true);
            if (! is_array($parsed)) {
                throw new AiGatewayException('Respons Gemini API bukan JSON valid.');
            }
            $decoded = $parsed;
        }

        $promptTokens = (int) data_get($data, 'usageMetadata.promptTokenCount', 0);
        $completionTokens = (int) data_get($data, 'usageMetadata.candidatesTokenCount', 0);

        return new AiResponse(
            text: $text,
            json: $decoded,
            model: $model,
            promptTokens: max(0, $promptTokens),
            completionTokens: max(0, $completionTokens),
        );
    }
}
