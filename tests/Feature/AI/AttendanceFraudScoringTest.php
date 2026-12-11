<?php

declare(strict_types=1);

use App\Jobs\AI\AnalyzeAttendanceFraudJob;
use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\Attendance;
use App\Models\AttendanceFraudAssessment;
use App\Models\AttendancePolicy;
use App\Models\LocationAnomaly;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\AI\AttendanceFraudScoringService;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\Drivers\MockAiDriver;
use App\Services\Attendance\AttendanceCheckInService;
use App\Services\Attendance\OfflineAttendanceSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    MockAiDriver::resetFake();

    if (tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach ($createdTenants as $tenant) {
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

/**
 * @param  array<int, Tenant>  $createdTenants
 * @return array{tenant: Tenant, user: User, member: Member, unit: Unit, policy: AttendancePolicy}
 */
function setupFraudTestTenant(array &$createdTenants, string $prefix = 'frd'): array
{
    $slug = $prefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $user = User::factory()->create();
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);

    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();
    $user->assignRole($memberRole);

    $unit = Unit::query()->create([
        'name' => 'Bidang Operasional',
        'code' => 'OPS',
        'is_active' => true,
    ]);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-'.strtoupper($prefix),
        'name' => $user->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $policy = AttendancePolicy::query()->create([
        'name' => 'Kebijakan Fraud Test',
        'code' => 'POL-FRD',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
        'rules_json' => [
            'timezone' => 'Asia/Jakarta',
            'fixed' => [
                'start_time' => '08:00',
                'end_time' => '17:00',
                'break_minutes' => 60,
            ],
            'late_tolerance_minutes' => 15,
            'monthly_late_tolerance_minutes' => 60,
            'allowed_methods' => [
                AttendancePolicy::METHOD_GPS_SELFIE,
                AttendancePolicy::METHOD_BROWSER_REMOTE,
            ],
            'geofence' => [
                'enabled' => true,
                'latitude' => -6.200000,
                'longitude' => 106.816666,
                'radius_meters' => 200,
            ],
        ],
    ]);

    return [
        'tenant' => $tenant,
        'user' => $user,
        'member' => $member,
        'unit' => $unit,
        'policy' => $policy,
    ];
}

it('dispatches AnalyzeAttendanceFraudJob on check-in, check-out, and offline sync', function () use (&$createdTenants): void {
    $ctx = setupFraudTestTenant($createdTenants, 'frdq');
    Queue::fake([AnalyzeAttendanceFraudJob::class]);

    /** @var AttendanceCheckInService $checkInService */
    $checkInService = app(AttendanceCheckInService::class);
    /** @var OfflineAttendanceSyncService $offlineSyncService */
    $offlineSyncService = app(OfflineAttendanceSyncService::class);

    $checkInAt = CarbonImmutable::parse('2026-12-10 07:55:00', 'Asia/Jakarta');
    $attendance = $checkInService->checkIn(
        member: $ctx['member'],
        payload: [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => 'fp-queue-test-01',
        ],
        at: $checkInAt,
        actorUser: $ctx['user'],
    );

    Queue::assertPushed(AnalyzeAttendanceFraudJob::class, function (AnalyzeAttendanceFraudJob $job) use ($attendance, $ctx): bool {
        return $job->attendanceId === $attendance->id
            && $job->actorUserId === $ctx['user']->id
            && $job->trigger === 'check_in'
            && $job->tenantId === $ctx['tenant']->id;
    });

    $checkOutAt = CarbonImmutable::parse('2026-12-10 17:05:00', 'Asia/Jakarta');
    $checkInService->checkOut(
        member: $ctx['member'],
        payload: [
            'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
            'device_fingerprint' => 'fp-queue-test-01',
        ],
        at: $checkOutAt,
        actorUser: $ctx['user'],
    );

    Queue::assertPushed(AnalyzeAttendanceFraudJob::class, function (AnalyzeAttendanceFraudJob $job) use ($attendance): bool {
        return $job->attendanceId === $attendance->id
            && $job->trigger === 'check_out';
    });

    // Offline sync on the next day must dispatch with trigger = offline_sync.
    $offlineNow = CarbonImmutable::parse('2026-12-11 09:00:00', 'Asia/Jakarta');
    $recordedAt = CarbonImmutable::parse('2026-12-11 07:50:00', 'Asia/Jakarta');
    $token = $offlineSyncService->issueSigningToken($ctx['user'], $ctx['member'], $offlineNow);
    $clientUuid = (string) Str::uuid();
    $signature = OfflineAttendanceSyncService::signPayload(
        secret: $token['secret'],
        clientUuid: $clientUuid,
        memberId: $ctx['member']->id,
        action: 'check_in',
        clientRecordedAt: $recordedAt->toIso8601String(),
        latitude: null,
        longitude: null,
        deviceFingerprint: 'fp-queue-test-01',
    );

    $syncResult = $offlineSyncService->syncBatch(
        user: $ctx['user'],
        member: $ctx['member'],
        items: [
            [
                'client_uuid' => $clientUuid,
                'action' => 'check_in',
                'method' => AttendancePolicy::METHOD_BROWSER_REMOTE,
                'client_recorded_at' => $recordedAt->toIso8601String(),
                'device_fingerprint' => 'fp-queue-test-01',
                'signature' => $signature,
            ],
        ],
        now: $offlineNow,
    );

    expect($syncResult['summary']['synced'])->toBe(1);
    $syncedAttendanceId = $syncResult['results'][0]['attendance_id'];

    Queue::assertPushed(AnalyzeAttendanceFraudJob::class, function (AnalyzeAttendanceFraudJob $job) use ($syncedAttendanceId): bool {
        return $job->attendanceId === $syncedAttendanceId
            && $job->trigger === 'offline_sync';
    });
});

it('runs synchronous mock scoring on selfie check-in, stores att_fraud_assessments, updates fraud_score, and logs central usage', function () use (&$createdTenants): void {
    $ctx = setupFraudTestTenant($createdTenants, 'frds');

    /** @var AttendanceCheckInService $checkInService */
    $checkInService = app(AttendanceCheckInService::class);
    $photo = UploadedFile::fake()->image('selfie-checkin.jpg', 320, 240);

    $attendance = $checkInService->checkIn(
        member: $ctx['member'],
        payload: [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.200010,
            'longitude' => 106.816670,
            'device_fingerprint' => 'fp-selfie-01',
            'liveness_meta' => [
                'passed' => true,
                'confidence' => 0.94,
                'duration_ms' => 1850,
                'challenges' => ['blink', 'turn_left'],
                'completed_challenges' => ['blink', 'turn_left'],
            ],
        ],
        photo: $photo,
        at: CarbonImmutable::parse('2026-12-10 07:52:00', 'Asia/Jakarta'),
        actorUser: $ctx['user'],
    );

    $attendance->refresh();
    $assessment = $attendance->fraudAssessment;

    expect($assessment)->toBeInstanceOf(AttendanceFraudAssessment::class)
        ->and($assessment->member_id)->toBe($ctx['member']->id)
        ->and($assessment->risk_score)->toBe(0.0)
        ->and($assessment->risk_level)->toBe(AttendanceFraudAssessment::RISK_LOW)
        ->and($assessment->review_status)->toBe(AttendanceFraudAssessment::REVIEW_PENDING)
        ->and($assessment->model_name)->toBe(config('ai.drivers.mock.model'))
        ->and($assessment->analyzed_at)->not->toBeNull()
        ->and($assessment->signals_json['vision']['status'] ?? null)->toBe('analyzed')
        ->and($attendance->fraud_score)->toBe(0.0);

    $usageLog = AiUsageLog::query()
        ->where('tenant_id', $ctx['tenant']->id)
        ->where('feature', AiUsageLog::FEATURE_FRAUD_SCORING)
        ->latest('id')
        ->first();

    expect($usageLog)->not->toBeNull()
        ->and($usageLog->status)->toBe(AiUsageLog::STATUS_SUCCESS)
        ->and($usageLog->user_id)->toBe($ctx['user']->id);

    // Job must also succeed when invoked from a worker with tenancy not yet initialized.
    tenancy()->end();

    $job = new AnalyzeAttendanceFraudJob(
        attendanceId: $attendance->id,
        actorUserId: $ctx['user']->id,
        trigger: 'check_in',
        tenantId: $ctx['tenant']->id,
    );
    $job->handle(app(AttendanceFraudScoringService::class));

    expect(tenancy()->initialized)->toBeFalse();
});

it('elevates fraud risk score when mechanical timing, uniform liveness, location anomalies, and vision moire signals trigger', function () use (&$createdTenants): void {
    $ctx = setupFraudTestTenant($createdTenants, 'frdh');

    // Seed 3 prior days with near-identical mechanical check-in time & identical liveness duration.
    foreach ([7, 8, 9] as $day) {
        Attendance::withoutAuditing(function () use ($ctx, $day): void {
            Attendance::query()->create([
                'member_id' => $ctx['member']->id,
                'unit_id' => $ctx['unit']->id,
                'policy_id' => $ctx['policy']->id,
                'attendance_date' => sprintf('2026-12-%02d', $day),
                'work_pattern' => AttendancePolicy::PATTERN_FIXED,
                'check_in_at' => CarbonImmutable::parse(sprintf('2026-12-%02d 07:59:00', $day), 'Asia/Jakarta'),
                'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
                'status' => Attendance::STATUS_PRESENT,
                'liveness_meta' => [
                    'passed' => true,
                    'confidence' => 0.88,
                    'duration_ms' => 1200,
                ],
            ]);
        });
    }

    $photoPath = 'attendance/selfies/2026/12/suspicious-moire.jpg';
    Storage::disk('local')->put($photoPath, 'fake-moire-jpeg-bytes');

    $targetAttendance = Attendance::withoutAuditing(function () use ($ctx, $photoPath): Attendance {
        return Attendance::query()->create([
            'member_id' => $ctx['member']->id,
            'unit_id' => $ctx['unit']->id,
            'policy_id' => $ctx['policy']->id,
            'attendance_date' => '2026-12-10',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse('2026-12-10 07:59:01', 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'check_in_photo_path' => $photoPath,
            'status' => Attendance::STATUS_PRESENT,
            'liveness_meta' => [
                'passed' => true,
                'confidence' => 0.65,
                'duration_ms' => 1205,
            ],
            'integrity_flags' => [
                'anomalies' => [LocationAnomaly::TYPE_OUTSIDE_GEOFENCE],
            ],
        ]);
    });

    LocationAnomaly::query()->create([
        'member_id' => $ctx['member']->id,
        'attendance_id' => $targetAttendance->id,
        'anomaly_type' => LocationAnomaly::TYPE_OUTSIDE_GEOFENCE,
        'distance_meters' => 1450.5,
    ]);

    MockAiDriver::fake(fn (): AiResponse => new AiResponse(
        text: '{"screen_moire_detected":true,"screen_moire_score":88,"scene_mismatch_detected":true,"scene_mismatch_score":72,"summary":"Terdeteksi pola moire layar monitor."}',
        json: [
            'screen_moire_detected' => true,
            'screen_moire_score' => 88,
            'scene_mismatch_detected' => true,
            'scene_mismatch_score' => 72,
            'summary' => 'Terdeteksi pola moire layar monitor.',
        ],
        model: 'mock-vision-high-risk',
        promptTokens: 120,
        completionTokens: 45,
    ));

    /** @var AttendanceFraudScoringService $scoringService */
    $scoringService = app(AttendanceFraudScoringService::class);
    $assessment = $scoringService->analyze($targetAttendance, $ctx['user']->id);

    $targetAttendance->refresh();

    expect($assessment->risk_score)->toBeGreaterThanOrEqual(80.0)
        ->and($assessment->risk_level)->toBe(AttendanceFraudAssessment::RISK_CRITICAL)
        ->and($assessment->signals_json['mechanical_timing']['triggered'] ?? false)->toBeTrue()
        ->and($assessment->signals_json['location_anomalies']['triggered'] ?? false)->toBeTrue()
        ->and($assessment->signals_json['uniform_liveness']['triggered'] ?? false)->toBeTrue()
        ->and($assessment->signals_json['vision']['screen_moire_detected'] ?? false)->toBeTrue()
        ->and($assessment->signals_json['vision']['scene_mismatch_detected'] ?? false)->toBeTrue()
        ->and($targetAttendance->fraud_score)->toBe($assessment->risk_score);
});

it('falls back to heuristic-only fraud scoring when tenant ai quota is exhausted', function () use (&$createdTenants): void {
    $ctx = setupFraudTestTenant($createdTenants, 'frdqe');

    AiQuota::query()->create([
        'tenant_id' => $ctx['tenant']->id,
        'period_month' => now()->format('Y-m'),
        'monthly_token_limit' => 50,
        'tokens_used' => 50,
        'is_enabled' => true,
    ]);

    /** @var AttendanceCheckInService $checkInService */
    $checkInService = app(AttendanceCheckInService::class);
    $photo = UploadedFile::fake()->image('quota-exhausted.jpg', 200, 200);

    $attendance = $checkInService->checkIn(
        member: $ctx['member'],
        payload: [
            'method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'latitude' => -6.200010,
            'longitude' => 106.816670,
            'device_fingerprint' => 'fp-quota-fallback',
            'liveness_meta' => [
                'passed' => true,
                'confidence' => 0.65,
                'duration_ms' => 180,
                'challenges' => ['blink'],
                'completed_challenges' => ['blink'],
            ],
        ],
        photo: $photo,
        at: CarbonImmutable::parse('2026-12-10 08:05:00', 'Asia/Jakarta'),
        actorUser: $ctx['user'],
    );

    $attendance->refresh();
    $assessment = $attendance->fraudAssessment;

    expect($assessment)->toBeInstanceOf(AttendanceFraudAssessment::class)
        ->and($assessment->model_name)->toBe(AttendanceFraudScoringService::HEURISTIC_ONLY_MODEL)
        ->and($assessment->signals_json['vision']['status'] ?? null)->toBe('skipped_ai_unavailable')
        ->and($assessment->signals_json['uniform_liveness']['triggered'] ?? false)->toBeTrue()
        ->and($assessment->risk_score)->toBe(30.0)
        ->and($assessment->risk_level)->toBe(AttendanceFraudAssessment::RISK_MEDIUM)
        ->and($attendance->fraud_score)->toBe(30.0);
});
