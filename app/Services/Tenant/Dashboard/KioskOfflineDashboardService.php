<?php

declare(strict_types=1);

namespace App\Services\Tenant\Dashboard;

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\KioskDevice;
use App\Models\KioskPairingCode;
use App\Models\Unit;
use App\Services\Dashboard\DashboardCacheService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

class KioskOfflineDashboardService
{
    public const CACHE_SECTION = 'tenant.kiosk_offline';

    private const HEARTBEAT_ONLINE_MINUTES = 5;

    /** @var array<string, int> */
    private const RANGE_DAYS = [
        '7d' => 7,
        '14d' => 14,
        '30d' => 30,
    ];

    /** @var array<string, string> */
    private const METHOD_LABELS = [
        AttendancePolicy::METHOD_GPS_SELFIE => 'GPS + Selfie',
        AttendancePolicy::METHOD_WIFI_IP => 'WiFi / IP Kantor',
        AttendancePolicy::METHOD_QR_KIOSK => 'QR Kiosk',
        AttendancePolicy::METHOD_BROWSER_REMOTE => 'Browser Remote',
    ];

    /** @var array<string, string> */
    private const STATUS_LABELS = [
        Attendance::STATUS_PRESENT => 'Hadir',
        Attendance::STATUS_LATE => 'Terlambat',
        Attendance::STATUS_EARLY_LEAVE => 'Pulang Cepat',
        Attendance::STATUS_ABSENT => 'Tanpa Keterangan',
        Attendance::STATUS_LEAVE => 'Izin / Cuti',
        Attendance::STATUS_HOLIDAY => 'Hari Libur',
    ];

    public function __construct(
        private readonly DashboardCacheService $dashboardCacheService,
    ) {}

    /**
     * Build kiosk fleet, check-in method comparison, kiosk scan activity, and 24h offline sync logs.
     *
     * @return array{
     *     range: string,
     *     timezone: string,
     *     metrics: array{
     *         total_kiosks_count: int,
     *         online_kiosks_count: int,
     *         idle_kiosks_count: int,
     *         waiting_pair_kiosks_count: int,
     *         revoked_kiosks_count: int,
     *         active_pairing_codes_count: int,
     *         total_check_ins_in_range: int,
     *         kiosk_scans_in_range_count: int,
     *         offline_sync_24h_count: int,
     *         avg_sync_delay_minutes: int,
     *     },
     *     method_distribution: array<int, array{
     *         channel: string,
     *         label: string,
     *         count: int,
     *         percentage: float,
     *     }>,
     *     kiosk_activity: array<int, array{
     *         device_id: string,
     *         device_name: string,
     *         unit_name: string,
     *         scans_count: int,
     *         unique_members_count: int,
     *     }>,
     *     kiosk_fleet: array<int, array{
     *         id: string,
     *         name: string,
     *         unit_name: string,
     *         fleet_status: string,
     *         fleet_status_label: string,
     *         rotation_seconds: int,
     *         is_active: bool,
     *         is_paired: bool,
     *         paired_at: string|null,
     *         last_heartbeat_at: string|null,
     *         has_active_pairing_code: bool,
     *         pairing_code_expires_at: string|null,
     *         scans_in_range: int,
     *     }>,
     *     offline_sync_logs: array<int, array{
     *         id: int,
     *         member_name: string,
     *         member_nip: string|null,
     *         unit_name: string,
     *         attendance_date: string,
     *         check_in_method_label: string,
     *         client_recorded_at: string|null,
     *         synced_at: string|null,
     *         delay_minutes: int,
     *         has_signature: bool,
     *         status: string,
     *         status_label: string,
     *     }>,
     *     generated_at: string,
     * }
     */
    public function getDashboardData(?string $rawRange = null, bool $forceRefresh = false): array
    {
        $range = $this->normalizeRange($rawRange);

        return $this->dashboardCacheService->remember(
            section: self::CACHE_SECTION,
            params: ['range' => $range],
            ttlSeconds: DashboardCacheService::TTL_MEDIUM,
            resolver: fn (): array => $this->computeDashboardData($range),
            forceRefresh: $forceRefresh,
        );
    }

    /**
     * @return array{
     *     range: string,
     *     timezone: string,
     *     metrics: array{
     *         total_kiosks_count: int,
     *         online_kiosks_count: int,
     *         idle_kiosks_count: int,
     *         waiting_pair_kiosks_count: int,
     *         revoked_kiosks_count: int,
     *         active_pairing_codes_count: int,
     *         total_check_ins_in_range: int,
     *         kiosk_scans_in_range_count: int,
     *         offline_sync_24h_count: int,
     *         avg_sync_delay_minutes: int,
     *     },
     *     method_distribution: array<int, array{
     *         channel: string,
     *         label: string,
     *         count: int,
     *         percentage: float,
     *     }>,
     *     kiosk_activity: array<int, array{
     *         device_id: string,
     *         device_name: string,
     *         unit_name: string,
     *         scans_count: int,
     *         unique_members_count: int,
     *     }>,
     *     kiosk_fleet: array<int, array{
     *         id: string,
     *         name: string,
     *         unit_name: string,
     *         fleet_status: string,
     *         fleet_status_label: string,
     *         rotation_seconds: int,
     *         is_active: bool,
     *         is_paired: bool,
     *         paired_at: string|null,
     *         last_heartbeat_at: string|null,
     *         has_active_pairing_code: bool,
     *         pairing_code_expires_at: string|null,
     *         scans_in_range: int,
     *     }>,
     *     offline_sync_logs: array<int, array{
     *         id: int,
     *         member_name: string,
     *         member_nip: string|null,
     *         unit_name: string,
     *         attendance_date: string,
     *         check_in_method_label: string,
     *         client_recorded_at: string|null,
     *         synced_at: string|null,
     *         delay_minutes: int,
     *         has_signature: bool,
     *         status: string,
     *         status_label: string,
     *     }>,
     *     generated_at: string,
     * }
     */
    private function computeDashboardData(string $range): array
    {
        $timezone = $this->resolveTenantTimezone();
        $appTimezone = is_string(config('app.timezone')) && config('app.timezone') !== ''
            ? config('app.timezone')
            : 'UTC';
        $now = CarbonImmutable::now($timezone);
        $nowDb = $now->setTimezone($appTimezone);

        $days = self::RANGE_DAYS[$range];
        $windowStart = $now->subDays($days - 1)->startOfDay();
        $windowStartDate = $windowStart->toDateString();
        $windowEndDate = $now->toDateString();
        $last24hStartDb = $now->subHours(24)->setTimezone($appTimezone);

        $devices = KioskDevice::query()
            ->with([
                'unit:id,name,code',
                'pairingCodes' => static function ($query) use ($nowDb): void {
                    $query->whereNull('used_at')
                        ->where('expires_at', '>', $nowDb)
                        ->orderByDesc('id');
                },
            ])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $activePairingCodesCount = KioskPairingCode::query()
            ->whereNull('used_at')
            ->where('expires_at', '>', $nowDb)
            ->count();

        $attendancesInRange = Attendance::query()
            ->whereDate('attendance_date', '>=', $windowStartDate)
            ->whereDate('attendance_date', '<=', $windowEndDate)
            ->whereNotNull('check_in_at')
            ->with(['unit:id,name'])
            ->get([
                'id',
                'member_id',
                'unit_id',
                'attendance_date',
                'check_in_at',
                'check_out_at',
                'check_in_method',
                'check_out_method',
                'is_offline_sync',
                'integrity_flags',
            ]);

        $mobileOnlineCount = 0;
        $kioskQrCount = 0;
        $offlineSyncChannelCount = 0;
        $kioskScansInRangeCount = 0;

        /** @var array<string, array{device_id: string, device_name: string, unit_name: string, scans_count: int, members: array<int, bool>}> $activityByDevice */
        $activityByDevice = [];
        $devicesById = $devices->keyBy('id');

        foreach ($devices as $device) {
            $activityByDevice[$device->id] = [
                'device_id' => $device->id,
                'device_name' => $device->name,
                'unit_name' => $device->unit instanceof Unit ? $device->unit->name : 'Umum / Lintas Unit',
                'scans_count' => 0,
                'members' => [],
            ];
        }

        foreach ($attendancesInRange as $row) {
            if ($row->is_offline_sync) {
                $offlineSyncChannelCount++;
            } elseif ($row->check_in_method === AttendancePolicy::METHOD_QR_KIOSK) {
                $kioskQrCount++;
            } else {
                $mobileOnlineCount++;
            }

            $kioskEvents = $this->extractKioskScanEvents($row, $devicesById);
            foreach ($kioskEvents as $event) {
                $kioskScansInRangeCount++;
                $key = $event['device_id'];

                if (! isset($activityByDevice[$key])) {
                    $activityByDevice[$key] = [
                        'device_id' => $key,
                        'device_name' => $event['device_name'],
                        'unit_name' => $event['unit_name'],
                        'scans_count' => 0,
                        'members' => [],
                    ];
                }

                $activityByDevice[$key]['scans_count']++;
                $activityByDevice[$key]['members'][$row->member_id] = true;
            }
        }

        $totalCheckInsInRange = $mobileOnlineCount + $kioskQrCount + $offlineSyncChannelCount;
        $methodDistribution = $this->buildMethodDistribution(
            mobileCount: $mobileOnlineCount,
            kioskCount: $kioskQrCount,
            offlineCount: $offlineSyncChannelCount,
            total: $totalCheckInsInRange,
        );

        $onlineCount = 0;
        $idleCount = 0;
        $waitingPairCount = 0;
        $revokedCount = 0;
        $kioskFleet = [];

        foreach ($devices as $device) {
            $isPaired = $device->isPaired();
            $fleetStatus = 'waiting_pair';
            $fleetStatusLabel = 'Menunggu Pairing';

            if (! $device->is_active) {
                $revokedCount++;
                $fleetStatus = 'revoked';
                $fleetStatusLabel = 'Dicabut / Nonaktif';
            } elseif (! $isPaired) {
                $waitingPairCount++;
            } elseif (
                $device->last_heartbeat_at instanceof CarbonImmutable
                && $device->last_heartbeat_at->diffInMinutes($nowDb) <= self::HEARTBEAT_ONLINE_MINUTES
            ) {
                $onlineCount++;
                $fleetStatus = 'online';
                $fleetStatusLabel = 'Online';
            } else {
                $idleCount++;
                $fleetStatus = 'idle';
                $fleetStatusLabel = $device->last_heartbeat_at instanceof CarbonImmutable
                    ? 'Idle / Offline'
                    : 'Belum Ada Heartbeat';
            }

            $activeCode = $device->pairingCodes->first();

            $kioskFleet[] = [
                'id' => $device->id,
                'name' => $device->name,
                'unit_name' => $device->unit instanceof Unit ? $device->unit->name : 'Umum / Lintas Unit',
                'fleet_status' => $fleetStatus,
                'fleet_status_label' => $fleetStatusLabel,
                'rotation_seconds' => $device->rotation_seconds,
                'is_active' => $device->is_active,
                'is_paired' => $isPaired,
                'paired_at' => $device->paired_at?->setTimezone($timezone)->toIso8601String(),
                'last_heartbeat_at' => $device->last_heartbeat_at?->setTimezone($timezone)->toIso8601String(),
                'has_active_pairing_code' => $activeCode instanceof KioskPairingCode,
                'pairing_code_expires_at' => $activeCode instanceof KioskPairingCode
                    ? $activeCode->expires_at->setTimezone($timezone)->toIso8601String()
                    : null,
                'scans_in_range' => $activityByDevice[$device->id]['scans_count'],
            ];
        }

        $kioskActivityList = array_values(array_map(
            static fn (array $item): array => [
                'device_id' => $item['device_id'],
                'device_name' => $item['device_name'],
                'unit_name' => $item['unit_name'],
                'scans_count' => $item['scans_count'],
                'unique_members_count' => count($item['members']),
            ],
            array_filter(
                $activityByDevice,
                static fn (array $item): bool => $item['scans_count'] > 0,
            ),
        ));

        usort($kioskActivityList, static function (array $a, array $b): int {
            if ($a['scans_count'] !== $b['scans_count']) {
                return $b['scans_count'] <=> $a['scans_count'];
            }

            return strcmp($a['device_name'], $b['device_name']);
        });

        $kioskActivityTop = array_slice($kioskActivityList, 0, 10);

        $offlineSyncRows = Attendance::query()
            ->where('is_offline_sync', true)
            ->where(static function ($query) use ($last24hStartDb, $nowDb): void {
                $query->whereBetween('updated_at', [$last24hStartDb, $nowDb])
                    ->orWhereBetween('created_at', [$last24hStartDb, $nowDb]);
            })
            ->with(['member:id,name,nip', 'unit:id,name'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $totalDelayMinutes = 0;
        $delaySampleCount = 0;
        $offlineSyncLogs = [];

        foreach ($offlineSyncRows as $row) {
            $syncedAt = $row->created_at !== null
                ? CarbonImmutable::instance($row->created_at)->setTimezone($timezone)
                : null;
            $clientRecordedAt = $row->client_recorded_at !== null
                ? CarbonImmutable::instance($row->client_recorded_at)->setTimezone($timezone)
                : null;

            $delayMinutes = 0;
            if ($clientRecordedAt instanceof CarbonImmutable && $syncedAt instanceof CarbonImmutable) {
                $delayMinutes = (int) max(0, round($clientRecordedAt->diffInMinutes($syncedAt, false)));
                $totalDelayMinutes += $delayMinutes;
                $delaySampleCount++;
            }

            if (count($offlineSyncLogs) < 25) {
                $offlineSyncLogs[] = [
                    'id' => $row->id,
                    'member_name' => $row->member->name,
                    'member_nip' => $row->member->nip,
                    'unit_name' => $row->unit instanceof Unit ? $row->unit->name : 'Tanpa Unit',
                    'attendance_date' => $row->attendance_date->toDateString(),
                    'check_in_method_label' => $row->check_in_method !== null
                        ? (self::METHOD_LABELS[$row->check_in_method] ?? $row->check_in_method)
                        : '-',
                    'client_recorded_at' => $clientRecordedAt?->toIso8601String(),
                    'synced_at' => $syncedAt?->toIso8601String(),
                    'delay_minutes' => $delayMinutes,
                    'has_signature' => $row->offline_payload_signature !== null && $row->offline_payload_signature !== '',
                    'status' => $row->status,
                    'status_label' => self::STATUS_LABELS[$row->status] ?? $row->status,
                ];
            }
        }

        $avgSyncDelayMinutes = $delaySampleCount > 0
            ? (int) round($totalDelayMinutes / $delaySampleCount)
            : 0;

        return [
            'range' => $range,
            'timezone' => $timezone,
            'metrics' => [
                'total_kiosks_count' => $devices->count(),
                'online_kiosks_count' => $onlineCount,
                'idle_kiosks_count' => $idleCount,
                'waiting_pair_kiosks_count' => $waitingPairCount,
                'revoked_kiosks_count' => $revokedCount,
                'active_pairing_codes_count' => $activePairingCodesCount,
                'total_check_ins_in_range' => $totalCheckInsInRange,
                'kiosk_scans_in_range_count' => $kioskScansInRangeCount,
                'offline_sync_24h_count' => $offlineSyncRows->count(),
                'avg_sync_delay_minutes' => $avgSyncDelayMinutes,
            ],
            'method_distribution' => $methodDistribution,
            'kiosk_activity' => $kioskActivityTop,
            'kiosk_fleet' => $kioskFleet,
            'offline_sync_logs' => $offlineSyncLogs,
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<string, KioskDevice>  $devicesById
     * @return array<int, array{device_id: string, device_name: string, unit_name: string}>
     */
    private function extractKioskScanEvents(Attendance $attendance, Collection $devicesById): array
    {
        $events = [];
        $flags = is_array($attendance->integrity_flags) ? $attendance->integrity_flags : [];
        $kioskFlags = is_array($flags['kiosk'] ?? null) ? $flags['kiosk'] : [];

        foreach (['check_in', 'check_out'] as $phase) {
            $meta = is_array($kioskFlags[$phase] ?? null) ? $kioskFlags[$phase] : null;
            if ($meta !== null) {
                $deviceId = is_string($meta['device_id'] ?? null) && $meta['device_id'] !== ''
                    ? $meta['device_id']
                    : 'unknown-kiosk';
                $matchedDevice = $devicesById->get($deviceId);
                $deviceName = $matchedDevice instanceof KioskDevice
                    ? $matchedDevice->name
                    : (is_string($meta['device_name'] ?? null) && $meta['device_name'] !== '' ? $meta['device_name'] : 'Kiosk QR');
                $unitName = $matchedDevice instanceof KioskDevice && $matchedDevice->unit instanceof Unit
                    ? $matchedDevice->unit->name
                    : ($attendance->unit instanceof Unit ? $attendance->unit->name : 'Umum / Lintas Unit');

                $events[] = [
                    'device_id' => $deviceId,
                    'device_name' => $deviceName,
                    'unit_name' => $unitName,
                ];
            }
        }

        if ($events === [] && $attendance->check_in_method === AttendancePolicy::METHOD_QR_KIOSK) {
            $fallbackUnitName = $attendance->unit instanceof Unit ? $attendance->unit->name : 'Umum / Lintas Unit';
            $events[] = [
                'device_id' => 'unassigned-kiosk',
                'device_name' => 'Kiosk QR (Tanpa ID Perangkat)',
                'unit_name' => $fallbackUnitName,
            ];
        }

        return $events;
    }

    /**
     * @return array<int, array{channel: string, label: string, count: int, percentage: float}>
     */
    private function buildMethodDistribution(
        int $mobileCount,
        int $kioskCount,
        int $offlineCount,
        int $total,
    ): array {
        $denominator = max(1, $total);

        return [
            [
                'channel' => 'mobile',
                'label' => 'Mobile / Web Online',
                'count' => $mobileCount,
                'percentage' => $total > 0 ? round(($mobileCount / $denominator) * 100, 1) : 0.0,
            ],
            [
                'channel' => 'kiosk_qr',
                'label' => 'Kiosk QR',
                'count' => $kioskCount,
                'percentage' => $total > 0 ? round(($kioskCount / $denominator) * 100, 1) : 0.0,
            ],
            [
                'channel' => 'offline_sync',
                'label' => 'Offline Sync',
                'count' => $offlineCount,
                'percentage' => $total > 0 ? round(($offlineCount / $denominator) * 100, 1) : 0.0,
            ],
        ];
    }

    private function resolveTenantTimezone(): string
    {
        $defaultPolicy = AttendancePolicy::query()
            ->active()
            ->default()
            ->first(['id', 'rules_json']);

        if ($defaultPolicy instanceof AttendancePolicy) {
            return $defaultPolicy->timezone();
        }

        return AttendancePolicy::resolveTimezone();
    }

    private function normalizeRange(?string $rawRange): string
    {
        return is_string($rawRange) && array_key_exists($rawRange, self::RANGE_DAYS)
            ? $rawRange
            : '7d';
    }
}
