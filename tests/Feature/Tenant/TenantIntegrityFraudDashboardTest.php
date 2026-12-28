<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendanceFraudAssessment;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\LocationAnomaly;
use App\Models\Member;
use App\Models\MemberDevice;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach ($createdTenants as $tenant) {
        if (Tenant::query()->where('id', $tenant->id)->exists()) {
            File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
            $tenant->delete();
        }
    }

    $createdTenants = [];
});

/**
 * @param  array<int, Tenant>  $createdTenants
 */
function createTenantForIntegrityDashboard(array &$createdTenants, string $prefix = 'tfraud'): Tenant
{
    $slug = $prefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

/**
 * @return array{0: User, 1: Member}
 */
function createMemberForIntegrityDashboard(string $name, ?int $unitId, string $roleName, string $nip): array
{
    $user = User::factory()->create(['name' => $name]);
    $user->assignRole($roleName);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'name' => $name,
        'nip' => $nip,
        'position' => 'Staf',
        'unit_id' => $unitId,
        'status' => 'active',
        'is_active' => true,
    ]);

    return [$user, $member];
}

it('restricts integrity-fraud dashboard to tenant domain and auditor or admin users with dashboard.fraud.view', function () use (&$createdTenants): void {
    $tenant = createTenantForIntegrityDashboard($createdTenants, 'tfraudperm');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $centralHost = "http://{$baseDomain}";
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";

    $this->get("{$tenantHost}/dashboard/integrity-fraud")->assertRedirect();

    $centralUser = User::factory()->create();
    $this->actingAs($centralUser)
        ->get("{$centralHost}/dashboard/integrity-fraud")
        ->assertNotFound();

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);
        [$verifierUser] = createMemberForIntegrityDashboard('Verifikator Unit', $unit->id, 'verifier', 'VRF-01');
        [$memberUser] = createMemberForIntegrityDashboard('Staff Biasa', $unit->id, 'member', 'PGW-01');
        [$kioskUser] = createMemberForIntegrityDashboard('Akun Kiosk', null, 'kiosk', 'KSK-01');

        $auditorRole = Role::query()->create(['name' => 'auditor_integritas', 'guard_name' => 'web']);
        $auditorRole->givePermissionTo('dashboard.fraud.view');
        $auditorUser = User::factory()->create(['name' => 'Auditor Integritas']);
        $auditorUser->assignRole($auditorRole);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->actingAs($verifierUser)
        ->get("{$tenantHost}/dashboard/integrity-fraud")
        ->assertForbidden();

    $this->actingAs($memberUser)
        ->get("{$tenantHost}/dashboard/integrity-fraud")
        ->assertForbidden();

    $this->actingAs($kioskUser)
        ->get("{$tenantHost}/dashboard/integrity-fraud")
        ->assertForbidden();

    $this->withoutVite()
        ->actingAs($auditorUser)
        ->get("{$tenantHost}/dashboard/integrity-fraud")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/dashboards/integrity-fraud')
            ->where('metrics.pending_review_count', 0)
        );
});

it('accurately aggregates fraud risk distribution, 30d anomaly trend, device resets, manual overrides, and repeat offenders', function () use (&$createdTenants): void {
    $tenant = createTenantForIntegrityDashboard($createdTenants, 'tfraudagg');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";
    $now = CarbonImmutable::now('Asia/Jakarta');

    tenancy()->initialize($tenant);
    try {
        $policy = AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $unitOps = Unit::query()->create(['name' => 'Operasional', 'code' => 'OPS', 'is_active' => true]);
        [$adminUser, $adminMember] = createMemberForIntegrityDashboard('Admin Integritas', $unitOps->id, 'admin_tenant', 'ADM-01');
        [, $repeatMember] = createMemberForIntegrityDashboard('Pelanggar Berulang', $unitOps->id, 'member', 'PGW-77');
        [, $normalMember] = createMemberForIntegrityDashboard('Pegawai Normal', $unitOps->id, 'member', 'PGW-88');

        $attCritical = Attendance::query()->create([
            'member_id' => $repeatMember->id,
            'unit_id' => $unitOps->id,
            'policy_id' => $policy->id,
            'attendance_date' => $now->toDateString(),
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => $now->subHours(2),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'fraud_score' => 88.5,
            'is_offline_sync' => false,
        ]);

        $attHigh = Attendance::query()->create([
            'member_id' => $repeatMember->id,
            'unit_id' => $unitOps->id,
            'policy_id' => $policy->id,
            'attendance_date' => $now->subDay()->toDateString(),
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => $now->subDay()->subHours(2),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_LATE,
            'late_minutes' => 15,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'fraud_score' => 64.0,
            'is_offline_sync' => false,
        ]);

        $attLow = Attendance::query()->create([
            'member_id' => $normalMember->id,
            'unit_id' => $unitOps->id,
            'policy_id' => $policy->id,
            'attendance_date' => $now->toDateString(),
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => $now->subHours(3),
            'check_in_method' => AttendancePolicy::METHOD_WIFI_IP,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'fraud_score' => 12.0,
            'is_offline_sync' => false,
        ]);

        $criticalAssessment = AttendanceFraudAssessment::query()->create([
            'attendance_id' => $attCritical->id,
            'member_id' => $repeatMember->id,
            'risk_score' => 88.5,
            'risk_level' => AttendanceFraudAssessment::RISK_CRITICAL,
            'signals_json' => [
                'location_anomalies' => ['triggered' => true, 'score' => 45.0, 'summary' => 'Fake GPS terdeteksi'],
                'vision' => ['status' => 'analyzed', 'triggered' => true, 'score' => 43.5, 'summary' => 'Pola layar terdeteksi'],
            ],
            'model_name' => 'mock-vision',
            'analyzed_at' => $now->subHour(),
            'review_status' => AttendanceFraudAssessment::REVIEW_PENDING,
        ]);

        AttendanceFraudAssessment::query()->create([
            'attendance_id' => $attHigh->id,
            'member_id' => $repeatMember->id,
            'risk_score' => 64.0,
            'risk_level' => AttendanceFraudAssessment::RISK_HIGH,
            'signals_json' => [
                'mechanical_timing' => ['triggered' => true, 'score' => 64.0, 'summary' => 'Jam check-in identik'],
            ],
            'model_name' => 'heuristic-only',
            'analyzed_at' => $now->subDay(),
            'review_status' => AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD,
            'reviewed_by_member_id' => $adminMember->id,
            'reviewed_at' => $now->subHours(12),
        ]);

        AttendanceFraudAssessment::query()->create([
            'attendance_id' => $attLow->id,
            'member_id' => $normalMember->id,
            'risk_score' => 12.0,
            'risk_level' => AttendanceFraudAssessment::RISK_LOW,
            'signals_json' => [],
            'model_name' => 'heuristic-only',
            'analyzed_at' => $now->subHours(2),
            'review_status' => AttendanceFraudAssessment::REVIEW_PENDING,
        ]);

        LocationAnomaly::query()->create([
            'member_id' => $repeatMember->id,
            'attendance_id' => $attCritical->id,
            'anomaly_type' => LocationAnomaly::TYPE_MOCK_LOCATION,
            'distance_meters' => 1250.0,
        ]);

        LocationAnomaly::query()->create([
            'member_id' => $repeatMember->id,
            'attendance_id' => $attHigh->id,
            'anomaly_type' => LocationAnomaly::TYPE_OUTSIDE_GEOFENCE,
            'distance_meters' => 540.0,
            'resolved_at' => $now->subHours(5),
            'resolved_by_member_id' => $adminMember->id,
        ]);

        MemberDevice::query()->create([
            'member_id' => $repeatMember->id,
            'fingerprint_hash' => hash('sha256', 'old-device-1'),
            'device_label' => 'Android Lama',
            'bound_at' => $now->subDays(10),
            'revoked_at' => $now->subDays(2),
            'revoked_by_member_id' => $adminMember->id,
            'revoke_reason' => 'Ganti perangkat',
        ]);

        AuditTrail::query()->create([
            'actor_user_id' => $adminUser->id,
            'actor_member_id' => $adminMember->id,
            'actor_name' => $adminMember->name,
            'action' => AuditTrail::ACTION_UPDATED,
            'auditable_type' => Attendance::class,
            'auditable_id' => (string) $attHigh->id,
            'auditable_label' => $attHigh->auditLabel(),
            'summary' => 'Koreksi manual status presensi',
            'metadata_json' => ['event' => 'attendance_override', 'reason' => 'Verifikasi lapangan'],
            'created_at' => $now->subHours(4),
        ]);

        $criticalAssessmentId = $criticalAssessment->id;
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/integrity-fraud?range=30d")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/dashboards/integrity-fraud')
            ->where('range', '30d')
            ->where('review_status', 'pending')
            ->where('metrics.pending_review_count', 2)
            ->where('metrics.high_critical_pending_count', 1)
            ->where('metrics.total_assessed_in_range', 3)
            ->where('metrics.high_critical_in_range_count', 2)
            ->where('metrics.confirmed_fraud_in_range_count', 1)
            ->where('metrics.location_anomalies_in_range_count', 2)
            ->where('metrics.unresolved_anomalies_count', 1)
            ->where('metrics.device_resets_in_range_count', 1)
            ->where('metrics.manual_overrides_in_range_count', 1)
            ->has('risk_distribution', 4)
            ->where('risk_distribution.0.count', 1)
            ->where('risk_distribution.1.count', 0)
            ->where('risk_distribution.2.count', 1)
            ->where('risk_distribution.3.count', 1)
            ->has('anomaly_trend_series', 30)
            ->has('review_queue', 2)
            ->where('review_queue.0.member_name', 'Pelanggar Berulang')
            ->where('review_queue.0.fraud_assessment.risk_level', 'critical')
            ->has('top_repeat_offenders', 1)
            ->where('top_repeat_offenders.0.member_name', 'Pelanggar Berulang')
            ->where('top_repeat_offenders.0.confirmed_fraud_count', 1)
            ->where('top_repeat_offenders.0.anomaly_count', 2)
            ->where('top_repeat_offenders.0.device_reset_count', 1)
        );

    // Filter queue to critical only
    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/integrity-fraud?range=30d&risk_level=critical")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('risk_level', 'critical')
            ->has('review_queue', 1)
            ->where('review_queue.0.fraud_assessment.id', $criticalAssessmentId)
        );

    // Review assessment via FraudAssessmentController returns back cleanly
    $this->actingAs($adminUser)
        ->from("{$tenantHost}/dashboard/integrity-fraud")
        ->post("{$tenantHost}/attendance/fraud-assessments/{$criticalAssessmentId}/review", [
            'review_status' => AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD,
            'review_notes' => 'Dikonfirmasi dari dashboard integritas',
        ])
        ->assertRedirect("{$tenantHost}/dashboard/integrity-fraud");

    tenancy()->initialize($tenant);
    try {
        expect(AttendanceFraudAssessment::query()->findOrFail($criticalAssessmentId)->review_status)
            ->toBe(AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD);
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }
});
