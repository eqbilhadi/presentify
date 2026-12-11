<?php

declare(strict_types=1);

namespace App\Services\AI\Drivers;

use App\Services\AI\Contracts\AiDriverInterface;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\Exceptions\AiGatewayException;
use Illuminate\Support\Facades\Http;

class OpenAiCompatibleAiDriver implements AiDriverInterface
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $baseUrl,
        private readonly string $model,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function driverName(): string
    {
        return 'openai_compatible';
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
        return $this->sendChatCompletionRequest(
            userContent: $prompt,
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
        return $this->sendChatCompletionRequest(
            userContent: $prompt,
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
        $content = [
            ['type' => 'text', 'text' => $prompt],
            [
                'type' => 'image_url',
                'image_url' => [
                    'url' => "data:{$mimeType};base64,{$base64Content}",
                ],
            ],
        ];

        return $this->sendChatCompletionRequest(
            userContent: $content,
            systemPrompt: $systemPrompt,
            expectJson: (bool) ($options['expect_json'] ?? true),
            options: $options,
        );
    }

    /**
     * @param  string|array<int, array<string, mixed>>  $userContent
     * @param  array<string, mixed>  $options
     */
    private function sendChatCompletionRequest(
        string|array $userContent,
        ?string $systemPrompt,
        bool $expectJson,
        array $options,
    ): AiResponse {
        if (! is_string($this->apiKey) || trim($this->apiKey) === '') {
            throw new AiGatewayException('Konfigurasi OPENAI_API_KEY belum diisi.');
        }

        $overrideModel = $options['model'] ?? null;
        $model = is_string($overrideModel) && $overrideModel !== '' ? $overrideModel : $this->model;

        $messages = [];
        if ($systemPrompt !== null && trim($systemPrompt) !== '') {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
        }
        $messages[] = ['role' => 'user', 'content' => $userContent];

        $body = [
            'model' => $model,
            'messages' => $messages,
        ];

        if ($expectJson) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $url = rtrim($this->baseUrl, '/').'/chat/completions';

        $response = Http::timeout($this->timeoutSeconds)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->post($url, $body);

        if ($response->failed()) {
            $apiMessage = data_get($response->json(), 'error.message');
            $suffix = is_string($apiMessage) && trim($apiMessage) !== ''
                ? ': '.trim($apiMessage)
                : '';

            throw new AiGatewayException('Permintaan ke OpenAI-compatible API gagal: HTTP '.$response->status().$suffix);
        }

        /** @var array<string, mixed> $data */
        $data = $response->json() ?? [];
        $text = data_get($data, 'choices.0.message.content');
        if (! is_string($text)) {
            throw new AiGatewayException('Respons OpenAI-compatible API tidak memuat konten teks yang valid.');
        }

        $decoded = null;
        if ($expectJson) {
            $parsed = json_decode($text, true);
            if (! is_array($parsed)) {
                throw new AiGatewayException('Respons OpenAI-compatible API bukan JSON valid.');
            }
            $decoded = $parsed;
        }

        $promptTokens = (int) data_get($data, 'usage.prompt_tokens', 0);
        $completionTokens = (int) data_get($data, 'usage.completion_tokens', 0);

        return new AiResponse(
            text: $text,
            json: $decoded,
            model: $model,
            promptTokens: max(0, $promptTokens),
            completionTokens: max(0, $completionTokens),
        );
    }
}
