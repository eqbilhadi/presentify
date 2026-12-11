<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\AiUsageLog;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\AI\Exceptions\AiQuotaExceededException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class DocumentOcrService
{
    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    public function __construct(
        private readonly AiGatewayService $aiGatewayService,
    ) {}

    public function storeAttachment(
        UploadedFile $file,
        Member $member,
        ?CarbonInterface $at = null,
    ): string {
        $timestamp = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $extension = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?? 'pdf'));
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            $extension = 'pdf';
        }

        $directory = sprintf('leave-attachments/%s/%d', $timestamp->format('Y/m'), $member->id);
        $filename = sprintf('doc-%s.%s', strtolower((string) Str::ulid()), $extension);

        $path = $file->storeAs($directory, $filename, 'local');

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages([
                'attachment' => 'Gagal menyimpan lampiran surat ke penyimpanan tenant.',
            ]);
        }

        return $path;
    }

    /**
     * Extracts structured OCR metadata directly from an uploaded file for live form auto-fill.
     *
     * @return array<string, mixed>
     */
    public function previewUploadedDocument(
        UploadedFile $file,
        ?string $expectedStartDate = null,
        ?string $expectedEndDate = null,
        ?string $requestType = null,
        ?string $memberName = null,
        ?int $actorUserId = null,
        ?CarbonInterface $at = null,
    ): array {
        $realPath = $file->getRealPath();
        $bytes = is_string($realPath) && is_file($realPath) ? file_get_contents($realPath) : false;

        if (! is_string($bytes) || $bytes === '') {
            throw ValidationException::withMessages([
                'attachment' => 'Berkas lampiran kosong atau tidak dapat dibaca.',
            ]);
        }

        $mimeType = $this->resolveMimeType(
            $file->getMimeType(),
            $file->getClientOriginalExtension() ?: ($file->guessExtension() ?? ''),
        );

        return $this->extractFromBytes(
            bytes: $bytes,
            mimeType: $mimeType,
            expectedStartDate: $expectedStartDate,
            expectedEndDate: $expectedEndDate,
            requestType: $requestType,
            memberName: $memberName,
            actorUserId: $actorUserId,
            at: $at,
        );
    }

    /**
     * Processes the stored tenant attachment of a submitted LeaveRequest and writes ocr_payload.
     */
    public function processLeaveRequest(
        LeaveRequest $leaveRequest,
        ?int $actorUserId = null,
        ?CarbonInterface $at = null,
    ): LeaveRequest {
        $attachmentPath = $leaveRequest->attachment_path;
        if (! is_string($attachmentPath) || trim($attachmentPath) === '') {
            return $leaveRequest;
        }

        $processedAt = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        if (! Storage::disk('local')->exists($attachmentPath)) {
            return $this->persistOcrPayload($leaveRequest, [
                'status' => 'failed',
                'error' => 'Berkas lampiran surat tidak ditemukan di penyimpanan tenant.',
                'date_mismatch' => false,
                'date_mismatch_reason' => null,
                'processed_at' => $processedAt->toIso8601String(),
            ]);
        }

        $bytes = Storage::disk('local')->get($attachmentPath);
        if (! is_string($bytes) || $bytes === '') {
            return $this->persistOcrPayload($leaveRequest, [
                'status' => 'failed',
                'error' => 'Berkas lampiran surat kosong.',
                'date_mismatch' => false,
                'date_mismatch_reason' => null,
                'processed_at' => $processedAt->toIso8601String(),
            ]);
        }

        $leaveRequest->loadMissing('member:id,name');
        $mimeType = $this->resolveMimeType(null, pathinfo($attachmentPath, PATHINFO_EXTENSION));

        try {
            $payload = $this->extractFromBytes(
                bytes: $bytes,
                mimeType: $mimeType,
                expectedStartDate: $leaveRequest->start_date->toDateString(),
                expectedEndDate: $leaveRequest->end_date->toDateString(),
                requestType: $leaveRequest->request_type,
                memberName: $leaveRequest->member->name,
                actorUserId: $actorUserId,
                at: $processedAt,
            );
        } catch (AiQuotaExceededException|AiGatewayException $exception) {
            $payload = [
                'status' => 'failed',
                'error' => $exception->getMessage(),
                'date_mismatch' => false,
                'date_mismatch_reason' => null,
                'processed_at' => $processedAt->toIso8601String(),
            ];
        }

        return $this->persistOcrPayload($leaveRequest, $payload);
    }

    /**
     * Evaluates whether extracted document dates conflict with the requested leave date range.
     *
     * @return array{date_mismatch: bool, reason: string|null}
     */
    public function evaluateDateMismatch(
        ?string $extractedStartDate,
        ?string $extractedEndDate,
        ?string $expectedStartDate,
        ?string $expectedEndDate,
    ): array {
        $normExtractedStart = $this->normalizeIsoDate($extractedStartDate);
        $normExtractedEnd = $this->normalizeIsoDate($extractedEndDate) ?? $normExtractedStart;
        $normExpectedStart = $this->normalizeIsoDate($expectedStartDate);
        $normExpectedEnd = $this->normalizeIsoDate($expectedEndDate) ?? $normExpectedStart;

        if ($normExtractedStart === null || $normExpectedStart === null) {
            return [
                'date_mismatch' => false,
                'reason' => null,
            ];
        }

        if ($normExtractedStart !== $normExpectedStart || $normExtractedEnd !== $normExpectedEnd) {
            $extractedLabel = $normExtractedEnd !== null && $normExtractedEnd !== $normExtractedStart
                ? "{$normExtractedStart} s.d. {$normExtractedEnd}"
                : $normExtractedStart;
            $expectedLabel = $normExpectedEnd !== null && $normExpectedEnd !== $normExpectedStart
                ? "{$normExpectedStart} s.d. {$normExpectedEnd}"
                : $normExpectedStart;

            return [
                'date_mismatch' => true,
                'reason' => "Tanggal pada surat ({$extractedLabel}) tidak cocok dengan rentang pengajuan ({$expectedLabel}).",
            ];
        }

        return [
            'date_mismatch' => false,
            'reason' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFromBytes(
        string $bytes,
        string $mimeType,
        ?string $expectedStartDate,
        ?string $expectedEndDate,
        ?string $requestType,
        ?string $memberName,
        ?int $actorUserId,
        ?CarbonInterface $at,
    ): array {
        $processedAt = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        $prompt = 'Ekstrak informasi penting dari dokumen surat izin, surat dokter, atau Surat Perintah Tugas (SPT) ini. '
            .'Kembalikan JSON valid dengan field: '
            .'document_type (sick_letter | official_travel_order | leave_letter | permit_letter | other), '
            .'document_number (string atau null), '
            .'issuer_name (nama instansi/klinik/dokter penerbit atau null), '
            .'extracted_start_date (format YYYY-MM-DD atau null), '
            .'extracted_end_date (format YYYY-MM-DD atau null), '
            .'patient_or_employee_name (string atau null), '
            .'summary_reason (ringkasan singkat alasan/keperluan dalam bahasa Indonesia), '
            .'confidence (angka 0 sampai 1).';

        $response = $this->aiGatewayService->analyzeVision(
            feature: AiUsageLog::FEATURE_OCR_DOCUMENT,
            prompt: $prompt,
            mimeType: $mimeType,
            base64Content: base64_encode($bytes),
            systemPrompt: 'Anda adalah sistem OCR dokumen kepegawaian. Jawab hanya dalam format JSON valid tanpa markdown.',
            userId: $actorUserId,
            options: [
                'feature' => AiUsageLog::FEATURE_OCR_DOCUMENT,
                'request_type' => $requestType,
                'expected_start_date' => $expectedStartDate,
                'expected_end_date' => $expectedEndDate,
                'member_name' => $memberName,
                'expect_json' => true,
                'required_keys' => [
                    'document_type',
                    'confidence',
                ],
            ],
        );

        $json = $response->json ?? [];

        $documentType = $this->normalizeDocumentType($json['document_type'] ?? null);
        $extractedStartDate = $this->normalizeIsoDate($json['extracted_start_date'] ?? null);
        $extractedEndDate = $this->normalizeIsoDate($json['extracted_end_date'] ?? null) ?? $extractedStartDate;
        $confidence = is_numeric($json['confidence'] ?? null)
            ? round(min(1.0, max(0.0, (float) $json['confidence'])), 2)
            : 0.0;

        $mismatch = $this->evaluateDateMismatch(
            extractedStartDate: $extractedStartDate,
            extractedEndDate: $extractedEndDate,
            expectedStartDate: $expectedStartDate,
            expectedEndDate: $expectedEndDate,
        );

        return [
            'status' => 'completed',
            'document_type' => $documentType,
            'suggested_request_type' => $this->mapDocumentTypeToRequestType($documentType),
            'document_number' => $this->normalizeNullableString($json['document_number'] ?? null),
            'issuer_name' => $this->normalizeNullableString($json['issuer_name'] ?? null),
            'extracted_start_date' => $extractedStartDate,
            'extracted_end_date' => $extractedEndDate,
            'patient_or_employee_name' => $this->normalizeNullableString($json['patient_or_employee_name'] ?? null),
            'summary_reason' => $this->normalizeNullableString($json['summary_reason'] ?? null),
            'confidence' => $confidence,
            'date_mismatch' => $mismatch['date_mismatch'],
            'date_mismatch_reason' => $mismatch['reason'],
            'model_name' => $response->model,
            'processed_at' => $processedAt->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function persistOcrPayload(LeaveRequest $leaveRequest, array $payload): LeaveRequest
    {
        LeaveRequest::withoutAuditing(function () use ($leaveRequest, $payload): void {
            $leaveRequest->update([
                'ocr_payload' => $payload,
            ]);
        });

        return $leaveRequest->refresh();
    }

    private function normalizeDocumentType(mixed $value): string
    {
        $normalized = is_string($value) ? strtolower(trim($value)) : '';
        $allowed = ['sick_letter', 'official_travel_order', 'leave_letter', 'permit_letter', 'other'];

        return in_array($normalized, $allowed, true) ? $normalized : 'other';
    }

    private function mapDocumentTypeToRequestType(string $documentType): string
    {
        return match ($documentType) {
            'sick_letter' => LeaveRequest::TYPE_SICK,
            'official_travel_order' => LeaveRequest::TYPE_OFFICIAL_TRAVEL,
            'leave_letter' => LeaveRequest::TYPE_LEAVE,
            default => LeaveRequest::TYPE_PERMIT,
        };
    }

    private function normalizeIsoDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function resolveMimeType(?string $detectedMime, string $extension): string
    {
        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'application/pdf',
        ];

        if (is_string($detectedMime) && in_array(strtolower($detectedMime), $allowedMimes, true)) {
            return strtolower($detectedMime);
        }

        return match (strtolower($extension)) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            default => 'image/jpeg',
        };
    }
}
