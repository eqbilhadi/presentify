<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\AiUsageLog;
use App\Models\AuditTrail;
use App\Models\User;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\Audit\AuditTrailService;
use Illuminate\Support\Facades\DB;
use Throwable;

class TextToQueryService
{
    public function __construct(
        private readonly AiGatewayService $aiGatewayService,
        private readonly ReadOnlySqlValidator $sqlValidator,
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * Converts a natural-language question into a validated read-only SQL query on the active tenant DB.
     *
     * @return array{
     *     question: string,
     *     sql: string,
     *     explanation: string,
     *     summary: string,
     *     columns: array<int, string>,
     *     rows: array<int, array<string, mixed>>,
     *     row_count: int,
     *     max_rows: int,
     *     execution_ms: int,
     *     model: string,
     * }
     */
    public function executeQuery(string $question, ?User $actorUser = null): array
    {
        if (! tenancy()->initialized) {
            throw new AiGatewayException('Konteks tenant aktif diperlukan untuk menjalankan AI Text-to-Query.');
        }

        $trimmedQuestion = trim($question);
        if ($trimmedQuestion === '') {
            throw new AiGatewayException('Pertanyaan tidak boleh kosong.');
        }

        $driver = DB::connection('tenant')->getDriverName();
        $today = now()->toDateString();

        $systemPrompt = $this->buildSystemPrompt($driver, $today);
        $userPrompt = "Pertanyaan pengguna: {$trimmedQuestion}\n\n"
            .'Hasilkan JSON dengan field: "sql" (1 query SELECT read-only valid) dan "explanation" (penjelasan singkat 1 kalimat dalam bahasa Indonesia).';

        $aiResponse = $this->aiGatewayService->generateJson(
            feature: AiUsageLog::FEATURE_COMMAND_BAR,
            prompt: $userPrompt,
            schema: [
                'required' => ['sql', 'explanation'],
            ],
            systemPrompt: $systemPrompt,
            userId: $actorUser?->id,
            options: [
                'feature' => AiUsageLog::FEATURE_COMMAND_BAR,
                'question' => $trimmedQuestion,
                'sql_dialect' => $driver,
            ],
        );

        $json = $aiResponse->json ?? [];
        $rawSql = is_string($json['sql'] ?? null) ? $json['sql'] : '';
        $explanation = is_string($json['explanation'] ?? null) && trim($json['explanation']) !== ''
            ? trim($json['explanation'])
            : 'Query read-only berhasil dijalankan pada data instansi.';

        $validatedSql = $this->sqlValidator->validateAndSanitize($rawSql);

        $startNs = hrtime(true);

        try {
            $rawRows = DB::connection('tenant')->select($validatedSql);
        } catch (Throwable $exception) {
            throw new AiGatewayException('Eksekusi query pada database tenant gagal: '.$exception->getMessage(), previous: $exception);
        }

        $executionMs = max(0, (int) round((hrtime(true) - $startNs) / 1_000_000));

        /** @var array<int, array<string, mixed>> $rows */
        $rows = array_map(
            static fn (object $row): array => (array) $row,
            array_slice($rawRows, 0, ReadOnlySqlValidator::MAX_ROWS),
        );

        /** @var array<int, string> $columns */
        $columns = $rows !== [] ? array_map('strval', array_keys($rows[0])) : [];
        $rowCount = count($rows);

        $summary = $rowCount === 0
            ? "{$explanation} Tidak ditemukan data yang cocok."
            : sprintf('%s Ditemukan %d baris data%s.', $explanation, $rowCount, $rowCount >= ReadOnlySqlValidator::MAX_ROWS ? ' (dibatasi maksimal '.ReadOnlySqlValidator::MAX_ROWS.' baris)' : '');

        $this->auditTrailService->record(
            action: AuditTrail::ACTION_CREATED,
            auditableType: AiUsageLog::class,
            auditableId: null,
            auditableLabel: 'AI Command Bar (Text-to-Query)',
            summary: "Eksekusi AI Text-to-Query: \"{$trimmedQuestion}\" ({$rowCount} baris).",
            metadata: [
                'event' => 'ai_command_query',
                'question' => $trimmedQuestion,
                'sql' => $validatedSql,
                'row_count' => $rowCount,
                'execution_ms' => $executionMs,
                'model' => $aiResponse->model,
            ],
            actorUser: $actorUser,
        );

        return [
            'question' => $trimmedQuestion,
            'sql' => $validatedSql,
            'explanation' => $explanation,
            'summary' => $summary,
            'columns' => $columns,
            'rows' => $rows,
            'row_count' => $rowCount,
            'max_rows' => ReadOnlySqlValidator::MAX_ROWS,
            'execution_ms' => $executionMs,
            'model' => $aiResponse->model,
        ];
    }

    private function buildSystemPrompt(string $sqlDialect, string $today): string
    {
        return <<<PROMPT
Anda adalah asisten analisis data presensi instansi. Tugas Anda mengubah pertanyaan bahasa natural menjadi tepat 1 query SQL SELECT read-only yang aman.

Aturan ketat:
- Dialek SQL: {$sqlDialect}. Tanggal hari ini: {$today}.
- HANYA boleh 1 statement SELECT. Dilarang INSERT, UPDATE, DELETE, DROP, ALTER, PRAGMA, komentar (-- atau /*), atau titik koma ganda.
- HANYA boleh mengakses 6 tabel tenant berikut (tanpa prefix nama database):
  1. org_units (id, parent_id, path, depth, name, code, leader_member_id, is_active)
  2. org_members (id, unit_id, nip, name, position, status, is_active)
  3. att_attendances (id, member_id, unit_id, policy_id, attendance_date, work_pattern, shift_code, check_in_at, check_out_at, check_in_method, check_out_method, status [present|late|early_leave|absent|leave|holiday], late_minutes, early_leave_minutes, worked_minutes, fraud_score, is_offline_sync)
  4. att_policies (id, name, code, work_pattern [fixed|shift|flexi], unit_id, target_position, priority, is_default, is_active)
  5. att_leave_requests (id, member_id, unit_id, request_type [leave|sick|official_travel|permit], start_date, end_date, total_days, reason, status [draft|pending|approved|rejected|cancelled], submitted_at)
  6. att_overtime_requests (id, member_id, unit_id, overtime_date, start_time, end_time, duration_minutes, approved_minutes, overtime_type [workday|weekend|holiday], status [draft|pending|approved|rejected|cancelled])
- DILARANG mengakses tabel users, sys_*, rbac_*, auth_*, kiosk_*, log_*, atau kolom sensitif seperti device_fingerprint.
- Selalu sertakan LIMIT maksimal 100.
- Jawab hanya dalam format JSON valid dengan key "sql" dan "explanation".
PROMPT;
    }
}
