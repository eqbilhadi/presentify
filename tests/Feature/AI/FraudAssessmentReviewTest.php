<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendanceFraudAssessment;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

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
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

/**
 * @param  array<int, Tenant>  $createdTenants
 * @return array{
 *     tenant: Tenant,
 *     baseUrl: string,
 *     adminUser: User,
 *     adminMember: Member,
 *     verifierUser: User,
 *     staffUser: User,
 *     assessment: AttendanceFraudAssessment,
 * }
 */
function setupFraudReviewTenant(array &$createdTenants, string $prefix = 'frv'): array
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

    $adminUser = User::factory()->create(['name' => 'Admin Pengawas']);
    $verifierUser = User::factory()->create(['name' => 'Verifikator Unit']);
    $staffUser = User::factory()->create(['name' => 'Pegawai Lapangan']);

    foreach ([$adminUser, $verifierUser, $staffUser] as $user) {
        TenantUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);

    $adminRole = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->firstOrFail();
    $verifierRole = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->firstOrFail();
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();

    $adminUser->assignRole($adminRole);
    $verifierUser->assignRole($verifierRole);
    $staffUser->assignRole($memberRole);

    $unit = Unit::query()->create([
        'name' => 'Bidang Pengawasan',
        'code' => 'WAS',
        'is_active' => true,
    ]);

    $adminMember = Member::query()->create([
        'global_user_id' => $adminUser->id,
        'unit_id' => $unit->id,
        'nip' => 'ADM-01',
        'name' => $adminUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    Member::query()->create([
        'global_user_id' => $verifierUser->id,
        'unit_id' => $unit->id,
        'nip' => 'VER-01',
        'name' => $verifierUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $staffMember = Member::query()->create([
        'global_user_id' => $staffUser->id,
        'unit_id' => $unit->id,
        'nip' => 'STF-01',
        'name' => $staffUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $policy = AttendancePolicy::query()->create([
        'name' => 'Kebijakan Standar',
        'code' => 'STD',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
        'rules_json' => ['working_days' => [1, 2, 3, 4, 5]],
    ]);

    $attendance = Attendance::withoutAuditing(function () use ($staffMember, $unit, $policy): Attendance {
        return Attendance::query()->create([
            'member_id' => $staffMember->id,
            'unit_id' => $unit->id,
            'policy_id' => $policy->id,
            'attendance_date' => '2026-12-10',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse('2026-12-10 08:01:00', 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_PRESENT,
            'fraud_score' => 76.5,
        ]);
    });

    $assessment = AttendanceFraudAssessment::query()->create([
        'attendance_id' => $attendance->id,
        'member_id' => $staffMember->id,
        'risk_score' => 76.5,
        'risk_level' => AttendanceFraudAssessment::RISK_HIGH,
        'signals_json' => [
            'mechanical_timing' => ['triggered' => true, 'score' => 35.0, 'summary' => 'Pola jam check-in mekanis.'],
            'location_anomalies' => ['triggered' => true, 'score' => 20.0, 'summary' => 'Di luar geofence.'],
            'uniform_liveness' => ['triggered' => false, 'score' => 0.0, 'summary' => 'Normal.'],
            'vision' => [
                'status' => 'analyzed',
                'triggered' => true,
                'score' => 21.5,
                'screen_moire_detected' => true,
                'screen_moire_score' => 61,
                'scene_mismatch_detected' => false,
                'scene_mismatch_score' => 12,
                'summary' => 'Terindikasi pantulan piksel layar.',
            ],
        ],
        'model_name' => 'mock-deterministic-v1',
        'analyzed_at' => CarbonImmutable::parse('2026-12-10 08:01:05', 'Asia/Jakarta'),
        'review_status' => AttendanceFraudAssessment::REVIEW_PENDING,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return [
        'tenant' => $tenant,
        'baseUrl' => "http://{$tenant->slug}.presentify.test",
        'adminUser' => $adminUser,
        'adminMember' => $adminMember,
        'verifierUser' => $verifierUser,
        'staffUser' => $staffUser,
        'assessment' => $assessment,
    ];
}

it('enforces domain isolation and attendance.override permission on fraud assessment routes', function () use (&$createdTenants): void {
    $ctx = setupFraudReviewTenant($createdTenants, 'frvp');

    // Central domain must return 404.
    $this->actingAs($ctx['adminUser'])
        ->get('http://presentify.test/attendance/fraud-assessments')
        ->assertNotFound();

    $this->actingAs($ctx['adminUser'])
        ->post("http://presentify.test/attendance/fraud-assessments/{$ctx['assessment']->id}/review", [
            'review_status' => AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD,
        ])
        ->assertNotFound();

    // Verifier and member lack attendance.override -> 403.
    foreach ([$ctx['verifierUser'], $ctx['staffUser']] as $unauthorizedUser) {
        $this->actingAs($unauthorizedUser)
            ->withoutMiddleware(ScopeSessions::class)
            ->get("{$ctx['baseUrl']}/attendance/fraud-assessments")
            ->assertForbidden();

        $this->actingAs($unauthorizedUser)
            ->withoutMiddleware(ScopeSessions::class)
            ->post("{$ctx['baseUrl']}/attendance/fraud-assessments/{$ctx['assessment']->id}/review", [
                'review_status' => AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD,
            ])
            ->assertForbidden();
    }

    // Admin tenant with attendance.override can list assessments with filters.
    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->getJson("{$ctx['baseUrl']}/attendance/fraud-assessments?risk_level=high&review_status=pending")
        ->assertOk()
        ->assertJsonCount(1, 'assessments')
        ->assertJsonPath('assessments.0.id', $ctx['assessment']->id)
        ->assertJsonPath('assessments.0.risk_level', AttendanceFraudAssessment::RISK_HIGH);
});

it('reviews fraud assessments, records immutable audit trails, and exposes fraud data in attendance reports', function () use (&$createdTenants): void {
    $ctx = setupFraudReviewTenant($createdTenants, 'frvr');

    // Invalid review status must fail FormRequest validation.
    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$ctx['baseUrl']}/attendance/fraud-assessments/{$ctx['assessment']->id}/review", [
            'review_status' => 'pending',
        ])
        ->assertSessionHasErrors(['review_status']);

    // Admin confirms fraud violation.
    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->from("{$ctx['baseUrl']}/attendance/reports")
        ->post("{$ctx['baseUrl']}/attendance/fraud-assessments/{$ctx['assessment']->id}/review", [
            'review_status' => AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD,
            'review_notes' => 'Terbukti menggunakan foto layar ponsel saat presensi pagi.',
        ])
        ->assertRedirect("{$ctx['baseUrl']}/attendance/reports");

    tenancy()->initialize($ctx['tenant']);
    $ctx['assessment']->refresh();
    expect($ctx['assessment']->review_status)->toBe(AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD)
        ->and($ctx['assessment']->reviewed_by_member_id)->toBe($ctx['adminMember']->id)
        ->and($ctx['assessment']->reviewed_at)->not->toBeNull()
        ->and($ctx['assessment']->review_notes)->toBe('Terbukti menggunakan foto layar ponsel saat presensi pagi.');

    $firstAudit = AuditTrail::query()
        ->where('auditable_type', AttendanceFraudAssessment::class)
        ->where('auditable_id', (string) $ctx['assessment']->id)
        ->latest('id')
        ->first();

    expect($firstAudit)->not->toBeNull()
        ->and($firstAudit->action)->toBe(AuditTrail::ACTION_UPDATED)
        ->and($firstAudit->actor_member_id)->toBe($ctx['adminMember']->id)
        ->and($firstAudit->before_json['review_status'] ?? null)->toBe(AttendanceFraudAssessment::REVIEW_PENDING)
        ->and($firstAudit->after_json['review_status'] ?? null)->toBe(AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD)
        ->and($firstAudit->metadata_json['event'] ?? null)->toBe('fraud_assessment_review');
    tenancy()->end();

    // Reports workspace must expose fraud_score column and reviewed fraud_assessment payload.
    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$ctx['baseUrl']}/attendance/reports?date_from=2026-12-01&date_to=2026-12-31")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/reports/index')
            ->where('records.0.fraud_score', 76.5)
            ->where('records.0.fraud_assessment.id', $ctx['assessment']->id)
            ->where('records.0.fraud_assessment.risk_level', AttendanceFraudAssessment::RISK_HIGH)
            ->where('records.0.fraud_assessment.review_status', AttendanceFraudAssessment::REVIEW_CONFIRMED_FRAUD)
            ->where('records.0.fraud_assessment.reviewed_by_name', 'Admin Pengawas')
        );

    // Admin revises decision to false_positive via JSON endpoint.
    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/attendance/fraud-assessments/{$ctx['assessment']->id}/review", [
            'review_status' => AttendanceFraudAssessment::REVIEW_FALSE_POSITIVE,
            'review_notes' => 'Setelah klarifikasi CCTV, pegawai benar hadir di lokasi.',
        ])
        ->assertOk()
        ->assertJsonPath('assessment.review_status', AttendanceFraudAssessment::REVIEW_FALSE_POSITIVE);

    tenancy()->initialize($ctx['tenant']);
    $auditCount = AuditTrail::query()
        ->where('auditable_type', AttendanceFraudAssessment::class)
        ->where('auditable_id', (string) $ctx['assessment']->id)
        ->count();

    expect($auditCount)->toBe(2);
    tenancy()->end();
});
