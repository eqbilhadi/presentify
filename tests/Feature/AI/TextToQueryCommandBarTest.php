<?php

declare(strict_types=1);

use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\Drivers\MockAiDriver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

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
 * @return array{
 *     tenant: Tenant,
 *     baseUrl: string,
 *     adminUser: User,
 *     staffUser: User,
 *     staffMember: Member,
 * }
 */
function setupCommandQueryTenant(array &$createdTenants, string $prefix, string $employeeName, int $lateMinutes): array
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

    $adminUser = User::factory()->create(['name' => 'Admin '.$prefix]);
    $staffUser = User::factory()->create(['name' => $employeeName]);

    foreach ([$adminUser, $staffUser] as $user) {
        TenantUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);

    $adminRole = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->firstOrFail();
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();

    $adminUser->assignRole($adminRole);
    $staffUser->assignRole($memberRole);

    $unit = Unit::query()->create([
        'name' => 'Unit '.strtoupper($prefix),
        'code' => strtoupper($prefix),
        'is_active' => true,
    ]);

    Member::query()->create([
        'global_user_id' => $adminUser->id,
        'unit_id' => $unit->id,
        'nip' => 'ADM-'.$prefix,
        'name' => $adminUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $staffMember = Member::query()->create([
        'global_user_id' => $staffUser->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-'.$prefix,
        'name' => $employeeName,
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

    Attendance::withoutAuditing(function () use ($staffMember, $unit, $policy, $lateMinutes): void {
        Attendance::query()->create([
            'member_id' => $staffMember->id,
            'unit_id' => $unit->id,
            'policy_id' => $policy->id,
            'attendance_date' => '2026-12-11',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => CarbonImmutable::parse('2026-12-11 08:30:00', 'Asia/Jakarta'),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_LATE,
            'late_minutes' => $lateMinutes,
            'worked_minutes' => 450,
        ]);
    });

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return [
        'tenant' => $tenant,
        'baseUrl' => "http://{$tenant->slug}.presentify.test",
        'adminUser' => $adminUser,
        'staffUser' => $staffUser,
        'staffMember' => $staffMember,
    ];
}

it('enforces domain isolation, ai.command_bar.use permission, tenant DB isolation, and audit logging', function () use (&$createdTenants): void {
    $tenantA = setupCommandQueryTenant($createdTenants, 'cmda', 'Budi Tenant Alpha', 35);
    $tenantB = setupCommandQueryTenant($createdTenants, 'cmdb', 'Siti Tenant Beta', 55);

    // Central domain must return 404.
    $this->actingAs($tenantA['adminUser'])
        ->postJson('http://presentify.test/ai/command/query', [
            'question' => 'Siapa yang terlambat hari ini?',
        ])
        ->assertNotFound();

    // Staff without ai.command_bar.use permission must receive 403.
    $this->actingAs($tenantA['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$tenantA['baseUrl']}/ai/command/query", [
            'question' => 'Siapa yang terlambat hari ini?',
        ])
        ->assertForbidden();

    // Admin in Tenant A gets ONLY Tenant A's late attendance record (never Tenant B's).
    $response = $this->actingAs($tenantA['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$tenantA['baseUrl']}/ai/command/query", [
            'question' => 'Tampilkan daftar pegawai yang terlambat',
        ])
        ->assertOk()
        ->assertJsonPath('row_count', 1)
        ->assertJsonPath('rows.0.nama_pegawai', 'Budi Tenant Alpha')
        ->assertJsonPath('rows.0.telat_menit', 35);

    expect($response->json('sql'))->toContain('SELECT')
        ->and($response->json('rows'))->not->toContain('Siti Tenant Beta');

    // Audit trail recorded in Tenant A DB and usage logged in Central DB.
    tenancy()->initialize($tenantA['tenant']);
    $audit = AuditTrail::query()
        ->where('auditable_type', AiUsageLog::class)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->metadata_json['event'] ?? null)->toBe('ai_command_query')
        ->and($audit->metadata_json['row_count'] ?? null)->toBe(1);
    tenancy()->end();

    $usageLog = AiUsageLog::query()
        ->where('tenant_id', $tenantA['tenant']->id)
        ->where('feature', AiUsageLog::FEATURE_COMMAND_BAR)
        ->latest('id')
        ->first();

    expect($usageLog)->not->toBeNull()
        ->and($usageLog->status)->toBe(AiUsageLog::STATUS_SUCCESS);

    // Tenant B query returns ONLY Tenant B's record.
    $this->actingAs($tenantB['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$tenantB['baseUrl']}/ai/command/query", [
            'question' => 'Tampilkan pegawai yang telat',
        ])
        ->assertOk()
        ->assertJsonPath('row_count', 1)
        ->assertJsonPath('rows.0.nama_pegawai', 'Siti Tenant Beta');
});

it('rejects malicious SQL generated by AI without mutating tenant data and enforces quota limits', function () use (&$createdTenants): void {
    $ctx = setupCommandQueryTenant($createdTenants, 'cmdsec', 'Pegawai Aman', 20);

    $maliciousPayloads = [
        'DELETE FROM att_attendances',
        'SELECT * FROM users LIMIT 10',
        'SELECT id FROM org_members; DELETE FROM org_members',
        'SELECT * FROM sys_tenants LIMIT 10',
    ];

    foreach ($maliciousPayloads as $badSql) {
        MockAiDriver::fake(fn (): AiResponse => new AiResponse(
            text: json_encode(['sql' => $badSql, 'explanation' => 'Uji keamanan'], JSON_THROW_ON_ERROR),
            json: ['sql' => $badSql, 'explanation' => 'Uji keamanan'],
            model: 'mock-malicious',
            promptTokens: 20,
            completionTokens: 15,
        ));

        $this->actingAs($ctx['adminUser'])
            ->withoutMiddleware(ScopeSessions::class)
            ->postJson("{$ctx['baseUrl']}/ai/command/query", [
                'question' => 'Jalankan perintah berbahaya',
            ])
            ->assertStatus(422);
    }

    // Confirm zero rows were deleted in Tenant DB.
    tenancy()->initialize($ctx['tenant']);
    expect(Attendance::query()->count())->toBe(1)
        ->and(Member::query()->count())->toBe(2);
    tenancy()->end();

    // Exhausted tenant AI quota must return 429.
    MockAiDriver::resetFake();
    AiQuota::query()->updateOrCreate(
        ['tenant_id' => $ctx['tenant']->id, 'period_month' => now()->format('Y-m')],
        ['monthly_token_limit' => 10, 'tokens_used' => 10, 'is_enabled' => true],
    );

    $this->actingAs($ctx['adminUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/ai/command/query", [
            'question' => 'Siapa yang terlambat?',
        ])
        ->assertStatus(429);
});
