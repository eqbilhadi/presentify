<?php

declare(strict_types=1);

namespace App\Services\AI\Data;

readonly class AiResponse
{
    /**
     * @param  array<string, mixed>|null  $json
     */
    public function __construct(
        public string $text,
        public ?array $json,
        public string $model,
        public int $promptTokens,
        public int $completionTokens,
    ) {}

    public function totalTokens(): int
    {
        return $this->promptTokens + $this->completionTokens;
    }
}
