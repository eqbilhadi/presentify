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
        $feature = is_string($options['feature'] ?? null) ? $options['feature'] : null;

        if ($feature === 'command_bar') {
            return $this->buildCommandBarSqlPayload($prompt, $options);
        }

        if ($feature === 'policy_draft') {
            return $this->buildPolicyDraftPayload($prompt, $options);
        }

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

    /**
     * @param  array<string, mixed>  $options
     * @return array{sql: string, explanation: string}
     */
    private function buildCommandBarSqlPayload(string $prompt, array $options): array
    {
        $question = strtolower(is_string($options['question'] ?? null) ? $options['question'] : $prompt);

        if (str_contains($question, 'terlambat') || str_contains($question, 'telat') || str_contains($question, 'late')) {
            return [
                'sql' => "SELECT m.name AS nama_pegawai, u.name AS unit_kerja, a.attendance_date AS tanggal, a.late_minutes AS telat_menit FROM att_attendances a INNER JOIN org_members m ON m.id = a.member_id LEFT JOIN org_units u ON u.id = a.unit_id WHERE a.status = 'late' ORDER BY a.attendance_date DESC, a.late_minutes DESC LIMIT 50",
                'explanation' => 'Menampilkan daftar pegawai dengan status terlambat beserta durasi keterlambatannya.',
            ];
        }

        if (str_contains($question, 'cuti') || str_contains($question, 'izin') || str_contains($question, 'sakit') || str_contains($question, 'leave')) {
            return [
                'sql' => 'SELECT m.name AS nama_pegawai, l.request_type AS jenis, l.start_date AS mulai, l.end_date AS selesai, l.total_days AS hari, l.status FROM att_leave_requests l INNER JOIN org_members m ON m.id = l.member_id ORDER BY l.submitted_at DESC LIMIT 50',
                'explanation' => 'Menampilkan daftar pengajuan izin, sakit, atau cuti pegawai terbaru.',
            ];
        }

        if (str_contains($question, 'lembur') || str_contains($question, 'overtime')) {
            return [
                'sql' => 'SELECT m.name AS nama_pegawai, o.overtime_date AS tanggal, o.duration_minutes AS durasi_menit, o.overtime_type AS jenis, o.status FROM att_overtime_requests o INNER JOIN org_members m ON m.id = o.member_id ORDER BY o.overtime_date DESC LIMIT 50',
                'explanation' => 'Menampilkan daftar pengajuan lembur pegawai beserta durasi dan statusnya.',
            ];
        }

        if (str_contains($question, 'unit') || str_contains($question, 'divisi')) {
            return [
                'sql' => 'SELECT u.name AS unit_kerja, u.code AS kode, COUNT(m.id) AS total_pegawai FROM org_units u LEFT JOIN org_members m ON m.unit_id = u.id AND m.is_active = 1 GROUP BY u.id, u.name, u.code ORDER BY total_pegawai DESC LIMIT 50',
                'explanation' => 'Menampilkan rekap jumlah pegawai aktif pada setiap unit kerja.',
            ];
        }

        return [
            'sql' => 'SELECT m.name AS nama_pegawai, a.attendance_date AS tanggal, a.status, a.late_minutes AS telat_menit, a.worked_minutes AS durasi_kerja_menit FROM att_attendances a INNER JOIN org_members m ON m.id = a.member_id ORDER BY a.attendance_date DESC LIMIT 50',
            'explanation' => 'Menampilkan ringkasan catatan kehadiran pegawai terbaru.',
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function buildPolicyDraftPayload(string $prompt, array $options): array
    {
        $rawInstruction = is_string($options['instruction'] ?? null) ? $options['instruction'] : $prompt;
        $instruction = strtolower($rawInstruction);

        $pattern = 'fixed';
        if (str_contains($instruction, 'shift') || str_contains($instruction, 'bergilir') || str_contains($instruction, 'jaga malam')) {
            $pattern = 'shift';
        } elseif (str_contains($instruction, 'flexi') || str_contains($instruction, 'fleksibel')) {
            $pattern = 'flexi';
        }

        $timezone = 'Asia/Jakarta';
        if (str_contains($instruction, 'wita') || str_contains($instruction, 'makassar') || str_contains($instruction, 'bali')) {
            $timezone = 'Asia/Makassar';
        } elseif (str_contains($instruction, 'wit ') || str_ends_with($instruction, ' wit') || str_contains($instruction, 'jayapura') || str_contains($instruction, 'papua')) {
            $timezone = 'Asia/Jayapura';
        }

        $methods = [];
        if (str_contains($instruction, 'gps') || str_contains($instruction, 'selfie') || str_contains($instruction, 'swafoto')) {
            $methods[] = 'gps_selfie';
        }
        if (str_contains($instruction, 'wifi') || str_contains($instruction, 'ip')) {
            $methods[] = 'wifi_ip';
        }
        if (str_contains($instruction, 'kiosk') || str_contains($instruction, 'qr')) {
            $methods[] = 'qr_kiosk';
        }
        if (str_contains($instruction, 'remote') || str_contains($instruction, 'wfa') || str_contains($instruction, 'dinas luar')) {
            $methods[] = 'browser_remote';
        }
        if ($methods === []) {
            $methods = ['gps_selfie', 'qr_kiosk'];
        }

        $workingDays = [1, 2, 3, 4, 5];
        if (str_contains($instruction, '7 hari') || str_contains($instruction, 'setiap hari') || str_contains($instruction, 'senin-minggu')) {
            $workingDays = [1, 2, 3, 4, 5, 6, 7];
        } elseif (str_contains($instruction, '6 hari') || str_contains($instruction, 'sabtu')) {
            $workingDays = [1, 2, 3, 4, 5, 6];
        }

        $lateTolerance = 15;
        if (preg_match('/toleransi(?:\s+terlambat|\s+telat|\s+harian)?\s+(\d{1,3})\s*menit/i', $rawInstruction, $matches) === 1) {
            $lateTolerance = (int) $matches[1];
        }

        $monthlyTolerance = 120;
        if (preg_match('/bulanan\s+(\d{1,4})\s*menit/i', $rawInstruction, $matches) === 1) {
            $monthlyTolerance = (int) $matches[1];
        }

        $radiusMeters = 150;
        if (preg_match('/radius\s+(\d{2,5})\s*(?:m|meter)/i', $rawInstruction, $matches) === 1) {
            $radiusMeters = (int) $matches[1];
        }

        $latitude = null;
        $longitude = null;
        $hasCoordinates = false;
        if (preg_match('/(-?\d{1,2}\.\d{3,})\s*,\s*(-?\d{1,3}\.\d{3,})/', $rawInstruction, $coordMatches) === 1) {
            $latitude = (float) $coordMatches[1];
            $longitude = (float) $coordMatches[2];
            $hasCoordinates = true;
        }

        $geofenceEnabled = $hasCoordinates
            || str_contains($instruction, 'geofence')
            || str_contains($instruction, 'radius');

        $rulesJson = [
            'timezone' => $timezone,
            'allowed_methods' => $methods,
            'working_days' => $workingDays,
            'late_tolerance_minutes' => $lateTolerance,
            'monthly_late_tolerance_minutes' => $monthlyTolerance,
            'geofence' => [
                'enabled' => $geofenceEnabled,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'radius_meters' => $radiusMeters,
            ],
            'allowed_ips' => [],
        ];

        if ($pattern === 'shift') {
            $rulesJson['shifts'] = [
                [
                    'code' => 'PAGI',
                    'name' => 'Shift Pagi',
                    'start_time' => '07:00',
                    'end_time' => '15:00',
                    'crosses_midnight' => false,
                ],
                [
                    'code' => 'SIANG',
                    'name' => 'Shift Siang',
                    'start_time' => '14:00',
                    'end_time' => '22:00',
                    'crosses_midnight' => false,
                ],
                [
                    'code' => 'MALAM',
                    'name' => 'Shift Malam',
                    'start_time' => '22:00',
                    'end_time' => '06:00',
                    'crosses_midnight' => true,
                ],
            ];

            $name = 'Kebijakan Shift Bergilir';
            $code = 'POL-SHIFT-AI';
            $summary = 'Draf kebijakan pola shift 3 regu (Pagi, Siang, dan Malam lintas tengah malam) siap ditinjau sebelum disimpan.';
        } elseif ($pattern === 'flexi') {
            $requiredMinutes = 480;
            if (preg_match('/(\d{1,2})\s*jam/i', $rawInstruction, $hourMatches) === 1) {
                $requiredMinutes = max(60, min(960, ((int) $hourMatches[1]) * 60));
            }

            $rulesJson['flexi'] = [
                'required_daily_minutes' => $requiredMinutes,
                'earliest_check_in' => '06:30',
                'latest_check_in' => '10:30',
            ];

            $name = 'Kebijakan Flexi-Time Pegawai';
            $code = 'POL-FLEXI-AI';
            $summary = sprintf('Draf kebijakan flexi-time dengan target %d menit/hari dan rentang check-in 06:30-10:30.', $requiredMinutes);
        } else {
            $startTime = '08:00';
            $endTime = '16:30';
            if (preg_match_all('/\b([01]?\d|2[0-3])[:.]([0-5]\d)\b/', $rawInstruction, $timeMatches) >= 2) {
                $startTime = sprintf('%02d:%02d', (int) $timeMatches[1][0], (int) $timeMatches[2][0]);
                $endTime = sprintf('%02d:%02d', (int) $timeMatches[1][1], (int) $timeMatches[2][1]);
            }

            $rulesJson['fixed'] = [
                'start_time' => $startTime,
                'end_time' => $endTime,
                'break_minutes' => 60,
            ];

            $name = 'Kebijakan Jam Tetap Instansi';
            $code = 'POL-FIXED-AI';
            $summary = sprintf('Draf kebijakan jam tetap %s-%s (%s) dengan toleransi %d menit/hari.', $startTime, $endTime, $timezone, $lateTolerance);
        }

        return [
            'name' => $name,
            'code' => $code,
            'description' => trim($rawInstruction),
            'unit_id' => null,
            'target_position' => null,
            'work_pattern' => $pattern,
            'priority' => 100,
            'is_default' => false,
            'is_active' => true,
            'summary' => $summary,
            'rules_json' => $rulesJson,
        ];
    }
}
