<?php

declare(strict_types=1);

namespace App\Services\AI\Contracts;

use App\Services\AI\Data\AiResponse;

interface AiDriverInterface
{
    public function driverName(): string;

    public function defaultModel(): string;

    /**
     * @param  array<string, mixed>  $options
     */
    public function generateText(string $prompt, ?string $systemPrompt = null, array $options = []): AiResponse;

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $options
     */
    public function generateJson(string $prompt, array $schema = [], ?string $systemPrompt = null, array $options = []): AiResponse;

    /**
     * @param  array<string, mixed>  $options
     */
    public function analyzeDocumentOrImage(
        string $prompt,
        string $mimeType,
        string $base64Content,
        ?string $systemPrompt = null,
        array $options = [],
    ): AiResponse;
}
