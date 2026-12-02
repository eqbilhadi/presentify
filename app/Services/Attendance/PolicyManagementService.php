<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Unit;
use App\Services\Organization\UnitHierarchyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PolicyManagementService
{
    public function __construct(
        private readonly UnitHierarchyService $unitHierarchyService,
    ) {}

    /**
     * @return array{
     *     policies: array<int, array<string, mixed>>,
     *     summary: array{
     *         total: int,
     *         active: int,
     *         default_count: int,
     *         unit_scoped: int,
     *     },
     *     unit_options: array<int, array{
     *         id: int,
     *         name: string,
     *         code: string|null,
     *         depth: int,
     *         path: string,
     *         is_active: bool,
     *     }>,
     *     pattern_options: array<int, array{value: string, label: string, description: string}>,
     *     method_options: array<int, array{value: string, label: string, description: string}>,
     *     timezone_options: array<int, array{value: string, label: string}>,
     *     default_rules_template: array<string, mixed>,
     * }
     */
    public function getWorkspaceData(
        ?string $search = null,
        ?string $pattern = null,
        ?string $status = null,
    ): array {
        $allPolicies = AttendancePolicy::query()
            ->with('unit:id,name,code,depth,path')
            ->orderByDesc('is_default')
            ->orderBy('priority')
            ->orderBy('name')
            ->get();

        $total = $allPolicies->count();
        $active = $allPolicies->where('is_active', true)->count();
        $defaultCount = $allPolicies->where('is_default', true)->count();
        $unitScoped = $allPolicies->whereNotNull('unit_id')->count();

        $filtered = $allPolicies;

        if ($pattern !== null && in_array($pattern, AttendancePolicy::PATTERNS, true)) {
            $filtered = $filtered->where('work_pattern', $pattern);
        }

        if ($status === 'active') {
            $filtered = $filtered->where('is_active', true);
        } elseif ($status === 'inactive') {
            $filtered = $filtered->where('is_active', false);
        }

        if ($search !== null && trim($search) !== '') {
            $term = strtolower(trim($search));
            $filtered = $filtered->filter(static function (AttendancePolicy $policy) use ($term): bool {
                $haystacks = [
                    strtolower($policy->name),
                    strtolower((string) ($policy->code ?? '')),
                    strtolower((string) ($policy->description ?? '')),
                    strtolower((string) ($policy->target_position ?? '')),
                    strtolower($policy->unit instanceof Unit ? $policy->unit->name : ''),
                ];

                foreach ($haystacks as $value) {
                    if ($value !== '' && str_contains($value, $term)) {
                        return true;
                    }
                }

                return false;
            });
        }

        $policiesPayload = $filtered->values()->map(static function (AttendancePolicy $policy): array {
            return [
                'id' => $policy->id,
                'name' => $policy->name,
                'code' => $policy->code,
                'description' => $policy->description,
                'unit_id' => $policy->unit_id,
                'unit' => $policy->unit instanceof Unit ? [
                    'id' => $policy->unit->id,
                    'name' => $policy->unit->name,
                    'code' => $policy->unit->code,
                    'depth' => $policy->unit->depth,
                    'path' => $policy->unit->path,
                ] : null,
                'target_position' => $policy->target_position,
                'work_pattern' => $policy->work_pattern,
                'rules_json' => $policy->rules_json,
                'custom_fields_count' => is_array($policy->custom_fields_schema) ? count($policy->custom_fields_schema) : 0,
                'priority' => $policy->priority,
                'is_default' => $policy->is_default,
                'is_active' => $policy->is_active,
            ];
        })->all();

        $unitOptions = Unit::query()
            ->orderBy('path')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'depth', 'path', 'is_active'])
            ->map(static fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => $unit->name,
                'code' => $unit->code,
                'depth' => $unit->depth,
                'path' => $unit->path,
                'is_active' => $unit->is_active,
            ])
            ->values()
            ->all();

        return [
            'policies' => $policiesPayload,
            'summary' => [
                'total' => $total,
                'active' => $active,
                'default_count' => $defaultCount,
                'unit_scoped' => $unitScoped,
            ],
            'unit_options' => $unitOptions,
            'pattern_options' => [
                [
                    'value' => AttendancePolicy::PATTERN_FIXED,
                    'label' => 'Jam Tetap',
                    'description' => 'Jam masuk dan pulang seragam di setiap hari kerja aktif.',
                ],
                [
                    'value' => AttendancePolicy::PATTERN_SHIFT,
                    'label' => 'Shift Bergilir',
                    'description' => 'Mendukung beberapa jadwal shift termasuk lintas tengah malam.',
                ],
                [
                    'value' => AttendancePolicy::PATTERN_FLEXI,
                    'label' => 'Flexi-Time',
                    'description' => 'Fokus pemenuhan durasi menit kerja harian dalam rentang check-in.',
                ],
            ],
            'method_options' => [
                [
                    'value' => AttendancePolicy::METHOD_GPS_SELFIE,
                    'label' => 'GPS + Selfie',
                    'description' => 'Validasi koordinat geofence dan foto swafoto.',
                ],
                [
                    'value' => AttendancePolicy::METHOD_WIFI_IP,
                    'label' => 'WiFi / IP Kantor',
                    'description' => 'Presensi dari jaringan lokal atau IP publik kantor.',
                ],
                [
                    'value' => AttendancePolicy::METHOD_QR_KIOSK,
                    'label' => 'QR Kiosk',
                    'description' => 'Pemindaian QR dinamis pada anjungan lobi.',
                ],
                [
                    'value' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                    'label' => 'Browser Remote',
                    'description' => 'Check-in jarak jauh untuk dinas luar atau WFA.',
                ],
            ],
            'timezone_options' => array_map(
                static fn (string $label, string $value): array => [
                    'value' => $value,
                    'label' => $label,
                ],
                AttendancePolicy::TIMEZONE_OPTIONS,
                array_keys(AttendancePolicy::TIMEZONE_OPTIONS),
            ),
            'default_rules_template' => $this->defaultRulesTemplate(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): AttendancePolicy
    {
        $payload = $this->normalizePayload($data);

        return DB::transaction(function () use ($payload): AttendancePolicy {
            if ($payload['is_default']) {
                AttendancePolicy::query()->where('is_default', true)->update(['is_default' => false]);
            }

            $policy = AttendancePolicy::query()->create($payload);

            return $policy->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(AttendancePolicy $policy, array $data): AttendancePolicy
    {
        $payload = $this->normalizePayload($data, $policy);

        if ($policy->is_default && ! $payload['is_default']) {
            $hasAnotherDefault = AttendancePolicy::query()
                ->where('id', '!=', $policy->id)
                ->where('is_default', true)
                ->exists();

            if (! $hasAnotherDefault) {
                throw ValidationException::withMessages([
                    'is_default' => 'Instansi harus memiliki minimal satu kebijakan default aktif.',
                ]);
            }
        }

        if ($payload['is_default'] && ! $payload['is_active']) {
            throw ValidationException::withMessages([
                'is_active' => 'Kebijakan default tidak dapat dinonaktifkan.',
            ]);
        }

        return DB::transaction(function () use ($policy, $payload): AttendancePolicy {
            if ($payload['is_default']) {
                AttendancePolicy::query()
                    ->where('id', '!=', $policy->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $policy->update($payload);

            return $policy->refresh();
        });
    }

    public function toggleStatus(AttendancePolicy $policy): AttendancePolicy
    {
        if ($policy->is_default && $policy->is_active) {
            throw ValidationException::withMessages([
                'policy' => 'Kebijakan default tidak dapat dinonaktifkan sebelum menunjuk kebijakan default lain.',
            ]);
        }

        $policy->update(['is_active' => ! $policy->is_active]);

        return $policy->refresh();
    }

    public function delete(AttendancePolicy $policy): void
    {
        if ($policy->is_default) {
            throw ValidationException::withMessages([
                'policy' => 'Kebijakan default tidak dapat dihapus. Tetapkan kebijakan lain sebagai default terlebih dahulu.',
            ]);
        }

        $policy->delete();
    }

    /**
     * Resolves the highest-priority active attendance policy applicable to a member
     * based on target position, unit hierarchy, and tenant default fallback.
     */
    public function resolvePolicyForMember(Member $member): ?AttendancePolicy
    {
        $activePolicies = AttendancePolicy::query()
            ->active()
            ->orderBy('priority')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        if ($activePolicies->isEmpty()) {
            return null;
        }

        $unitLineageIds = [];
        if ($member->unit_id !== null) {
            $unit = Unit::query()->find($member->unit_id);
            if ($unit instanceof Unit) {
                $unitLineageIds = array_reverse($this->unitHierarchyService->ancestorIds($unit, true));
            }
        }

        $memberPosition = is_string($member->position) ? strtolower(trim($member->position)) : null;

        /** @var array<int, array{score: int, priority: int, policy: AttendancePolicy}> $candidates */
        $candidates = [];

        foreach ($activePolicies as $policy) {
            $unitMatchDepth = null;

            if ($policy->unit_id !== null) {
                $idx = array_search($policy->unit_id, $unitLineageIds, true);
                if ($idx === false) {
                    continue;
                }
                // Direct unit match (idx 0) scores higher than ancestor unit matches.
                $unitMatchDepth = (int) $idx;
            }

            $policyPosition = is_string($policy->target_position) ? strtolower(trim($policy->target_position)) : null;

            if ($policyPosition !== null && $policyPosition !== '') {
                if ($memberPosition === null || $memberPosition !== $policyPosition) {
                    continue;
                }
            }

            $score = 0;
            if ($unitMatchDepth !== null) {
                $score += 1000 - ($unitMatchDepth * 50);
            }
            if ($policyPosition !== null && $policyPosition !== '') {
                $score += 200;
            }
            if ($policy->is_default) {
                $score += 10;
            }

            $candidates[] = [
                'score' => $score,
                'priority' => $policy->priority,
                'policy' => $policy,
            ];
        }

        if ($candidates === []) {
            return $activePolicies->firstWhere('is_default', true);
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $a['priority'] <=> $b['priority'];
        });

        return $candidates[0]['policy'];
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultRulesTemplate(): array
    {
        return [
            'timezone' => AttendancePolicy::resolveTimezone(),
            'allowed_methods' => [
                AttendancePolicy::METHOD_GPS_SELFIE,
                AttendancePolicy::METHOD_QR_KIOSK,
            ],
            'working_days' => [1, 2, 3, 4, 5],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 120,
            'fixed' => [
                'start_time' => '08:00',
                'end_time' => '16:30',
                'break_minutes' => 60,
            ],
            'shifts' => [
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
            ],
            'flexi' => [
                'required_daily_minutes' => 480,
                'earliest_check_in' => '06:30',
                'latest_check_in' => '10:30',
            ],
            'geofence' => [
                'enabled' => false,
                'latitude' => null,
                'longitude' => null,
                'radius_meters' => 150,
            ],
            'allowed_ips' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *     name: string,
     *     code: string|null,
     *     description: string|null,
     *     unit_id: int|null,
     *     target_position: string|null,
     *     work_pattern: string,
     *     rules_json: array<string, mixed>,
     *     custom_fields_schema: array<int, array<string, mixed>>|null,
     *     priority: int,
     *     is_default: bool,
     *     is_active: bool,
     * }
     */
    private function normalizePayload(array $data, ?AttendancePolicy $existing = null): array
    {
        $pattern = (string) $data['work_pattern'];
        /** @var array<string, mixed> $rawRules */
        $rawRules = is_array($data['rules_json'] ?? null) ? $data['rules_json'] : [];

        $allowedMethods = array_values(array_unique(array_filter(
            is_array($rawRules['allowed_methods'] ?? null) ? $rawRules['allowed_methods'] : [],
            static fn (mixed $item): bool => is_string($item) && in_array($item, AttendancePolicy::METHODS, true),
        )));

        $workingDays = array_values(array_unique(array_map(
            static fn (mixed $day): int => (int) $day,
            is_array($rawRules['working_days'] ?? null) ? $rawRules['working_days'] : [1, 2, 3, 4, 5],
        )));
        sort($workingDays);

        /** @var array<string, mixed> $rawGeofence */
        $rawGeofence = is_array($rawRules['geofence'] ?? null) ? $rawRules['geofence'] : [];
        $geofenceEnabled = (bool) ($rawGeofence['enabled'] ?? false);

        $allowedIps = array_values(array_unique(array_filter(
            array_map(
                static fn (mixed $ip): string => trim((string) $ip),
                is_array($rawRules['allowed_ips'] ?? null) ? $rawRules['allowed_ips'] : [],
            ),
            static fn (string $ip): bool => $ip !== '',
        )));

        $rulesJson = [
            'timezone' => AttendancePolicy::resolveTimezone($rawRules['timezone'] ?? null),
            'allowed_methods' => $allowedMethods,
            'working_days' => $workingDays,
            'late_tolerance_minutes' => (int) ($rawRules['late_tolerance_minutes'] ?? 0),
            'monthly_late_tolerance_minutes' => (int) ($rawRules['monthly_late_tolerance_minutes'] ?? 0),
            'geofence' => [
                'enabled' => $geofenceEnabled,
                'latitude' => is_numeric($rawGeofence['latitude'] ?? null) ? (float) $rawGeofence['latitude'] : null,
                'longitude' => is_numeric($rawGeofence['longitude'] ?? null) ? (float) $rawGeofence['longitude'] : null,
                'radius_meters' => is_numeric($rawGeofence['radius_meters'] ?? null) ? (int) $rawGeofence['radius_meters'] : 150,
            ],
            'allowed_ips' => $allowedIps,
        ];

        if ($pattern === AttendancePolicy::PATTERN_FIXED) {
            /** @var array<string, mixed> $fixed */
            $fixed = is_array($rawRules['fixed'] ?? null) ? $rawRules['fixed'] : [];
            $rulesJson['fixed'] = [
                'start_time' => (string) ($fixed['start_time'] ?? '08:00'),
                'end_time' => (string) ($fixed['end_time'] ?? '16:30'),
                'break_minutes' => (int) ($fixed['break_minutes'] ?? 60),
            ];
        } elseif ($pattern === AttendancePolicy::PATTERN_SHIFT) {
            /** @var array<int, array<string, mixed>> $rawShifts */
            $rawShifts = is_array($rawRules['shifts'] ?? null) ? $rawRules['shifts'] : [];
            $rulesJson['shifts'] = array_values(array_map(static fn (array $shift): array => [
                'code' => strtoupper(trim((string) ($shift['code'] ?? ''))),
                'name' => trim((string) ($shift['name'] ?? '')),
                'start_time' => (string) ($shift['start_time'] ?? '07:00'),
                'end_time' => (string) ($shift['end_time'] ?? '15:00'),
                'crosses_midnight' => (bool) ($shift['crosses_midnight'] ?? false),
            ], $rawShifts));
        } elseif ($pattern === AttendancePolicy::PATTERN_FLEXI) {
            /** @var array<string, mixed> $flexi */
            $flexi = is_array($rawRules['flexi'] ?? null) ? $rawRules['flexi'] : [];
            $rulesJson['flexi'] = [
                'required_daily_minutes' => (int) ($flexi['required_daily_minutes'] ?? 480),
                'earliest_check_in' => (string) ($flexi['earliest_check_in'] ?? '06:30'),
                'latest_check_in' => (string) ($flexi['latest_check_in'] ?? '10:30'),
            ];
        }

        $isDefault = array_key_exists('is_default', $data)
            ? (bool) $data['is_default']
            : ($existing instanceof AttendancePolicy ? $existing->is_default : false);
        $isActive = array_key_exists('is_active', $data)
            ? (bool) $data['is_active']
            : ($existing instanceof AttendancePolicy ? $existing->is_active : true);

        $customFieldsSchema = null;
        if (array_key_exists('custom_fields_schema', $data)) {
            $customFieldsSchema = is_array($data['custom_fields_schema']) ? $data['custom_fields_schema'] : null;
        } elseif ($existing instanceof AttendancePolicy) {
            $customFieldsSchema = $existing->custom_fields_schema;
        }

        return [
            'name' => trim((string) $data['name']),
            'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? strtoupper(trim((string) $data['code'])) : null,
            'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
            'unit_id' => isset($data['unit_id']) ? (int) $data['unit_id'] : null,
            'target_position' => isset($data['target_position']) && trim((string) $data['target_position']) !== '' ? trim((string) $data['target_position']) : null,
            'work_pattern' => $pattern,
            'rules_json' => $rulesJson,
            'custom_fields_schema' => $customFieldsSchema,
            'priority' => isset($data['priority']) ? (int) $data['priority'] : 100,
            'is_default' => $isDefault,
            'is_active' => $isActive,
        ];
    }
}
