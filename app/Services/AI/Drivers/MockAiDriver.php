<?php

declare(strict_types=1);

namespace App\Services\AI\Drivers;

use App\Services\AI\Contracts\AiDriverInterface;
use App\Services\AI\Data\AiResponse;
use Closure;

class MockAiDriver implements AiDriverInterface
{
    /** @var (Closure(string, string, array<string, mixed>): AiResponse)|null */
    private static ?Closure $fakeHandler = null;

    public function __construct(
        private readonly string $model = 'mock-deterministic-v1',
    ) {}

    /**
     * @param  (Closure(string, string, array<string, mixed>): AiResponse)|null  $handler
     */
    public static function fake(?Closure $handler): void
    {
        self::$fakeHandler = $handler;
    }

    public static function resetFake(): void
    {
        self::$fakeHandler = null;
    }

    public function driverName(): string
    {
        return 'mock';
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
        if (self::$fakeHandler !== null) {
            return (self::$fakeHandler)('text', $prompt, $options);
        }

        $model = $this->resolveModel($options);
        $text = 'Ringkasan AI (mock): '.mb_substr(trim($prompt), 0, 120);

        return $this->buildResponse($text, null, $model, $prompt, $systemPrompt, $options);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $options
     */
    public function generateJson(string $prompt, array $schema = [], ?string $systemPrompt = null, array $options = []): AiResponse
    {
        if (self::$fakeHandler !== null) {
            return (self::$fakeHandler)('json', $prompt, $options + ['schema' => $schema]);
        }

        $model = $this->resolveModel($options);
        $payload = $this->buildDeterministicJsonPayload($prompt, $schema, $options);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->buildResponse($encoded, $payload, $model, $prompt, $systemPrompt, $options);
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
        if (self::$fakeHandler !== null) {
            return (self::$fakeHandler)('vision', $prompt, $options + [
                'mime_type' => $mimeType,
                'content_length' => strlen($base64Content),
            ]);
        }

        $model = $this->resolveModel($options);
        $expectJson = (bool) ($options['expect_json'] ?? true);

        if (! $expectJson) {
            $text = sprintf('Analisis visual (%s, %d bytes): %s', $mimeType, strlen($base64Content), mb_substr(trim($prompt), 0, 80));

            return $this->buildResponse($text, null, $model, $prompt, $systemPrompt, $options);
        }

        $feature = is_string($options['feature'] ?? null) ? $options['feature'] : null;

        if ($feature === 'fraud_scoring') {
            $payload = [
                'status' => 'ok',
                'mime_type' => $mimeType,
                'content_bytes' => strlen($base64Content),
                'confidence' => 0.92,
                'screen_moire_detected' => false,
                'screen_moire_score' => 6,
                'scene_mismatch_detected' => false,
                'scene_mismatch_score' => 5,
                'summary' => 'Tidak ditemukan indikasi pantulan layar atau anomali latar belakang pada foto.',
            ];
        } elseif ($feature === 'ocr_document') {
            $requestTypeHint = is_string($options['request_type'] ?? null) ? $options['request_type'] : 'sick';
            $startHint = is_string($options['expected_start_date'] ?? null) && $options['expected_start_date'] !== ''
                ? $options['expected_start_date']
                : now()->toDateString();
            $endHint = is_string($options['expected_end_date'] ?? null) && $options['expected_end_date'] !== ''
                ? $options['expected_end_date']
                : $startHint;

            $documentType = match ($requestTypeHint) {
                'official_travel' => 'official_travel_order',
                'leave' => 'leave_letter',
                'permit' => 'permit_letter',
                default => 'sick_letter',
            };

            $issuerName = match ($requestTypeHint) {
                'official_travel' => 'Sekretariat Instansi',
                'leave' => 'Bagian Kepegawaian',
                'permit' => 'Pimpinan Unit Kerja',
                default => 'RSUD Harapan Bangsa',
            };

            $summaryReason = match ($requestTypeHint) {
                'official_travel' => 'Penugasan dinas luar sesuai surat perintah tugas.',
                'leave' => 'Permohonan cuti pegawai sesuai surat keterangan.',
                'permit' => 'Izin keperluan penting sesuai surat keterangan.',
                default => 'Istirahat medis sesuai surat keterangan dokter.',
            };

            $payload = [
                'document_type' => $documentType,
                'document_number' => 'SK-'.now()->format('Ymd').'-001',
                'issuer_name' => $issuerName,
                'extracted_start_date' => $startHint,
                'extracted_end_date' => $endHint,
                'patient_or_employee_name' => is_string($options['member_name'] ?? null) && $options['member_name'] !== ''
                    ? $options['member_name']
                    : 'Pegawai Pemohon',
                'summary_reason' => $summaryReason,
                'confidence' => 0.94,
            ];
        } else {
            $payload = [
                'status' => 'ok',
                'mime_type' => $mimeType,
                'content_bytes' => strlen($base64Content),
                'confidence' => 0.92,
                'summary' => 'Analisis visual deterministik selesai.',
            ];
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->buildResponse($encoded, $payload, $model, $prompt, $systemPrompt, $options);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveModel(array $options): string
    {
        $override = $options['model'] ?? null;

        return is_string($override) && $override !== '' ? $override : $this->model;
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, mixed>  $options
     */
    private function buildResponse(
        string $text,
        ?array $json,
        string $model,
        string $prompt,
        ?string $systemPrompt,
        array $options,
    ): AiResponse {
        $combinedPrompt = $prompt.($systemPrompt ?? '');
        $promptTokens = is_int($options['mock_prompt_tokens'] ?? null)
            ? max(1, $options['mock_prompt_tokens'])
            : max(10, (int) ceil(mb_strlen($combinedPrompt) / 4));

        $completionTokens = is_int($options['mock_completion_tokens'] ?? null)
            ? max(1, $options['mock_completion_tokens'])
            : max(8, (int) ceil(mb_strlen($text) / 4));

        return new AiResponse(
            text: $text,
            json: $json,
            model: $model,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
        );
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function buildDeterministicJsonPayload(string $prompt, array $schema, array $options): array
    {
        $payload = [
            'status' => 'ok',
            'summary' => 'Respons JSON deterministik untuk: '.mb_substr(trim($prompt), 0, 80),
        ];

        $required = $schema['required'] ?? [];
        if (is_array($required)) {
            foreach ($required as $key) {
                if (is_string($key) && ! array_key_exists($key, $payload)) {
                    $payload[$key] = $options['mock_defaults'][$key] ?? 'mock_'.$key;
                }
            }
        }

        return $payload;
    }
}
