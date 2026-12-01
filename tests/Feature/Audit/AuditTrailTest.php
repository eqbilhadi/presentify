<?php

declare(strict_types=1);

use App\Concerns\Auditable;
use App\Models\AttendancePolicy;
use App\Models\AuditTrail;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Audit\AuditTrailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants) {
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

function createAuditTestTenant(array &$createdTenants, string $slugPrefix = 'aud'): Tenant
{
    $slug = $slugPrefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    return $tenant;
}

/**
 * @return array{user: User, member: Member}
 */
function attachAuditMember(Tenant $tenant, string $name, string $roleName): array
{
    $user = User::factory()->create(['name' => $name]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);

    $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->firstOrFail();
    $user->assignRole($role);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'name' => $name,
        'position' => ucfirst($roleName),
        'status' => 'active',
        'is_active' => true,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return [
        'user' => $user,
        'member' => $member,
    ];
}

it('creates log_audit_trails in tenant db only, enforces immutability, and redacts sensitive fields', function () use (&$createdTenants) {
    expect(Schema::hasTable('log_audit_trails'))->toBeFalse();

    $tenant = createAuditTestTenant($createdTenants, 'audimm');

    tenancy()->initialize($tenant);
    expect(Schema::hasTable('log_audit_trails'))->toBeTrue()
        ->and(Schema::hasColumn('log_audit_trails', 'updated_at'))->toBeFalse();

    /** @var AuditTrailService $service */
    $service = app(AuditTrailService::class);
    $entry = $service->record(
        action: AuditTrail::ACTION_CREATED,
        auditableType: Member::class,
        auditableId: 99,
        auditableLabel: 'Uji Sensitif',
        summary: 'Pengujian masking field sensitif.',
        after: [
            'name' => 'Budi',
            'password' => 'rahasia-123',
            'device_fingerprint' => 'fp-xyz',
            'token_hash' => 'hash-abc',
        ],
    );

    expect($entry)->toBeInstanceOf(AuditTrail::class)
        ->and($entry?->after_json['name'] ?? null)->toBe('Budi')
        ->and($entry?->after_json['password'] ?? null)->toBe('[REDACTED]')
        ->and($entry?->after_json['device_fingerprint'] ?? null)->toBe('[REDACTED]')
        ->and($entry?->after_json['token_hash'] ?? null)->toBe('[REDACTED]');

    expect(fn () => $entry?->update(['summary' => 'Dimanipulasi']))
        ->toThrow(LogicException::class);

    expect(fn () => $entry?->delete())
        ->toThrow(LogicException::class);

    tenancy()->end();
});

it('automatically logs model created, updated, and deleted events via Auditable observer', function () use (&$createdTenants) {
    $tenant = createAuditTestTenant($createdTenants, 'audobs');
    $admin = attachAuditMember($tenant, 'Auditor Admin', 'admin_tenant');

    $this->actingAs($admin['user']);
    tenancy()->initialize($tenant);

    $unit = Unit::query()->create([
        'name' => 'Bidang Pengawasan',
        'code' => 'BPW',
        'is_active' => true,
    ]);

    $createdLog = AuditTrail::query()
        ->where('auditable_type', Unit::class)
        ->where('auditable_id', (string) $unit->id)
        ->where('action', AuditTrail::ACTION_CREATED)
        ->first();

    expect($createdLog)->not->toBeNull()
        ->and($createdLog?->actor_user_id)->toBe($admin['user']->id)
        ->and($createdLog?->actor_member_id)->toBe($admin['member']->id)
        ->and($createdLog?->actor_name)->toBe($admin['member']->name)
        ->and($createdLog?->after_json['name'] ?? null)->toBe('Bidang Pengawasan');

    $unit->update(['name' => 'Bidang Pengawasan Internal']);

    $updatedLog = AuditTrail::query()
        ->where('auditable_type', Unit::class)
        ->where('auditable_id', (string) $unit->id)
        ->where('action', AuditTrail::ACTION_UPDATED)
        ->first();

    expect($updatedLog)->not->toBeNull()
        ->and($updatedLog?->before_json)->toBe(['name' => 'Bidang Pengawasan'])
        ->and($updatedLog?->after_json)->toBe(['name' => 'Bidang Pengawasan Internal']);

    $workflow = Workflow::query()->create([
        'name' => 'Alur Sementara',
        'code' => 'WF-TEMP',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'steps_json' => [
            ['step' => 1, 'name' => 'Atasan', 'approver_type' => Workflow::APPROVER_UNIT_LEADER],
        ],
        'priority' => 50,
        'is_default' => false,
        'is_active' => true,
    ]);
    $workflowId = (string) $workflow->id;
    $workflow->delete();

    $deletedLog = AuditTrail::query()
        ->where('auditable_type', Workflow::class)
        ->where('auditable_id', $workflowId)
        ->where('action', AuditTrail::ACTION_DELETED)
        ->first();

    expect($deletedLog)->not->toBeNull()
        ->and($deletedLog?->before_json['name'] ?? null)->toBe('Alur Sementara')
        ->and($deletedLog?->after_json)->toBeNull();

    // Pause guard skips observer emission when wrapped in Auditable::withoutAuditing().
    $countBeforePaused = AuditTrail::query()->count();
    Auditable::withoutAuditing(static function (): void {
        AttendancePolicy::query()->create([
            'name' => 'Policy Silent',
            'code' => 'POL-SILENT',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['working_days' => [1, 2, 3, 4, 5]],
            'priority' => 100,
            'is_default' => false,
            'is_active' => true,
        ]);
    });

    expect(AuditTrail::query()->count())->toBe($countBeforePaused);
    tenancy()->end();
});

it('isolates /audit-logs by domain, enforces audit.view permission, and filters Inertia response', function () use (&$createdTenants) {
    $tenant = createAuditTestTenant($createdTenants, 'audui');
    $baseUrl = "http://{$tenant->slug}.presentify.test";

    $staff = attachAuditMember($tenant, 'Pegawai Biasa', 'member');
    $admin = attachAuditMember($tenant, 'Admin Audit', 'admin_tenant');

    // Central domain must reject tenant route.
    $this->actingAs($admin['user'])
        ->get('http://presentify.test/audit-logs')
        ->assertNotFound();

    // Regular member lacks audit.view.
    $this->actingAs($staff['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/audit-logs")
        ->assertForbidden();

    // Admin creates a policy & unit so audit records accumulate.
    $this->actingAs($admin['user']);
    tenancy()->initialize($tenant);
    $unit = Unit::query()->create([
        'name' => 'Subbagian Kepatuhan',
        'code' => 'SKP',
        'is_active' => true,
    ]);
    $unit->update(['name' => 'Subbagian Kepatuhan & Etik']);
    tenancy()->end();

    $this->actingAs($admin['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/audit-logs?action=updated&entity_type=".urlencode(Unit::class).'&search=Etik')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/audit/index')
            ->has('logs', 1)
            ->where('logs.0.action', AuditTrail::ACTION_UPDATED)
            ->where('logs.0.auditable_type', Unit::class)
            ->where('logs.0.before_json.name', 'Subbagian Kepatuhan')
            ->where('logs.0.after_json.name', 'Subbagian Kepatuhan & Etik')
            ->where('filters.action', 'updated')
        );
});
