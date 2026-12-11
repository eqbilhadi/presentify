<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Http\Requests\Tenant\Attendance\StorePolicyRequest;
use App\Models\AiUsageLog;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Unit;
use App\Models\User;
use App\Services\AI\Exceptions\AiGatewayException;
use App\Services\Audit\AuditTrailService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TextToPolicyService
{
    /** @var array<string, string> */
    private const TIMEZONE_ALIASES = [
        'wib' => 'Asia/Jakarta',
        'jakarta' => 'Asia/Jakarta',
        'wita' => 'Asia/Makassar',
        'makassar' => 'Asia/Makassar',
        'bali' => 'Asia/Makassar',
        'wit' => 'Asia/Jayapura',
        'jayapura' => 'Asia/Jayapura',
        'papua' => 'Asia/Jayapura',
    ];

    public function __construct(
        private readonly AiGatewayService $aiGatewayService,
        private readonly AuditTrailService $auditTrailService,
    ) {}

    /**
     * Generates a validated attendance policy draft without persisting it to att_policies.
     *
     * @return array{
     *     instruction: string,
     *     summary: string,
     *     draft: array<string, mixed>,
     *     warnings: array<int, string>,
     *     model: string,
     * }
     */
    public function generateDraft(string $instruction, ?User $actorUser = null): array
    {
        if (! tenancy()->initialized) {
            throw new AiGatewayException('Konteks tenant aktif diperlukan untuk menyusun draf kebijakan presensi.');
        }

        $trimmedInstruction = trim($instruction);
        if ($trimmedInstruction === '') {
            throw new AiGatewayException('Instruksi kebijakan tidak boleh kosong.');
        }

        $units = Unit::query()
            ->where('is_active', true)
            ->orderBy('path')
            ->limit(50)
            ->get(['id', 'name', 'code']);

        $unitContext = $units->map(static fn (Unit $unit): array => [
            'id' => $unit->id,
            'name' => $unit->name,
            'code' => $unit->code,
        ])->all();

        $validUnitIds = $units->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $aiResponse = $this->aiGatewayService->generateJson(
            feature: AiUsageLog::FEATURE_POLICY_DRAFT,
            prompt: $this->buildUserPrompt($trimmedInstruction),
            schema: [
                'required' => ['name', 'work_pattern', 'rules_json'],
            ],
            systemPrompt: $this->buildSystemPrompt($unitContext),
            userId: $actorUser?->id,
            options: [
                'feature' => AiUsageLog::FEATURE_POLICY_DRAFT,
                'instruction' => $trimmedInstruction,
            ],
        );

        $rawPayload = $aiResponse->json ?? [];

        /** @var array<int, string> $existingCodes */
        $existingCodes = AttendancePolicy::query()
            ->whereNotNull('code')
            ->pluck('code')
            ->map(static fn (mixed $code): string => strtoupper(trim((string) $code)))
            ->filter(static fn (string $code): bool => $code !== '')
            ->values()
            ->all();

        $normalized = $this->normalizeDraft(
            raw: $rawPayload,
            instruction: $trimmedInstruction,
            validUnitIds: $validUnitIds,
            existingCodes: $existingCodes,
        );

        $this->validateAgainstStorePolicyRequest($normalized['draft'], enforceDatabaseRules: true);

        $this->auditTrailService->record(
            action: AuditTrail::ACTION_CREATED,
            auditableType: AiUsageLog::class,
            auditableId: null,
            auditableLabel: 'AI Command Bar (Text-to-Policy)',
            summary: sprintf(
                'Penyusunan draf kebijakan "%s" (pola: %s) dari instruksi AI tanpa menyimpan ke database.',
                (string) $normalized['draft']['name'],
                (string) $normalized['draft']['work_pattern'],
            ),
            metadata: [
                'event' => 'ai_command_policy_draft',
                'instruction' => $trimmedInstruction,
                'policy_name' => $normalized['draft']['name'],
                'work_pattern' => $normalized['draft']['work_pattern'],
                'warnings_count' => count($normalized['warnings']),
                'model' => $aiResponse->model,
            ],
            actorUser: $actorUser,
        );

        return [
            'instruction' => $trimmedInstruction,
            'summary' => $normalized['summary'],
            'draft' => $normalized['draft'],
            'warnings' => $normalized['warnings'],
            'model' => $aiResponse->model,
        ];
    }

    /**
     * Normalizes raw AI JSON output into a payload compliant with StorePolicyRequest.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<int, int>  $validUnitIds
     * @param  array<int, string>  $existingCodes
     * @return array{
     *     draft: array<string, mixed>,
     *     summary: string,
     *     warnings: array<int, string>,
     * }
     */
    public function normalizeDraft(
        array $raw,
        string $instruction = '',
        array $validUnitIds = [],
        array $existingCodes = [],
    ): array {
        $warnings = [];

        $name = is_string($raw['name'] ?? null) && trim($raw['name']) !== ''
            ? mb_substr(trim($raw['name']), 0, 150)
            : 'Draf Kebijakan Presensi';

        $code = $this->normalizeCode($raw['code'] ?? null, $existingCodes, $warnings);

        $description = is_string($raw['description'] ?? null) && trim($raw['description']) !== ''
            ? mb_substr(trim($raw['description']), 0, 1000)
            : ($instruction !== '' ? mb_substr(trim($instruction), 0, 1000) : null);

        $unitId = null;
        if (is_numeric($raw['unit_id'] ?? null)) {
            $candidateUnitId = (int) $raw['unit_id'];
            if (in_array($candidateUnitId, $validUnitIds, true)) {
                $unitId = $candidateUnitId;
            } else {
                $warnings[] = 'Unit kerja yang direkomendasikan AI tidak ditemukan pada daftar unit aktif sehingga disetel berlaku umum.';
            }
        }

        $targetPosition = is_string($raw['target_position'] ?? null) && trim($raw['target_position']) !== ''
            ? mb_substr(trim($raw['target_position']), 0, 150)
            : null;

        $rawPattern = is_string($raw['work_pattern'] ?? null) ? strtolower(trim($raw['work_pattern'])) : '';
        $workPattern = in_array($rawPattern, AttendancePolicy::PATTERNS, true)
            ? $rawPattern
            : AttendancePolicy::PATTERN_FIXED;

        $priority = is_numeric($raw['priority'] ?? null)
            ? $this->clampInt((int) $raw['priority'], 1, 9999)
            : 100;

        $isDefault = filter_var($raw['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($isDefault) {
            $warnings[] = 'Draf ditandai sebagai kebijakan default. Pastikan Anda memang ingin menggantikan kebijakan default aktif saat menyimpan.';
        }

        $isActive = array_key_exists('is_active', $raw)
            ? filter_var($raw['is_active'], FILTER_VALIDATE_BOOLEAN)
            : true;

        /** @var array<string, mixed> $rawRules */
        $rawRules = is_array($raw['rules_json'] ?? null) ? $raw['rules_json'] : [];

        $timezone = $this->normalizeTimezone($rawRules['timezone'] ?? ($raw['timezone'] ?? null));

        $rawMethods = is_array($rawRules['allowed_methods'] ?? null)
            ? $rawRules['allowed_methods']
            : (is_array($raw['allowed_methods'] ?? null) ? $raw['allowed_methods'] : []);
        $allowedMethods = $this->normalizeAllowedMethods($rawMethods);

        $workingDays = $this->normalizeWorkingDays($rawRules['working_days'] ?? ($raw['working_days'] ?? null));

        $lateTolerance = is_numeric($rawRules['late_tolerance_minutes'] ?? null)
            ? $this->clampInt((int) $rawRules['late_tolerance_minutes'], 0, 240)
            : 15;

        $monthlyLateTolerance = is_numeric($rawRules['monthly_late_tolerance_minutes'] ?? null)
            ? $this->clampInt((int) $rawRules['monthly_late_tolerance_minutes'], 0, 1440)
            : 120;

        $geofence = $this->normalizeGeofence($rawRules['geofence'] ?? null, $warnings);
        $allowedIps = $this->normalizeAllowedIps($rawRules['allowed_ips'] ?? null);

        $rulesJson = [
            'timezone' => $timezone,
            'allowed_methods' => $allowedMethods,
            'working_days' => $workingDays,
            'late_tolerance_minutes' => $lateTolerance,
            'monthly_late_tolerance_minutes' => $monthlyLateTolerance,
            'geofence' => $geofence,
            'allowed_ips' => $allowedIps,
        ];

        if ($workPattern === AttendancePolicy::PATTERN_FIXED) {
            $rulesJson['fixed'] = $this->normalizeFixedRule($rawRules['fixed'] ?? null);
        } elseif ($workPattern === AttendancePolicy::PATTERN_SHIFT) {
            $rulesJson['shifts'] = $this->normalizeShiftsRule($rawRules['shifts'] ?? null);
        } elseif ($workPattern === AttendancePolicy::PATTERN_FLEXI) {
            $rulesJson['flexi'] = $this->normalizeFlexiRule($rawRules['flexi'] ?? null);
        }

        $draft = [
            'name' => $name,
            'code' => $code,
            'description' => $description,
            'unit_id' => $unitId,
            'target_position' => $targetPosition,
            'work_pattern' => $workPattern,
            'priority' => $priority,
            'is_default' => $isDefault,
            'is_active' => $isActive,
            'rules_json' => $rulesJson,
            'custom_fields_schema' => null,
        ];

        $summary = is_string($raw['summary'] ?? null) && trim($raw['summary']) !== ''
            ? trim($raw['summary'])
            : $this->buildFallbackSummary($draft);

        return [
            'draft' => $draft,
            'summary' => $summary,
            'warnings' => $warnings,
        ];
    }

    /**
     * Validates a normalized policy draft using the exact rules declared in StorePolicyRequest.
     *
     * @param  array<string, mixed>  $draft
     */
    public function validateAgainstStorePolicyRequest(array $draft, bool $enforceDatabaseRules = true): void
    {
        $request = new StorePolicyRequest;
        $request->replace($draft);
        $rules = $request->rules();

        if (! $enforceDatabaseRules) {
            // Strip DB-backed Unique/Exists rules when running isolated unit tests without a DB connection.
            $rules['code'] = ['nullable', 'string', 'max:50'];
            $rules['unit_id'] = ['nullable', 'integer'];
        }

        $validator = Validator::make($draft, $rules, $request->messages());

        if ($validator->fails()) {
            $firstError = (string) ($validator->errors()->first() ?: 'Struktur draf kebijakan tidak sesuai skema.');

            throw new AiGatewayException('Draf kebijakan hasil AI belum memenuhi validasi skema: '.$firstError);
        }
    }

    /**
     * @param  array<int, string>  $existingCodes
     * @param  array<int, string>  $warnings
     */
    private function normalizeCode(mixed $rawCode, array $existingCodes, array &$warnings): ?string
    {
        if (! is_string($rawCode) || trim($rawCode) === '') {
            return null;
        }

        $sanitized = strtoupper((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($rawCode)));
        $sanitized = trim($sanitized, '-_');
        $sanitized = mb_substr($sanitized, 0, 50);

        if ($sanitized === '') {
            return null;
        }

        if (! in_array($sanitized, $existingCodes, true)) {
            return $sanitized;
        }

        for ($suffix = 2; $suffix <= 20; $suffix++) {
            $candidate = mb_substr($sanitized, 0, 50 - strlen('-'.$suffix)).'-'.$suffix;
            if (! in_array($candidate, $existingCodes, true)) {
                $warnings[] = "Kode kebijakan {$sanitized} sudah dipakai, sehingga disesuaikan otomatis menjadi {$candidate}.";

                return $candidate;
            }
        }

        $warnings[] = "Kode kebijakan {$sanitized} sudah dipakai, sehingga dikosongkan agar Anda dapat mengisi kode baru.";

        return null;
    }

    private function normalizeTimezone(mixed $rawTimezone): string
    {
        if (is_string($rawTimezone) && trim($rawTimezone) !== '') {
            $trimmed = trim($rawTimezone);
            $aliasKey = strtolower($trimmed);
            if (array_key_exists($aliasKey, self::TIMEZONE_ALIASES)) {
                return self::TIMEZONE_ALIASES[$aliasKey];
            }

            if (in_array($trimmed, timezone_identifiers_list(), true)) {
                return $trimmed;
            }
        }

        return AttendancePolicy::resolveTimezone();
    }

    /**
     * @param  array<int, mixed>  $rawMethods
     * @return array<int, string>
     */
    private function normalizeAllowedMethods(array $rawMethods): array
    {
        $methods = [];

        foreach ($rawMethods as $method) {
            if (! is_string($method)) {
                continue;
            }

            $normalized = strtolower(trim($method));
            if (in_array($normalized, AttendancePolicy::METHODS, true) && ! in_array($normalized, $methods, true)) {
                $methods[] = $normalized;
            }
        }

        if ($methods === []) {
            return [
                AttendancePolicy::METHOD_GPS_SELFIE,
                AttendancePolicy::METHOD_QR_KIOSK,
            ];
        }

        return $methods;
    }

    /**
     * @return array<int, int>
     */
    private function normalizeWorkingDays(mixed $rawDays): array
    {
        $days = [];

        if (is_array($rawDays)) {
            foreach ($rawDays as $day) {
                if (is_numeric($day)) {
                    $intDay = (int) $day;
                    if ($intDay >= 1 && $intDay <= 7 && ! in_array($intDay, $days, true)) {
                        $days[] = $intDay;
                    }
                }
            }
        }

        if ($days === []) {
            return [1, 2, 3, 4, 5];
        }

        sort($days);

        return $days;
    }

    /**
     * @param  array<int, string>  $warnings
     * @return array{enabled: bool, latitude: float|null, longitude: float|null, radius_meters: int}
     */
    private function normalizeGeofence(mixed $rawGeofence, array &$warnings): array
    {
        $geofence = is_array($rawGeofence) ? $rawGeofence : [];
        $enabled = filter_var($geofence['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $latitude = is_numeric($geofence['latitude'] ?? null) ? (float) $geofence['latitude'] : null;
        if ($latitude !== null && ($latitude < -90.0 || $latitude > 90.0)) {
            $latitude = null;
        }

        $longitude = is_numeric($geofence['longitude'] ?? null) ? (float) $geofence['longitude'] : null;
        if ($longitude !== null && ($longitude < -180.0 || $longitude > 180.0)) {
            $longitude = null;
        }

        $radiusMeters = is_numeric($geofence['radius_meters'] ?? null)
            ? $this->clampInt((int) $geofence['radius_meters'], 10, 50000)
            : 150;

        if ($enabled && ($latitude === null || $longitude === null)) {
            $enabled = false;
            $warnings[] = 'Geofence dinonaktifkan sementara karena koordinat latitude/longitude belum disebutkan. Lengkapi koordinat kantor pada Form Kebijakan sebelum mengaktifkannya.';
        }

        return [
            'enabled' => $enabled,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'radius_meters' => $radiusMeters,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function normalizeAllowedIps(mixed $rawIps): array
    {
        if (! is_array($rawIps)) {
            return [];
        }

        $ips = [];
        foreach ($rawIps as $ip) {
            if (! is_string($ip)) {
                continue;
            }

            $trimmed = trim($ip);
            if ($trimmed !== '' && strlen($trimmed) <= 45 && ! in_array($trimmed, $ips, true)) {
                $ips[] = $trimmed;
            }
        }

        return $ips;
    }

    /**
     * @return array{start_time: string, end_time: string, break_minutes: int}
     */
    private function normalizeFixedRule(mixed $rawFixed): array
    {
        $fixed = is_array($rawFixed) ? $rawFixed : [];

        return [
            'start_time' => $this->normalizeTime($fixed['start_time'] ?? null, '08:00'),
            'end_time' => $this->normalizeTime($fixed['end_time'] ?? null, '16:30'),
            'break_minutes' => is_numeric($fixed['break_minutes'] ?? null)
                ? $this->clampInt((int) $fixed['break_minutes'], 0, 240)
                : 60,
        ];
    }

    /**
     * @return array<int, array{code: string, name: string, start_time: string, end_time: string, crosses_midnight: bool}>
     */
    private function normalizeShiftsRule(mixed $rawShifts): array
    {
        $shifts = [];

        if (is_array($rawShifts)) {
            foreach ($rawShifts as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }

                $startTime = $this->normalizeTime($item['start_time'] ?? null, '07:00');
                $endTime = $this->normalizeTime($item['end_time'] ?? null, '15:00');

                $name = is_string($item['name'] ?? null) && trim($item['name']) !== ''
                    ? mb_substr(trim($item['name']), 0, 100)
                    : 'Shift '.((int) $index + 1);

                $rawCode = is_string($item['code'] ?? null) && trim($item['code']) !== ''
                    ? trim($item['code'])
                    : Str::slug($name, '_');
                $code = strtoupper(mb_substr((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $rawCode), 0, 30));
                if ($code === '') {
                    $code = 'SHIFT_'.((int) $index + 1);
                }

                $crossesMidnight = array_key_exists('crosses_midnight', $item)
                    ? filter_var($item['crosses_midnight'], FILTER_VALIDATE_BOOLEAN)
                    : ($endTime < $startTime);

                $shifts[] = [
                    'code' => $code,
                    'name' => $name,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'crosses_midnight' => $crossesMidnight,
                ];
            }
        }

        if ($shifts === []) {
            return [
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
            ];
        }

        return $shifts;
    }

    /**
     * @return array{required_daily_minutes: int, earliest_check_in: string, latest_check_in: string}
     */
    private function normalizeFlexiRule(mixed $rawFlexi): array
    {
        $flexi = is_array($rawFlexi) ? $rawFlexi : [];

        return [
            'required_daily_minutes' => is_numeric($flexi['required_daily_minutes'] ?? null)
                ? $this->clampInt((int) $flexi['required_daily_minutes'], 60, 960)
                : 480,
            'earliest_check_in' => $this->normalizeTime($flexi['earliest_check_in'] ?? null, '06:30'),
            'latest_check_in' => $this->normalizeTime($flexi['latest_check_in'] ?? null, '10:30'),
        ];
    }

    private function normalizeTime(mixed $value, string $fallback): string
    {
        if (! is_string($value)) {
            return $fallback;
        }

        $trimmed = str_replace('.', ':', trim($value));
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $trimmed, $matches) === 1) {
            return sprintf('%02d:%02d', (int) $matches[1], (int) $matches[2]);
        }

        return $fallback;
    }

    private function clampInt(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function buildFallbackSummary(array $draft): string
    {
        $patternLabel = match ($draft['work_pattern']) {
            AttendancePolicy::PATTERN_SHIFT => 'Shift Bergilir',
            AttendancePolicy::PATTERN_FLEXI => 'Flexi-Time',
            default => 'Jam Tetap',
        };

        /** @var array<string, mixed> $rules */
        $rules = is_array($draft['rules_json'] ?? null) ? $draft['rules_json'] : [];
        $timezone = is_string($rules['timezone'] ?? null) ? $rules['timezone'] : AttendancePolicy::DEFAULT_TIMEZONE;
        $dailyTolerance = is_numeric($rules['late_tolerance_minutes'] ?? null) ? (int) $rules['late_tolerance_minutes'] : 0;

        return sprintf(
            'Draf "%s" dengan pola %s (%s), toleransi keterlambatan %d menit/hari. Tinjau kembali pada Form Kebijakan sebelum menyimpan.',
            (string) $draft['name'],
            $patternLabel,
            $timezone,
            $dailyTolerance,
        );
    }

    /**
     * @param  array<int, array{id: int, name: string, code: string|null}>  $units
     */
    private function buildSystemPrompt(array $units): string
    {
        $unitList = $units === []
            ? '- (Tidak ada unit aktif terdaftar; isi unit_id dengan null)'
            : implode("\n", array_map(
                static fn (array $unit): string => sprintf(
                    '- id=%d: %s%s',
                    $unit['id'],
                    $unit['name'],
                    $unit['code'] !== null ? " ({$unit['code']})" : '',
                ),
                $units,
            ));

        return <<<PROMPT
Anda adalah asisten penyusun draf kebijakan presensi Presentify. Ubah deskripsi aturan kerja bahasa natural menjadi JSON terstruktur yang valid sesuai skema StorePolicyRequest.

Daftar unit kerja aktif instansi (gunakan unit_id hanya jika instruksi menyebut unit secara spesifik, jika tidak isi null):
{$unitList}

Skema JSON wajib:
- name: string (maks 150 karakter, nama kebijakan yang jelas)
- code: string|null (maks 50 karakter, huruf kapital/angka/strip, mis. "POL-SHIFT-IGD")
- description: string|null (ringkasan singkat kebijakan)
- unit_id: integer|null (harus cocok dengan daftar unit di atas, atau null)
- target_position: string|null (jabatan sasaran jika disebutkan, atau null)
- work_pattern: "fixed" | "shift" | "flexi"
- priority: integer 1..9999 (default 100)
- is_default: boolean (selalu false kecuali diminta secara eksplisit)
- is_active: boolean (default true)
- summary: string (ringkasan 1-2 kalimat bahasa Indonesia untuk pratinjau admin)
- rules_json: object berisi:
  - timezone: zona waktu IANA valid ("Asia/Jakarta", "Asia/Makassar", atau "Asia/Jayapura")
  - allowed_methods: array minimal 1 dari ["gps_selfie", "wifi_ip", "qr_kiosk", "browser_remote"]
  - working_days: array integer 1..7 (1=Senin .. 7=Minggu)
  - late_tolerance_minutes: integer 0..240
  - monthly_late_tolerance_minutes: integer 0..1440
  - geofence: { enabled: boolean, latitude: number|null, longitude: number|null, radius_meters: integer 10..50000 }
    (set enabled=true HANYA jika koordinat latitude dan longitude disebutkan; jika hanya radius disebutkan, isi radius_meters dan set enabled=false)
  - allowed_ips: array string alamat IP/CIDR (kosongkan [] jika tidak disebutkan)
  - Jika work_pattern="fixed", wajib sertakan fixed: { start_time: "HH:MM", end_time: "HH:MM", break_minutes: integer 0..240 }
  - Jika work_pattern="shift", wajib sertakan shifts: array minimal 1 item { code: string, name: string, start_time: "HH:MM", end_time: "HH:MM", crosses_midnight: boolean }
  - Jika work_pattern="flexi", wajib sertakan flexi: { required_daily_minutes: integer 60..960, earliest_check_in: "HH:MM", latest_check_in: "HH:MM" }

Jawab HANYA dengan JSON valid tanpa teks tambahan atau markdown.
PROMPT;
    }

    private function buildUserPrompt(string $instruction): string
    {
        return "Instruksi kebijakan presensi:\n{$instruction}\n\nSusun draf kebijakan dalam format JSON sesuai skema di atas.";
    }
}
