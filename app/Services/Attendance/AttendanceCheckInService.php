<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Jobs\AI\AnalyzeAttendanceFraudJob;
use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Kiosk\KioskQrService;
use App\Services\Organization\DeviceBindingService;
use App\Services\Schedule\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class AttendanceCheckInService
{
    public const MIN_LIVENESS_CONFIDENCE = 0.6;

    /** @var array<int, string> */
    public const ALLOWED_LIVENESS_CHALLENGES = [
        'blink',
        'turn_left',
        'turn_right',
    ];

    public function __construct(
        private readonly PolicyManagementService $policyManagementService,
        private readonly PolicyEvaluatorService $policyEvaluatorService,
        private readonly LocationIntegrityService $locationIntegrityService,
        private readonly DeviceBindingService $deviceBindingService,
        private readonly KioskQrService $kioskQrService,
        private readonly AuditTrailService $auditTrailService,
        private readonly ScheduleResolverService $scheduleResolverService,
    ) {}

    public function resolveActiveMemberForUser(User $user): Member
    {
        $member = Member::findActiveForUser($user);

        if (! $member instanceof Member) {
            throw ValidationException::withMessages([
                'member' => 'Akun Anda belum terhubung sebagai pegawai aktif pada instansi ini.',
            ]);
        }

        return $member;
    }

    /**
     * @return array{
     *     current_member: array<string, mixed>|null,
     *     active_policy: array<string, mixed>|null,
     *     today_schedule: array<string, mixed>|null,
     *     today_attendance: array<string, mixed>|null,
     *     recent_history: array<int, array<string, mixed>>,
     *     server_time: string,
     * }
     */
    public function getWorkspaceData(?Member $member, ?CarbonInterface $at = null): array
    {
        $now = $at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        if (! $member instanceof Member) {
            return [
                'current_member' => null,
                'active_policy' => null,
                'today_schedule' => null,
                'today_attendance' => null,
                'recent_history' => [],
                'server_time' => $now->toIso8601String(),
            ];
        }

        $member->loadMissing('unit:id,name,code');
        $fallbackPolicy = $this->policyManagementService->resolvePolicyForMember($member);
        $initialTimezone = $fallbackPolicy instanceof AttendancePolicy
            ? $fallbackPolicy->timezone()
            : AttendancePolicy::resolveTimezone();
        $now = $now->setTimezone($initialTimezone);

        $todaySchedule = $this->scheduleResolverService->resolveForMemberOnDate($member, $now);
        $policy = $todaySchedule->policy instanceof AttendancePolicy
            ? $todaySchedule->policy
            : $fallbackPolicy;

        if ($policy instanceof AttendancePolicy && $policy->timezone() !== $initialTimezone) {
            $now = ($at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now())
                ->setTimezone($policy->timezone());
            $todaySchedule = $this->scheduleResolverService->resolveForMemberOnDate($member, $now);
        }

        $todayRecord = $this->findTodayOrOpenAttendance($member, $now);

        $recentHistory = Attendance::query()
            ->where('member_id', $member->id)
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->limit(7)
            ->get()
            ->map(fn (Attendance $attendance): array => $this->formatAttendance($attendance))
            ->values()
            ->all();

        $activeDevice = $this->deviceBindingService->findActiveDevice($member);
        $hasBoundDevice = $activeDevice instanceof MemberDevice
            || (is_string($member->device_fingerprint) && trim($member->device_fingerprint) !== '');

        return [
            'current_member' => [
                'id' => $member->id,
                'name' => $member->name,
                'nip' => $member->nip,
                'position' => $member->position,
                'has_bound_device' => $hasBoundDevice,
                'bound_device_label' => $activeDevice?->device_label,
                'unit' => $member->unit instanceof Unit ? [
                    'id' => $member->unit->id,
                    'name' => $member->unit->name,
                    'code' => $member->unit->code,
                ] : null,
            ],
            'active_policy' => $policy instanceof AttendancePolicy ? [
                'id' => $policy->id,
                'name' => $policy->name,
                'code' => $policy->code,
                'work_pattern' => $policy->work_pattern,
                'allowed_methods' => $policy->allowedMethods(),
                'rules_json' => array_merge(
                    ['timezone' => $policy->timezone()],
                    $policy->rules_json,
                ),
            ] : null,
            'today_schedule' => $todaySchedule->toArray(),
            'today_attendance' => $todayRecord instanceof Attendance ? $this->formatAttendance($todayRecord) : null,
            'recent_history' => $recentHistory,
            'server_time' => $now->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function checkIn(
        Member $member,
        array $payload,
        ?UploadedFile $photo = null,
        ?string $ipAddress = null,
        ?CarbonInterface $at = null,
        ?User $actorUser = null,
        ?string $userAgent = null,
        bool $isOfflineSync = false,
        ?string $offlinePayloadSignature = null,
        bool $skipDeviceBinding = false,
    ): Attendance {
        $this->ensureMemberIsActive($member);

        $initialPolicy = $this->policyManagementService->resolvePolicyForMember($member);
        $initialTimezone = $initialPolicy instanceof AttendancePolicy
            ? $initialPolicy->timezone()
            : AttendancePolicy::resolveTimezone();
        $now = ($at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now())
            ->setTimezone($initialTimezone);
        $resolvedSchedule = $this->scheduleResolverService->resolveForMemberOnDate($member, $now);

        $policy = $resolvedSchedule->policy instanceof AttendancePolicy
            ? $resolvedSchedule->policy
            : $this->resolvePolicyOrFail($member);

        if ($policy->timezone() !== $initialTimezone) {
            $now = ($at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now())
                ->setTimezone($policy->timezone());
            $resolvedSchedule = $this->scheduleResolverService->resolveForMemberOnDate($member, $now);
        }

        $attendanceDate = $now->toDateString();

        $method = (string) ($payload['method'] ?? '');
        $shiftCode = $this->normalizeNullableString($payload['shift_code'] ?? null);
        $clientUuid = $this->normalizeNullableString($payload['client_uuid'] ?? null);
        $deviceFingerprint = $this->normalizeNullableString($payload['device_fingerprint'] ?? null);
        $deviceLabel = $this->normalizeNullableString($payload['device_label'] ?? null);
        $kioskQrToken = $this->normalizeNullableString($payload['kiosk_qr_token'] ?? null);
        $notes = $this->normalizeNullableString($payload['notes'] ?? null);
        $latitude = is_numeric($payload['latitude'] ?? null) ? (float) $payload['latitude'] : null;
        $longitude = is_numeric($payload['longitude'] ?? null) ? (float) $payload['longitude'] : null;
        $accuracyMeters = is_numeric($payload['accuracy_meters'] ?? null) ? (float) $payload['accuracy_meters'] : null;
        $isMockLocation = filter_var($payload['is_mock_location'] ?? false, FILTER_VALIDATE_BOOLEAN);
        /** @var array<string, mixed>|null $livenessMeta */
        $livenessMeta = is_array($payload['liveness_meta'] ?? null) ? $payload['liveness_meta'] : null;
        $clientRecordedAt = isset($payload['client_recorded_at']) && is_string($payload['client_recorded_at'])
            ? CarbonImmutable::parse($payload['client_recorded_at'])
            : null;

        if ($clientUuid !== null && Attendance::query()->where('client_uuid', $clientUuid)->exists()) {
            throw ValidationException::withMessages([
                'client_uuid' => 'ID presensi klien ini sudah pernah dicatat.',
            ]);
        }

        $existingToday = Attendance::query()
            ->where('member_id', $member->id)
            ->whereDate('attendance_date', $attendanceDate)
            ->first();

        if ($existingToday instanceof Attendance) {
            if ($existingToday->check_in_at !== null) {
                throw ValidationException::withMessages([
                    'check_in' => "Anda sudah melakukan check-in pada tanggal {$attendanceDate}.",
                ]);
            }

            if (in_array($existingToday->status, [Attendance::STATUS_LEAVE, Attendance::STATUS_HOLIDAY], true)) {
                throw ValidationException::withMessages([
                    'check_in' => "Tidak dapat check-in karena status tanggal {$attendanceDate} tercatat sebagai {$existingToday->status}.",
                ]);
            }
        }

        if (! $skipDeviceBinding) {
            $this->deviceBindingService->assertMatchesBoundDevice($member, $deviceFingerprint);
        }

        $methodValidation = $this->validateCaptureRequirements(
            member: $member,
            policy: $policy,
            method: $method,
            at: $now,
            photo: $photo,
            ipAddress: $ipAddress,
            latitude: $latitude,
            longitude: $longitude,
            livenessMeta: $livenessMeta,
            isMockLocation: $isMockLocation,
            actorUser: $actorUser,
            existingAttendance: $existingToday,
            action: 'check_in',
            kioskQrToken: $kioskQrToken,
        );

        $usedMonthlyTolerance = $this->getMonthlyUsedToleranceMinutes($member, $now);

        try {
            $evaluation = $this->policyEvaluatorService->evaluate(
                policy: $policy,
                checkInAt: $now,
                checkOutAt: null,
                usedMonthlyLateMinutes: $usedMonthlyTolerance,
                shiftCode: $shiftCode,
                resolvedSchedule: $resolvedSchedule,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'shift_code' => $exception->getMessage(),
            ]);
        }

        $photoPath = $photo instanceof UploadedFile
            ? $this->storeSelfiePhoto($photo, $member, 'check-in', $now)
            : null;

        try {
            $attendance = DB::transaction(function () use (
                $member,
                $policy,
                $existingToday,
                $attendanceDate,
                $now,
                $method,
                $photoPath,
                $clientUuid,
                $deviceFingerprint,
                $deviceLabel,
                $userAgent,
                $livenessMeta,
                $clientRecordedAt,
                $notes,
                $latitude,
                $longitude,
                $accuracyMeters,
                $ipAddress,
                $methodValidation,
                $evaluation,
                $resolvedSchedule,
                $actorUser,
                $isOfflineSync,
                $offlinePayloadSignature,
                $skipDeviceBinding,
            ): Attendance {
                $status = $evaluation['status'] === 'late'
                    ? Attendance::STATUS_LATE
                    : Attendance::STATUS_PRESENT;
                $resolvedWorkPattern = in_array($evaluation['work_pattern'], AttendancePolicy::PATTERNS, true)
                    ? $evaluation['work_pattern']
                    : $policy->work_pattern;

                $attributes = [
                    'client_uuid' => $clientUuid,
                    'member_id' => $member->id,
                    'unit_id' => $member->unit_id,
                    'policy_id' => $policy->id,
                    'attendance_date' => $attendanceDate,
                    'work_pattern' => $resolvedWorkPattern,
                    'shift_code' => $evaluation['matched_shift_code'],
                    'check_in_at' => $now,
                    'check_in_method' => $method,
                    'check_in_photo_path' => $photoPath,
                    'status' => $status,
                    'late_minutes' => $evaluation['unexcused_late_minutes'],
                    'early_leave_minutes' => 0,
                    'worked_minutes' => 0,
                    'geo_data' => [
                        'check_in' => [
                            'latitude' => $latitude,
                            'longitude' => $longitude,
                            'accuracy_meters' => $accuracyMeters,
                            'ip_address' => $ipAddress,
                            'distance_meters' => $methodValidation['distance_meters'],
                        ],
                    ],
                    'device_fingerprint' => $deviceFingerprint,
                    'liveness_meta' => $livenessMeta,
                    'integrity_flags' => array_filter([
                        'schedule_source' => $resolvedSchedule->source,
                        'evaluation' => $this->extractEvaluationFlags($evaluation),
                        'anomalies' => $methodValidation['anomalies'],
                        'kiosk' => $methodValidation['kiosk_meta'] !== null
                            ? ['check_in' => $methodValidation['kiosk_meta']]
                            : null,
                    ], static fn (mixed $value): bool => $value !== null),
                    'is_offline_sync' => $isOfflineSync,
                    'client_recorded_at' => $clientRecordedAt,
                    'offline_payload_signature' => $offlinePayloadSignature,
                    'notes' => $notes,
                ];

                /** @var Attendance $attendance */
                $attendance = Attendance::withoutAuditing(function () use ($existingToday, $attributes): Attendance {
                    if ($existingToday instanceof Attendance) {
                        $existingToday->update($attributes);

                        return $existingToday->refresh();
                    }

                    return Attendance::query()->create($attributes);
                });

                if (! $skipDeviceBinding) {
                    $this->deviceBindingService->bindOrTouchDevice(
                        member: $member,
                        incomingFingerprint: $deviceFingerprint,
                        deviceLabel: $deviceLabel,
                        userAgent: $userAgent,
                        at: $now,
                        actorUser: $actorUser,
                    );
                }

                $this->auditTrailService->record(
                    action: AuditTrail::ACTION_CREATED,
                    auditableType: Attendance::class,
                    auditableId: $attendance->id,
                    auditableLabel: $attendance->auditLabel(),
                    summary: "Check-in pegawai {$member->name} ({$method}, status: {$status}).",
                    after: [
                        'attendance_date' => $attendanceDate,
                        'check_in_at' => $now->toIso8601String(),
                        'check_in_method' => $method,
                        'status' => $status,
                        'late_minutes' => $attendance->late_minutes,
                        'policy_id' => $policy->id,
                        'device_fingerprint' => $deviceFingerprint,
                    ],
                    metadata: [
                        'event' => 'check_in',
                        'work_pattern' => $policy->work_pattern,
                        'shift_code' => $evaluation['matched_shift_code'],
                    ],
                    actorMember: $member,
                );

                if ($methodValidation['geofence_bypassed'] && is_array($methodValidation['bypass_meta'])) {
                    $this->locationIntegrityService->recordAuditedBypass(
                        attendance: $attendance,
                        member: $member,
                        bypassMeta: $methodValidation['bypass_meta'],
                        actorUser: $actorUser,
                    );
                }

                return $attendance->refresh();
            });

            $this->dispatchFraudAnalysisJob(
                attendance: $attendance,
                actorUser: $actorUser,
                trigger: $isOfflineSync ? 'offline_sync' : 'check_in',
            );

            return $attendance->refresh();
        } catch (Throwable $exception) {
            if ($photoPath !== null) {
                Storage::disk('local')->delete($photoPath);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function checkOut(
        Member $member,
        array $payload,
        ?UploadedFile $photo = null,
        ?string $ipAddress = null,
        ?CarbonInterface $at = null,
        ?User $actorUser = null,
        ?string $userAgent = null,
        bool $isOfflineSync = false,
        ?string $offlinePayloadSignature = null,
        bool $skipDeviceBinding = false,
    ): Attendance {
        $this->ensureMemberIsActive($member);

        $preferredPolicy = $this->policyManagementService->resolvePolicyForMember($member);
        $preferredTimezone = $preferredPolicy instanceof AttendancePolicy
            ? $preferredPolicy->timezone()
            : AttendancePolicy::resolveTimezone();
        $now = ($at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now())
            ->setTimezone($preferredTimezone);
        $attendance = $this->resolveOpenAttendanceForCheckOut($member, $now);

        if (! $attendance->check_in_at instanceof CarbonInterface) {
            throw ValidationException::withMessages([
                'check_out' => 'Catatan check-in tidak valid untuk dilakukan check-out.',
            ]);
        }

        $policy = $attendance->policy instanceof AttendancePolicy
            ? $attendance->policy
            : $this->resolvePolicyOrFail($member);

        $now = $now->setTimezone($policy->timezone());
        $checkInAt = CarbonImmutable::instance($attendance->check_in_at)->setTimezone($policy->timezone());

        if ($now->lessThan($checkInAt)) {
            throw ValidationException::withMessages([
                'check_out' => 'Waktu check-out tidak boleh lebih awal daripada waktu check-in.',
            ]);
        }

        $method = (string) ($payload['method'] ?? '');
        $clientUuid = $this->normalizeNullableString($payload['client_uuid'] ?? null);
        $deviceFingerprint = $this->normalizeNullableString($payload['device_fingerprint'] ?? null);
        $deviceLabel = $this->normalizeNullableString($payload['device_label'] ?? null);
        $kioskQrToken = $this->normalizeNullableString($payload['kiosk_qr_token'] ?? null);
        $notes = $this->normalizeNullableString($payload['notes'] ?? null);
        $latitude = is_numeric($payload['latitude'] ?? null) ? (float) $payload['latitude'] : null;
        $longitude = is_numeric($payload['longitude'] ?? null) ? (float) $payload['longitude'] : null;
        $accuracyMeters = is_numeric($payload['accuracy_meters'] ?? null) ? (float) $payload['accuracy_meters'] : null;
        $isMockLocation = filter_var($payload['is_mock_location'] ?? false, FILTER_VALIDATE_BOOLEAN);
        /** @var array<string, mixed>|null $livenessMeta */
        $livenessMeta = is_array($payload['liveness_meta'] ?? null) ? $payload['liveness_meta'] : null;

        if (! $skipDeviceBinding) {
            $this->deviceBindingService->assertMatchesBoundDevice($member, $deviceFingerprint);
        }

        $methodValidation = $this->validateCaptureRequirements(
            member: $member,
            policy: $policy,
            method: $method,
            at: $now,
            photo: $photo,
            ipAddress: $ipAddress,
            latitude: $latitude,
            longitude: $longitude,
            livenessMeta: $livenessMeta,
            isMockLocation: $isMockLocation,
            actorUser: $actorUser,
            existingAttendance: $attendance,
            action: 'check_out',
            kioskQrToken: $kioskQrToken,
        );

        $priorMonthlyTolerance = $this->getMonthlyUsedToleranceMinutes($member, $checkInAt, $attendance->id);
        $resolvedSchedule = $this->scheduleResolverService->resolveForMemberOnDate($member, $checkInAt);

        try {
            $evaluation = $this->policyEvaluatorService->evaluate(
                policy: $policy,
                checkInAt: $checkInAt,
                checkOutAt: $now,
                usedMonthlyLateMinutes: $priorMonthlyTolerance,
                shiftCode: $attendance->shift_code,
                resolvedSchedule: $resolvedSchedule,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'check_out' => $exception->getMessage(),
            ]);
        }

        $photoPath = $photo instanceof UploadedFile
            ? $this->storeSelfiePhoto($photo, $member, 'check-out', $now)
            : null;

        $workedMinutes = $evaluation['net_worked_minutes'] ?? $evaluation['gross_worked_minutes'] ?? 0;
        $earlyLeaveMinutes = $evaluation['early_leave_minutes'] ?? 0;

        $nextStatus = $attendance->status === Attendance::STATUS_LATE
            ? Attendance::STATUS_LATE
            : ($earlyLeaveMinutes > 0 ? Attendance::STATUS_EARLY_LEAVE : Attendance::STATUS_PRESENT);

        try {
            $updated = DB::transaction(function () use (
                $attendance,
                $member,
                $now,
                $method,
                $photoPath,
                $deviceFingerprint,
                $deviceLabel,
                $userAgent,
                $livenessMeta,
                $notes,
                $latitude,
                $longitude,
                $accuracyMeters,
                $ipAddress,
                $methodValidation,
                $evaluation,
                $resolvedSchedule,
                $workedMinutes,
                $earlyLeaveMinutes,
                $nextStatus,
                $actorUser,
                $clientUuid,
                $isOfflineSync,
                $offlinePayloadSignature,
                $skipDeviceBinding,
            ): Attendance {
                $before = [
                    'check_out_at' => $attendance->check_out_at?->toIso8601String(),
                    'check_out_method' => $attendance->check_out_method,
                    'status' => $attendance->status,
                    'early_leave_minutes' => $attendance->early_leave_minutes,
                    'worked_minutes' => $attendance->worked_minutes,
                ];

                $geoData = is_array($attendance->geo_data) ? $attendance->geo_data : [];
                $geoData['check_out'] = [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'accuracy_meters' => $accuracyMeters,
                    'ip_address' => $ipAddress,
                    'distance_meters' => $methodValidation['distance_meters'],
                ];

                $existingLiveness = is_array($attendance->liveness_meta) ? $attendance->liveness_meta : null;
                $mergedLiveness = $existingLiveness;
                if ($livenessMeta !== null) {
                    $mergedLiveness = $existingLiveness ?? [];
                    $mergedLiveness['check_out'] = $livenessMeta;
                }

                $integrityFlags = is_array($attendance->integrity_flags) ? $attendance->integrity_flags : [];
                $integrityFlags['schedule_source'] = $resolvedSchedule->source;
                $integrityFlags['evaluation'] = $this->extractEvaluationFlags($evaluation);
                /** @var array<int, string> $existingAnomalies */
                $existingAnomalies = is_array($integrityFlags['anomalies'] ?? null)
                    ? $integrityFlags['anomalies']
                    : [];
                $integrityFlags['anomalies'] = array_values(array_unique(array_merge(
                    $existingAnomalies,
                    $methodValidation['anomalies'],
                )));

                if ($methodValidation['kiosk_meta'] !== null) {
                    $existingKioskFlags = is_array($integrityFlags['kiosk'] ?? null)
                        ? $integrityFlags['kiosk']
                        : [];
                    $integrityFlags['kiosk'] = array_merge($existingKioskFlags, [
                        'check_out' => $methodValidation['kiosk_meta'],
                    ]);
                }

                if ($isOfflineSync) {
                    $existingOfflineSync = is_array($integrityFlags['offline_sync'] ?? null)
                        ? $integrityFlags['offline_sync']
                        : [];
                    $integrityFlags['offline_sync'] = array_merge($existingOfflineSync, [
                        'check_out_client_uuid' => $clientUuid,
                        'check_out_signature' => $offlinePayloadSignature,
                    ]);
                }

                $updates = [
                    'check_out_at' => $now,
                    'check_out_method' => $method,
                    'check_out_photo_path' => $photoPath ?? $attendance->check_out_photo_path,
                    'status' => $nextStatus,
                    'early_leave_minutes' => $earlyLeaveMinutes,
                    'worked_minutes' => $workedMinutes,
                    'geo_data' => $geoData,
                    'liveness_meta' => $mergedLiveness,
                    'integrity_flags' => $integrityFlags,
                ];

                if ($isOfflineSync) {
                    $updates['is_offline_sync'] = true;
                    if ($attendance->offline_payload_signature === null && $offlinePayloadSignature !== null) {
                        $updates['offline_payload_signature'] = $offlinePayloadSignature;
                    }
                }

                if ($attendance->device_fingerprint === null && $deviceFingerprint !== null) {
                    $updates['device_fingerprint'] = $deviceFingerprint;
                }

                if ($notes !== null) {
                    $updates['notes'] = $notes;
                }

                Attendance::withoutAuditing(function () use ($attendance, $updates): void {
                    $attendance->update($updates);
                });

                $updated = $attendance->refresh();

                if (! $skipDeviceBinding) {
                    $this->deviceBindingService->bindOrTouchDevice(
                        member: $member,
                        incomingFingerprint: $deviceFingerprint,
                        deviceLabel: $deviceLabel,
                        userAgent: $userAgent,
                        at: $now,
                        actorUser: $actorUser,
                    );
                }

                $this->auditTrailService->record(
                    action: AuditTrail::ACTION_UPDATED,
                    auditableType: Attendance::class,
                    auditableId: $updated->id,
                    auditableLabel: $updated->auditLabel(),
                    summary: "Check-out pegawai {$member->name} ({$method}, durasi kerja: {$workedMinutes} menit).",
                    before: $before,
                    after: [
                        'check_out_at' => $now->toIso8601String(),
                        'check_out_method' => $method,
                        'status' => $nextStatus,
                        'early_leave_minutes' => $earlyLeaveMinutes,
                        'worked_minutes' => $workedMinutes,
                    ],
                    metadata: [
                        'event' => 'check_out',
                        'target_duration_met' => $evaluation['target_duration_met'],
                        'overtime_minutes' => $evaluation['overtime_minutes'],
                    ],
                    actorMember: $member,
                );

                if ($methodValidation['geofence_bypassed'] && is_array($methodValidation['bypass_meta'])) {
                    $this->locationIntegrityService->recordAuditedBypass(
                        attendance: $updated,
                        member: $member,
                        bypassMeta: $methodValidation['bypass_meta'],
                        actorUser: $actorUser,
                    );
                }

                return $updated;
            });

            $this->dispatchFraudAnalysisJob(
                attendance: $updated,
                actorUser: $actorUser,
                trigger: $isOfflineSync ? 'offline_sync' : 'check_out',
            );

            return $updated->refresh();
        } catch (Throwable $exception) {
            if ($photoPath !== null) {
                Storage::disk('local')->delete($photoPath);
            }

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function formatAttendance(Attendance $attendance): array
    {
        return [
            'id' => $attendance->id,
            'client_uuid' => $attendance->client_uuid,
            'attendance_date' => $attendance->attendance_date->toDateString(),
            'work_pattern' => $attendance->work_pattern,
            'shift_code' => $attendance->shift_code,
            'check_in_at' => $attendance->check_in_at?->toIso8601String(),
            'check_out_at' => $attendance->check_out_at?->toIso8601String(),
            'check_in_method' => $attendance->check_in_method,
            'check_out_method' => $attendance->check_out_method,
            'has_check_in_photo' => $attendance->check_in_photo_path !== null,
            'has_check_out_photo' => $attendance->check_out_photo_path !== null,
            'status' => $attendance->status,
            'late_minutes' => $attendance->late_minutes,
            'early_leave_minutes' => $attendance->early_leave_minutes,
            'worked_minutes' => $attendance->worked_minutes,
            'is_offline_sync' => $attendance->is_offline_sync,
            'integrity_flags' => $attendance->integrity_flags,
            'notes' => $attendance->notes,
        ];
    }

    private function ensureMemberIsActive(Member $member): void
    {
        if (! $member->is_active || $member->status !== 'active') {
            throw ValidationException::withMessages([
                'member' => 'Hanya pegawai aktif yang dapat mencatat kehadiran.',
            ]);
        }
    }

    private function resolvePolicyOrFail(Member $member): AttendancePolicy
    {
        $policy = $this->policyManagementService->resolvePolicyForMember($member);

        if (! $policy instanceof AttendancePolicy) {
            throw ValidationException::withMessages([
                'policy' => 'Belum ada kebijakan presensi aktif yang berlaku untuk akun Anda.',
            ]);
        }

        return $policy;
    }

    /**
     * @param  array<string, mixed>|null  $livenessMeta
     * @return array{
     *     distance_meters: float|null,
     *     geofence_bypassed: bool,
     *     anomalies: array<int, string>,
     *     bypass_meta: array<string, mixed>|null,
     *     kiosk_meta: array<string, mixed>|null,
     * }
     */
    private function validateCaptureRequirements(
        Member $member,
        AttendancePolicy $policy,
        string $method,
        CarbonInterface $at,
        ?UploadedFile $photo,
        ?string $ipAddress,
        ?float $latitude,
        ?float $longitude,
        ?array $livenessMeta = null,
        bool $isMockLocation = false,
        ?User $actorUser = null,
        ?Attendance $existingAttendance = null,
        string $action = 'check_in',
        ?string $kioskQrToken = null,
    ): array {
        $validation = $this->locationIntegrityService->validateAndEnforce(
            member: $member,
            policy: $policy,
            method: $method,
            at: $at,
            ipAddress: $ipAddress,
            latitude: $latitude,
            longitude: $longitude,
            isMockLocation: $isMockLocation,
            actorUser: $actorUser,
            existingAttendance: $existingAttendance,
            action: $action,
        );

        if ($method === AttendancePolicy::METHOD_GPS_SELFIE) {
            if (! $photo instanceof UploadedFile) {
                throw ValidationException::withMessages([
                    'photo' => 'Foto selfie wajib diunggah saat menggunakan metode GPS + Selfie.',
                ]);
            }

            $this->validateLivenessMeta($livenessMeta);
        }

        $kioskMeta = null;

        if ($method === AttendancePolicy::METHOD_QR_KIOSK) {
            if ($kioskQrToken === null || $kioskQrToken === '') {
                throw ValidationException::withMessages([
                    'kiosk_qr_token' => 'Token QR Kiosk wajib dipindai saat menggunakan metode QR Kiosk.',
                ]);
            }

            $verifiedKiosk = $this->kioskQrService->validateQrToken($kioskQrToken, $at);
            $kioskMeta = [
                'device_id' => $verifiedKiosk['device']->id,
                'device_name' => $verifiedKiosk['device']->name,
                'unit_id' => $verifiedKiosk['device']->unit_id,
                'window' => $verifiedKiosk['window'],
                'drift_windows' => $verifiedKiosk['drift_windows'],
            ];
        }

        return array_merge($validation, [
            'kiosk_meta' => $kioskMeta,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $livenessMeta
     */
    private function validateLivenessMeta(?array $livenessMeta): void
    {
        if ($livenessMeta === null || $livenessMeta === []) {
            throw ValidationException::withMessages([
                'liveness_meta' => 'Verifikasi liveness wajah wajib diselesaikan saat menggunakan metode GPS + Selfie.',
            ]);
        }

        if (($livenessMeta['passed'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'liveness_meta' => 'Verifikasi liveness wajah belum dinyatakan lulus.',
            ]);
        }

        $confidence = $livenessMeta['confidence'] ?? null;
        if (! is_numeric($confidence) || (float) $confidence < self::MIN_LIVENESS_CONFIDENCE || (float) $confidence > 1.0) {
            throw ValidationException::withMessages([
                'liveness_meta' => 'Skor kepercayaan liveness tidak memenuhi ambang batas minimum.',
            ]);
        }

        $challenges = $livenessMeta['challenges'] ?? null;
        if (! is_array($challenges) || $challenges === []) {
            throw ValidationException::withMessages([
                'liveness_meta' => 'Daftar tantangan gerakan liveness wajib disertakan.',
            ]);
        }

        foreach ($challenges as $challenge) {
            if (! is_string($challenge) || ! in_array($challenge, self::ALLOWED_LIVENESS_CHALLENGES, true)) {
                throw ValidationException::withMessages([
                    'liveness_meta' => 'Jenis tantangan gerakan liveness tidak valid.',
                ]);
            }
        }

        $durationMs = $livenessMeta['duration_ms'] ?? null;
        if (! is_numeric($durationMs) || (int) $durationMs <= 0) {
            throw ValidationException::withMessages([
                'liveness_meta' => 'Durasi verifikasi liveness tidak valid.',
            ]);
        }
    }

    private function findTodayOrOpenAttendance(Member $member, CarbonImmutable $now): ?Attendance
    {
        $today = Attendance::query()
            ->where('member_id', $member->id)
            ->whereDate('attendance_date', $now->toDateString())
            ->first();

        if ($today instanceof Attendance) {
            return $today;
        }

        return $this->findOpenOvernightShiftAttendance($member, $now);
    }

    private function resolveOpenAttendanceForCheckOut(Member $member, CarbonImmutable $now): Attendance
    {
        $today = Attendance::query()
            ->where('member_id', $member->id)
            ->whereDate('attendance_date', $now->toDateString())
            ->first();

        if ($today instanceof Attendance) {
            if ($today->check_out_at !== null) {
                throw ValidationException::withMessages([
                    'check_out' => 'Anda sudah melakukan check-out untuk presensi hari ini.',
                ]);
            }

            if ($today->check_in_at !== null) {
                return $today;
            }
        }

        $overnight = $this->findOpenOvernightShiftAttendance($member, $now);

        if ($overnight instanceof Attendance) {
            return $overnight;
        }

        throw ValidationException::withMessages([
            'check_out' => 'Tidak ditemukan catatan check-in aktif yang dapat di-check-out.',
        ]);
    }

    private function findOpenOvernightShiftAttendance(Member $member, CarbonImmutable $now): ?Attendance
    {
        $yesterday = Attendance::query()
            ->where('member_id', $member->id)
            ->where('work_pattern', AttendancePolicy::PATTERN_SHIFT)
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->whereDate('attendance_date', $now->subDay()->toDateString())
            ->first();

        if (
            $yesterday instanceof Attendance
            && $yesterday->check_in_at instanceof CarbonInterface
            && $yesterday->check_in_at->diffInHours($now) <= 20
        ) {
            return $yesterday;
        }

        return null;
    }

    private function getMonthlyUsedToleranceMinutes(
        Member $member,
        CarbonImmutable $reference,
        ?int $excludeAttendanceId = null,
    ): int {
        $query = Attendance::query()
            ->where('member_id', $member->id)
            ->whereYear('attendance_date', $reference->year)
            ->whereMonth('attendance_date', $reference->month);

        if ($excludeAttendanceId !== null) {
            $query->where('id', '!=', $excludeAttendanceId);
        }

        $used = 0;

        foreach ($query->get(['integrity_flags']) as $record) {
            $flags = $record->integrity_flags;
            if (! is_array($flags)) {
                continue;
            }

            $evaluation = $flags['evaluation'] ?? null;
            if (is_array($evaluation)) {
                $used += max(0, (int) ($evaluation['consumed_monthly_tolerance_minutes'] ?? 0));
            }
        }

        return $used;
    }

    private function storeSelfiePhoto(
        UploadedFile $photo,
        Member $member,
        string $prefix,
        CarbonImmutable $timestamp,
    ): string {
        $extension = strtolower($photo->getClientOriginalExtension() ?: ($photo->guessExtension() ?? 'jpg'));
        $directory = sprintf('attendance/selfies/%s/%d', $timestamp->format('Y/m'), $member->id);
        $filename = sprintf('%s-%s.%s', $prefix, strtolower((string) Str::ulid()), $extension);

        $path = $photo->storeAs($directory, $filename, 'local');

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages([
                'photo' => 'Gagal menyimpan swafoto presensi ke penyimpanan tenant.',
            ]);
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>  $evaluation
     * @return array<string, mixed>
     */
    private function extractEvaluationFlags(array $evaluation): array
    {
        return [
            'status' => $evaluation['status'],
            'raw_late_minutes' => $evaluation['raw_late_minutes'],
            'tolerated_late_minutes' => $evaluation['tolerated_late_minutes'],
            'unexcused_late_minutes' => $evaluation['unexcused_late_minutes'],
            'consumed_monthly_tolerance_minutes' => $evaluation['consumed_monthly_tolerance_minutes'],
            'remaining_monthly_tolerance_minutes' => $evaluation['remaining_monthly_tolerance_minutes'],
            'monthly_quota_exceeded' => $evaluation['monthly_quota_exceeded'],
            'matched_shift_code' => $evaluation['matched_shift_code'],
            'matched_shift_name' => $evaluation['matched_shift_name'],
            'scheduled_start_at' => $evaluation['scheduled_start_at'],
            'scheduled_end_at' => $evaluation['scheduled_end_at'],
            'required_daily_minutes' => $evaluation['required_daily_minutes'],
            'target_duration_met' => $evaluation['target_duration_met'],
            'overtime_minutes' => $evaluation['overtime_minutes'],
        ];
    }

    private function dispatchFraudAnalysisJob(Attendance $attendance, ?User $actorUser, string $trigger): void
    {
        $tenant = tenancy()->initialized ? tenancy()->tenant : null;
        $tenantId = $tenant instanceof Tenant ? (string) $tenant->getTenantKey() : null;

        AnalyzeAttendanceFraudJob::dispatch(
            attendanceId: $attendance->id,
            actorUserId: $actorUser?->id,
            trigger: $trigger,
            tenantId: $tenantId,
        )->afterCommit();
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
