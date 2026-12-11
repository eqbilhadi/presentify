<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\AiUsageLog;
use App\Models\Attendance;
use App\Models\AttendanceFraudAssessment;
use App\Models\AuditTrail;
use App\Models\LocationAnomaly;
use App\Models\Member;
use App\Models\User;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\AI\Exceptions\AiQuotaExceededException;
use App\Services\Audit\AuditTrailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AttendanceFraudScoringService
{
    public const HEURISTIC_ONLY_MODEL = 'heuristic-only';

    public function __construct(
        private readonly AiGatewayService $aiGatewayService,
        private readonly AuditTrailService $auditTrailService,
    ) {}

    public function analyze(
        Attendance $attendance,
        ?int $actorUserId = null,
        ?CarbonInterface $at = null,
    ): AttendanceFraudAssessment {
        $analyzedAt = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $attendance->loadMissing(['locationAnomalies', 'member:id,name,unit_id']);

        $mechanicalSignal = $this->evaluateMechanicalTimingSignal($attendance);
        $locationSignal = $this->evaluateLocationAnomalySignal($attendance, $analyzedAt);
        $livenessSignal = $this->evaluateLivenessUniformitySignal($attendance);
        $visionResult = $this->evaluateVisionSignal($attendance, $actorUserId);

        $signals = [
            'mechanical_timing' => $mechanicalSignal,
            'location_anomalies' => $locationSignal,
            'uniform_liveness' => $livenessSignal,
            'vision' => $visionResult['signal'],
        ];

        $rawScore = $mechanicalSignal['score']
            + $locationSignal['score']
            + $livenessSignal['score']
            + $visionResult['signal']['score'];

        $riskScore = round(min(100.0, max(0.0, $rawScore)), 2);
        $riskLevel = AttendanceFraudAssessment::resolveRiskLevel($riskScore);

        $existing = AttendanceFraudAssessment::query()
            ->where('attendance_id', $attendance->id)
            ->first();

        $reviewStatus = $existing instanceof AttendanceFraudAssessment
            ? $existing->review_status
            : AttendanceFraudAssessment::REVIEW_PENDING;

        /** @var AttendanceFraudAssessment $assessment */
        $assessment = AttendanceFraudAssessment::query()->updateOrCreate(
            ['attendance_id' => $attendance->id],
            [
                'member_id' => $attendance->member_id,
                'risk_score' => $riskScore,
                'risk_level' => $riskLevel,
                'signals_json' => $signals,
                'model_name' => $visionResult['model_name'],
                'analyzed_at' => $analyzedAt,
                'review_status' => $reviewStatus,
            ],
        );

        Attendance::withoutAuditing(function () use ($attendance, $riskScore): void {
            $attendance->update([
                'fraud_score' => $riskScore,
            ]);
        });

        return $assessment->refresh();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     assessments: array<int, array<string, mixed>>,
     *     pagination: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *     },
     * }
     */
    public function listAssessments(array $filters = []): array
    {
        $query = AttendanceFraudAssessment::query()
            ->with([
                'attendance:id,attendance_date,check_in_at,check_out_at,check_in_method,status,fraud_score',
                'member:id,name,nip,unit_id',
                'member.unit:id,name,code',
                'reviewedByMember:id,name,nip',
            ]);

        $riskLevel = is_string($filters['risk_level'] ?? null) ? trim($filters['risk_level']) : null;
        if ($riskLevel !== null && in_array($riskLevel, AttendanceFraudAssessment::RISK_LEVELS, true)) {
            $query->where('risk_level', $riskLevel);
        }

        $reviewStatus = is_string($filters['review_status'] ?? null) ? trim($filters['review_status']) : null;
        if ($reviewStatus !== null && in_array($reviewStatus, AttendanceFraudAssessment::REVIEW_STATUSES, true)) {
            $query->where('review_status', $reviewStatus);
        }

        if (is_numeric($filters['min_score'] ?? null)) {
            $query->where('risk_score', '>=', (float) $filters['min_score']);
        }

        $perPage = is_numeric($filters['per_page'] ?? null) ? (int) $filters['per_page'] : 25;
        $paginator = $query
            ->orderByDesc('risk_score')
            ->orderByDesc('analyzed_at')
            ->paginate(max(5, min(100, $perPage)));

        $assessments = collect($paginator->items())
            ->map(fn (AttendanceFraudAssessment $item): array => $this->formatAssessment($item))
            ->values()
            ->all();

        return [
            'assessments' => $assessments,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    public function reviewAssessment(
        AttendanceFraudAssessment $assessment,
        string $reviewStatus,
        ?string $reviewNotes = null,
        ?User $actorUser = null,
        ?Member $actorMember = null,
        ?CarbonInterface $at = null,
    ): AttendanceFraudAssessment {
        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $reviewerMember = $actorMember;
        if (! $reviewerMember instanceof Member && $actorUser instanceof User) {
            $reviewerMember = Member::findActiveForUser($actorUser);
        }

        $normalizedNotes = is_string($reviewNotes) && trim($reviewNotes) !== ''
            ? trim($reviewNotes)
            : null;

        return DB::transaction(function () use (
            $assessment,
            $reviewStatus,
            $normalizedNotes,
            $actorUser,
            $reviewerMember,
            $now,
        ): AttendanceFraudAssessment {
            $assessment->loadMissing(['attendance', 'member:id,name,nip']);

            $before = [
                'review_status' => $assessment->review_status,
                'reviewed_by_member_id' => $assessment->reviewed_by_member_id,
                'reviewed_at' => $assessment->reviewed_at?->toIso8601String(),
                'review_notes' => $assessment->review_notes,
            ];

            $assessment->update([
                'review_status' => $reviewStatus,
                'reviewed_by_member_id' => $reviewerMember?->id,
                'reviewed_at' => $now,
                'review_notes' => $normalizedNotes,
            ]);

            $refreshed = $assessment->refresh()->load([
                'attendance:id,attendance_date,check_in_at,check_out_at,check_in_method,status,fraud_score',
                'member:id,name,nip,unit_id',
                'member.unit:id,name,code',
                'reviewedByMember:id,name,nip',
            ]);

            $decisionLabel = $reviewStatus === AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD
                ? 'Konfirmasi Pelanggaran'
                : 'False Positive';
            $attendanceDate = $refreshed->attendance->attendance_date->toDateString();

            $this->auditTrailService->record(
                action: AuditTrail::ACTION_UPDATED,
                auditableType: AttendanceFraudAssessment::class,
                auditableId: $refreshed->id,
                auditableLabel: "{$refreshed->member->name} ({$attendanceDate})",
                summary: "Tinjauan risiko fraud untuk {$refreshed->member->name} pada {$attendanceDate}: {$decisionLabel} (skor {$refreshed->risk_score}).",
                before: $before,
                after: [
                    'review_status' => $refreshed->review_status,
                    'reviewed_by_member_id' => $refreshed->reviewed_by_member_id,
                    'reviewed_at' => $refreshed->reviewed_at?->toIso8601String(),
                    'review_notes' => $refreshed->review_notes,
                ],
                metadata: [
                    'event' => 'fraud_assessment_review',
                    'attendance_id' => $refreshed->attendance_id,
                    'risk_score' => $refreshed->risk_score,
                    'risk_level' => $refreshed->risk_level,
                ],
                actorUser: $actorUser,
                actorMember: $reviewerMember,
            );

            return $refreshed;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function formatAssessment(AttendanceFraudAssessment $assessment): array
    {
        return [
            'id' => $assessment->id,
            'attendance_id' => $assessment->attendance_id,
            'attendance_date' => $assessment->attendance->attendance_date->toDateString(),
            'member_id' => $assessment->member_id,
            'member_name' => $assessment->member->name,
            'member_nip' => $assessment->member->nip,
            'unit_name' => $assessment->member->unit->name ?? 'Tanpa Unit',
            'risk_score' => $assessment->risk_score,
            'risk_level' => $assessment->risk_level,
            'signals' => $assessment->signals_json ?? [],
            'model_name' => $assessment->model_name,
            'analyzed_at' => $assessment->analyzed_at?->toIso8601String(),
            'review_status' => $assessment->review_status,
            'reviewed_by_name' => $assessment->reviewedByMember?->name,
            'reviewed_at' => $assessment->reviewed_at?->toIso8601String(),
            'review_notes' => $assessment->review_notes,
        ];
    }

    /**
     * Detects suspiciously mechanical check-in timestamps repeated across recent days.
     *
     * @return array{
     *     triggered: bool,
     *     score: float,
     *     sample_size: int,
     *     std_dev_seconds: float|null,
     *     summary: string,
     * }
     */
    private function evaluateMechanicalTimingSignal(Attendance $attendance): array
    {
        if (! $attendance->check_in_at instanceof CarbonInterface) {
            return [
                'triggered' => false,
                'score' => 0.0,
                'sample_size' => 0,
                'std_dev_seconds' => null,
                'summary' => 'Belum ada timestamp check-in untuk evaluasi pola waktu.',
            ];
        }

        $recentCheckIns = Attendance::query()
            ->where('member_id', $attendance->member_id)
            ->whereNotNull('check_in_at')
            ->whereDate('attendance_date', '<=', $attendance->attendance_date->toDateString())
            ->whereDate('attendance_date', '>=', $attendance->attendance_date->copy()->subDays(30)->toDateString())
            ->orderByDesc('attendance_date')
            ->limit(10)
            ->get(['id', 'check_in_at']);

        $secondsOfDay = [];
        foreach ($recentCheckIns as $record) {
            if (! $record->check_in_at instanceof CarbonInterface) {
                continue;
            }
            $secondsOfDay[] = ($record->check_in_at->hour * 3600)
                + ($record->check_in_at->minute * 60)
                + $record->check_in_at->second;
        }

        $sampleSize = count($secondsOfDay);
        if ($sampleSize < 4) {
            return [
                'triggered' => false,
                'score' => 0.0,
                'sample_size' => $sampleSize,
                'std_dev_seconds' => null,
                'summary' => 'Sampel riwayat check-in belum cukup untuk mendeteksi pola mekanis.',
            ];
        }

        $stdDev = $this->standardDeviation($secondsOfDay);

        if ($stdDev <= 15.0) {
            return [
                'triggered' => true,
                'score' => 35.0,
                'sample_size' => $sampleSize,
                'std_dev_seconds' => round($stdDev, 2),
                'summary' => sprintf('Pola jam check-in sangat mekanis (simpangan %.1f detik pada %d hari terakhir).', $stdDev, $sampleSize),
            ];
        }

        if ($stdDev <= 60.0) {
            return [
                'triggered' => true,
                'score' => 25.0,
                'sample_size' => $sampleSize,
                'std_dev_seconds' => round($stdDev, 2),
                'summary' => sprintf('Keteraturan jam check-in terlalu seragam (simpangan %.1f detik pada %d hari terakhir).', $stdDev, $sampleSize),
            ];
        }

        return [
            'triggered' => false,
            'score' => 0.0,
            'sample_size' => $sampleSize,
            'std_dev_seconds' => round($stdDev, 2),
            'summary' => 'Variasi jam check-in berada dalam rentang wajar.',
        ];
    }

    /**
     * Evaluates location anomalies and integrity flags tied to this attendance or recent window.
     *
     * @return array{
     *     triggered: bool,
     *     score: float,
     *     anomaly_types: array<int, string>,
     *     recent_unresolved_count: int,
     *     summary: string,
     * }
     */
    private function evaluateLocationAnomalySignal(Attendance $attendance, CarbonImmutable $reference): array
    {
        /** @var array<int, string> $anomalyTypes */
        $anomalyTypes = [];

        foreach ($attendance->locationAnomalies as $anomaly) {
            $anomalyTypes[] = $anomaly->anomaly_type;
        }

        $integrityAnomalies = $attendance->integrity_flags['anomalies'] ?? [];
        if (is_array($integrityAnomalies)) {
            foreach ($integrityAnomalies as $flag) {
                if (is_string($flag) && $flag !== '') {
                    $anomalyTypes[] = $flag;
                }
            }
        }

        $anomalyTypes = array_values(array_unique($anomalyTypes));

        $recentUnresolvedCount = LocationAnomaly::query()
            ->where('member_id', $attendance->member_id)
            ->whereNull('resolved_at')
            ->where('created_at', '>=', $reference->subDays(7))
            ->count();

        $score = 0.0;

        if (
            in_array(LocationAnomaly::TYPE_MOCK_LOCATION, $anomalyTypes, true)
            || in_array(LocationAnomaly::TYPE_IMPOSSIBLE_TRAVEL, $anomalyTypes, true)
        ) {
            $score += 40.0;
        }

        if (
            in_array(LocationAnomaly::TYPE_OUTSIDE_GEOFENCE, $anomalyTypes, true)
            || in_array(LocationAnomaly::TYPE_INVALID_IP, $anomalyTypes, true)
        ) {
            $score += 20.0;
        }

        if ($recentUnresolvedCount >= 2) {
            $score += 15.0;
        }

        $score = min(55.0, $score);
        $triggered = $score > 0.0;

        return [
            'triggered' => $triggered,
            'score' => $score,
            'anomaly_types' => $anomalyTypes,
            'recent_unresolved_count' => $recentUnresolvedCount,
            'summary' => $triggered
                ? 'Terdeteksi anomali lokasi/integritas: '.($anomalyTypes !== [] ? implode(', ', $anomalyTypes) : "{$recentUnresolvedCount} anomali 7 hari terakhir").'.'
                : 'Tidak ditemukan anomali lokasi pada catatan presensi ini.',
        ];
    }

    /**
     * Detects unusually uniform or unrealistically fast client-side liveness completions.
     *
     * @return array{
     *     triggered: bool,
     *     score: float,
     *     duration_ms: int|null,
     *     confidence: float|null,
     *     std_dev_ms: float|null,
     *     summary: string,
     * }
     */
    private function evaluateLivenessUniformitySignal(Attendance $attendance): array
    {
        $currentDuration = $this->extractLivenessDurationMs($attendance->liveness_meta);
        $currentConfidence = $this->extractLivenessConfidence($attendance->liveness_meta);

        if ($currentDuration === null && $currentConfidence === null) {
            return [
                'triggered' => false,
                'score' => 0.0,
                'duration_ms' => null,
                'confidence' => null,
                'std_dev_ms' => null,
                'summary' => 'Metode presensi ini tidak memuat metadata liveness.',
            ];
        }

        $recentRecords = Attendance::query()
            ->where('member_id', $attendance->member_id)
            ->whereNotNull('liveness_meta')
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'liveness_meta']);

        $durations = [];
        foreach ($recentRecords as $record) {
            $duration = $this->extractLivenessDurationMs($record->liveness_meta);
            if ($duration !== null) {
                $durations[] = $duration;
            }
        }

        $stdDevMs = count($durations) >= 3 ? $this->standardDeviation($durations) : null;
        $score = 0.0;
        $reasons = [];

        if ($currentDuration !== null && $currentDuration > 0 && $currentDuration < 250) {
            $score += 20.0;
            $reasons[] = "durasi liveness terlalu cepat ({$currentDuration} ms)";
        }

        if ($stdDevMs !== null && $stdDevMs <= 30.0) {
            $score += 25.0;
            $reasons[] = sprintf('durasi liveness terlalu seragam (simpangan %.1f ms)', $stdDevMs);
        }

        if ($currentConfidence !== null && $currentConfidence < 0.72) {
            $score += 10.0;
            $reasons[] = sprintf('skor kepercayaan liveness rendah (%.2f)', $currentConfidence);
        }

        $score = min(40.0, $score);

        return [
            'triggered' => $score > 0.0,
            'score' => $score,
            'duration_ms' => $currentDuration,
            'confidence' => $currentConfidence,
            'std_dev_ms' => $stdDevMs !== null ? round($stdDevMs, 2) : null,
            'summary' => $reasons !== []
                ? 'Anomali liveness: '.implode('; ', $reasons).'.'
                : 'Durasi dan kepercayaan liveness berada dalam batas wajar.',
        ];
    }

    /**
     * Runs optional AI vision inspection (screen moire & scene check) on the tenant selfie photo.
     *
     * @return array{
     *     model_name: string,
     *     signal: array{
     *         status: string,
     *         triggered: bool,
     *         score: float,
     *         photo_path: string|null,
     *         screen_moire_detected: bool,
     *         screen_moire_score: float,
     *         scene_mismatch_detected: bool,
     *         scene_mismatch_score: float,
     *         summary: string,
     *         error: string|null,
     *     },
     * }
     */
    private function evaluateVisionSignal(Attendance $attendance, ?int $actorUserId): array
    {
        $photoPath = $attendance->check_out_photo_path ?? $attendance->check_in_photo_path;

        if (! is_string($photoPath) || trim($photoPath) === '' || ! Storage::disk('local')->exists($photoPath)) {
            return [
                'model_name' => self::HEURISTIC_ONLY_MODEL,
                'signal' => [
                    'status' => 'skipped_no_photo',
                    'triggered' => false,
                    'score' => 0.0,
                    'photo_path' => null,
                    'screen_moire_detected' => false,
                    'screen_moire_score' => 0.0,
                    'scene_mismatch_detected' => false,
                    'scene_mismatch_score' => 0.0,
                    'summary' => 'Tidak ada swafoto presensi untuk dianalisis oleh AI Vision.',
                    'error' => null,
                ],
            ];
        }

        $bytes = Storage::disk('local')->get($photoPath);
        if (! is_string($bytes) || $bytes === '') {
            return [
                'model_name' => self::HEURISTIC_ONLY_MODEL,
                'signal' => [
                    'status' => 'skipped_empty_photo',
                    'triggered' => false,
                    'score' => 0.0,
                    'photo_path' => $photoPath,
                    'screen_moire_detected' => false,
                    'screen_moire_score' => 0.0,
                    'scene_mismatch_detected' => false,
                    'scene_mismatch_score' => 0.0,
                    'summary' => 'Berkas swafoto kosong sehingga analisis AI Vision dilewati.',
                    'error' => null,
                ],
            ];
        }

        $mimeType = $this->resolvePhotoMimeType($photoPath);
        $base64Content = base64_encode($bytes);

        $prompt = 'Analisis swafoto presensi pegawai ini untuk dua indikator kecurangan: '
            .'(1) screen_moire_detected / screen_moire_score (0-100): apakah foto diambil ulang dari layar ponsel/monitor (pola moire, bezel, pantulan piksel); '
            .'(2) scene_mismatch_detected / scene_mismatch_score (0-100): apakah latar belakang tampak manipulatif/tidak konsisten dengan lingkungan kerja nyata. '
            .'Kembalikan JSON dengan field: screen_moire_detected, screen_moire_score, scene_mismatch_detected, scene_mismatch_score, summary.';

        try {
            $response = $this->aiGatewayService->analyzeVision(
                feature: AiUsageLog::FEATURE_FRAUD_SCORING,
                prompt: $prompt,
                mimeType: $mimeType,
                base64Content: $base64Content,
                systemPrompt: 'Anda adalah sistem audit integritas presensi. Jawab hanya dalam format JSON valid.',
                userId: $actorUserId,
                options: [
                    'feature' => AiUsageLog::FEATURE_FRAUD_SCORING,
                    'expect_json' => true,
                    'required_keys' => [
                        'screen_moire_detected',
                        'screen_moire_score',
                        'scene_mismatch_detected',
                        'scene_mismatch_score',
                    ],
                ],
            );

            $json = $response->json ?? [];
            $moireDetected = filter_var($json['screen_moire_detected'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $moireScore = is_numeric($json['screen_moire_score'] ?? null)
                ? min(100.0, max(0.0, (float) $json['screen_moire_score']))
                : 0.0;
            $sceneMismatchDetected = filter_var($json['scene_mismatch_detected'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $sceneMismatchScore = is_numeric($json['scene_mismatch_score'] ?? null)
                ? min(100.0, max(0.0, (float) $json['scene_mismatch_score']))
                : 0.0;
            $summary = is_string($json['summary'] ?? null) && trim($json['summary']) !== ''
                ? trim($json['summary'])
                : 'Analisis visual selesai.';

            $visionRiskScore = 0.0;
            if ($moireDetected || $moireScore >= 50.0) {
                $visionRiskScore += round(($moireScore / 100.0) * 35.0, 2);
            }
            if ($sceneMismatchDetected || $sceneMismatchScore >= 50.0) {
                $visionRiskScore += round(($sceneMismatchScore / 100.0) * 25.0, 2);
            }
            $visionRiskScore = min(60.0, round($visionRiskScore, 2));

            return [
                'model_name' => $response->model,
                'signal' => [
                    'status' => 'analyzed',
                    'triggered' => $moireDetected || $sceneMismatchDetected || $visionRiskScore > 0.0,
                    'score' => $visionRiskScore,
                    'photo_path' => $photoPath,
                    'screen_moire_detected' => $moireDetected,
                    'screen_moire_score' => $moireScore,
                    'scene_mismatch_detected' => $sceneMismatchDetected,
                    'scene_mismatch_score' => $sceneMismatchScore,
                    'summary' => $summary,
                    'error' => null,
                ],
            ];
        } catch (AiQuotaExceededException|AiGatewayException $exception) {
            return [
                'model_name' => self::HEURISTIC_ONLY_MODEL,
                'signal' => [
                    'status' => 'skipped_ai_unavailable',
                    'triggered' => false,
                    'score' => 0.0,
                    'photo_path' => $photoPath,
                    'screen_moire_detected' => false,
                    'screen_moire_score' => 0.0,
                    'scene_mismatch_detected' => false,
                    'scene_mismatch_score' => 0.0,
                    'summary' => 'Analisis AI Vision dilewati; skor dihitung dari sinyal heuristik.',
                    'error' => $exception->getMessage(),
                ],
            ];
        }
    }

    /**
     * @param  array<string, mixed>|null  $livenessMeta
     */
    private function extractLivenessDurationMs(?array $livenessMeta): ?int
    {
        if (! is_array($livenessMeta)) {
            return null;
        }

        if (is_numeric($livenessMeta['duration_ms'] ?? null)) {
            return max(0, (int) $livenessMeta['duration_ms']);
        }

        $checkOutMeta = $livenessMeta['check_out'] ?? null;
        if (is_array($checkOutMeta) && is_numeric($checkOutMeta['duration_ms'] ?? null)) {
            return max(0, (int) $checkOutMeta['duration_ms']);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $livenessMeta
     */
    private function extractLivenessConfidence(?array $livenessMeta): ?float
    {
        if (! is_array($livenessMeta)) {
            return null;
        }

        if (is_numeric($livenessMeta['confidence'] ?? null)) {
            return (float) $livenessMeta['confidence'];
        }

        $checkOutMeta = $livenessMeta['check_out'] ?? null;
        if (is_array($checkOutMeta) && is_numeric($checkOutMeta['confidence'] ?? null)) {
            return (float) $checkOutMeta['confidence'];
        }

        return null;
    }

    /**
     * @param  array<int, int|float>  $values
     */
    private function standardDeviation(array $values): float
    {
        $count = count($values);
        if ($count < 2) {
            return 0.0;
        }

        $mean = array_sum($values) / $count;
        $sumSquaredDiffs = 0.0;

        foreach ($values as $value) {
            $diff = $value - $mean;
            $sumSquaredDiffs += $diff * $diff;
        }

        return sqrt($sumSquaredDiffs / $count);
    }

    private function resolvePhotoMimeType(string $photoPath): string
    {
        return match (strtolower(pathinfo($photoPath, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }
}
