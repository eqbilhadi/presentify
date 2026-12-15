<?php

declare(strict_types=1);

use App\Models\CentralAuditTrail;
use App\Models\Menu;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\CentralMenuSeeder;
use Database\Seeders\CentralRolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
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
        if (Tenant::query()->where('id', $tenant->id)->exists()) {
            File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
            $tenant->delete();
        }
    }

    $createdTenants = [];
});

/**
 * Helper to insert a realistic Laravel failed_jobs row for testing.
 */
function insertFailedJob(
    string $displayName,
    string $queue = 'default',
    ?string $tenantId = null,
    string $exception = "RuntimeException: Simulated failure\n#0 /app/Job.php(42): run()",
): string {
    $uuid = (string) Str::uuid();
    $payload = json_encode([
        'uuid' => $uuid,
        'displayName' => $displayName,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'maxTries' => 3,
        'timeout' => 60,
        'tenant_id' => $tenantId,
        'data' => [
            'commandName' => $displayName,
            'command' => 'O:8:"stdClass":0:{}',
        ],
    ], JSON_THROW_ON_ERROR);

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => $queue,
        'payload' => $payload,
        'exception' => $exception,
        'failed_at' => now(),
    ]);

    return $uuid;
}

it('isolates /queue-monitor from tenant subdomains and enforces permission:system.audit.view', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $plainUser = User::factory()->create(['name' => 'Central Tanpa Izin']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $uuid = insertFailedJob('App\\Jobs\\AI\\AnalyzeAttendanceFraudJob', 'ai');

    // Central user without system.audit.view receives 403 across all endpoints.
    $this->actingAs($plainUser)
        ->get('http://presentify.test/queue-monitor')
        ->assertForbidden();

    $this->actingAs($plainUser)
        ->post("http://presentify.test/queue-monitor/failed/{$uuid}/retry")
        ->assertForbidden();

    $this->actingAs($plainUser)
        ->post('http://presentify.test/queue-monitor/failed/retry-all')
        ->assertForbidden();

    $this->actingAs($plainUser)
        ->delete("http://presentify.test/queue-monitor/failed/{$uuid}")
        ->assertForbidden();

    $this->actingAs($plainUser)
        ->delete('http://presentify.test/queue-monitor/failed')
        ->assertForbidden();

    // Tenant subdomain receives 404 because route lives under routes/central/.
    $slug = 'qmoniso'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Isolasi Antrean',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $plainUser->id,
        'is_active' => true,
    ]);

    $this->actingAs($plainUser)
        ->withoutMiddleware(ScopeSessions::class)
        ->get("http://{$tenant->slug}.presentify.test/queue-monitor")
        ->assertNotFound();
});

it('renders pending and failed jobs with tenant resolution and queue/search filters', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);
    // Run twice to verify menu seeding idempotency.
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Antrean']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $slug = 'qmonview'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Antrean Utama',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $aiUuid = insertFailedJob(
        displayName: 'App\\Jobs\\AI\\AnalyzeAttendanceFraudJob',
        queue: 'ai',
        tenantId: $tenant->id,
        exception: "RuntimeException: Gemini timeout\n#0 /app/Ai.php(15): send()",
    );
    insertFailedJob(
        displayName: 'App\\Jobs\\Report\\ExportPayrollSummaryJob',
        queue: 'exports',
        exception: 'LogicException: Disk full',
    );

    DB::table('jobs')->insert([
        'queue' => 'ai',
        'payload' => json_encode([
            'uuid' => (string) Str::uuid(),
            'displayName' => 'App\\Jobs\\AI\\ProcessLeaveOcrJob',
            'tenant_id' => $tenant->id,
        ], JSON_THROW_ON_ERROR),
        'attempts' => 1,
        'reserved_at' => time(),
        'available_at' => time(),
        'created_at' => time(),
    ]);

    $this->actingAs($superadmin)
        ->get('http://presentify.test/queue-monitor')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/queue-monitor/index')
            ->where('summary.failed_count', 2)
            ->where('summary.pending_count', 1)
            ->where('summary.reserved_count', 1)
            ->where('summary.queues_count', 2)
            ->has('failed_jobs', 2)
            ->has('pending_jobs', 1)
            ->where('pending_jobs.0.short_name', 'ProcessLeaveOcrJob')
            ->where('pending_jobs.0.tenant_name', 'Instansi Antrean Utama')
            ->where('pending_jobs.0.is_reserved', true));

    // Filter by queue=ai & search keyword narrows failed jobs cleanly.
    $this->actingAs($superadmin)
        ->get('http://presentify.test/queue-monitor?queue=ai&search=Gemini')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/queue-monitor/index')
            ->where('filters.queue', 'ai')
            ->where('filters.search', 'Gemini')
            ->has('failed_jobs', 1)
            ->where('failed_jobs.0.uuid', $aiUuid)
            ->where('failed_jobs.0.short_name', 'AnalyzeAttendanceFraudJob')
            ->where('failed_jobs.0.tenant_name', 'Instansi Antrean Utama')
            ->where('failed_jobs.0.exception_summary', 'RuntimeException: Gemini timeout'));

    expect(Menu::query()->where('url', '/queue-monitor')->count())->toBe(1);
    expect(Menu::query()->where('url', '/queue-monitor')->value('route_name'))
        ->toBe('central.queue-monitor.index');
});

it('retries single and bulk failed jobs and records immutable Central audit entries', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Pemulihan']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $slug = 'qmonret'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Pemulihan Job',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $singleUuid = insertFailedJob('App\\Jobs\\AI\\AnalyzeAttendanceFraudJob', 'ai', $tenant->id);
    $bulkUuidA = insertFailedJob('App\\Jobs\\Report\\GenerateMonthlyRecapJob', 'exports');
    $bulkUuidB = insertFailedJob('App\\Jobs\\Notification\\SendDigestJob', 'default');

    // Non-existent UUID returns 404.
    $this->actingAs($superadmin)
        ->post('http://presentify.test/queue-monitor/failed/'.Str::uuid().'/retry')
        ->assertNotFound();

    // Retry single job moves it from failed_jobs to jobs and writes audit log.
    $this->actingAs($superadmin)
        ->from('http://presentify.test/queue-monitor')
        ->post("http://presentify.test/queue-monitor/failed/{$singleUuid}/retry")
        ->assertRedirect('http://presentify.test/queue-monitor');

    expect(DB::table('failed_jobs')->where('uuid', $singleUuid)->exists())->toBeFalse();
    expect(DB::table('jobs')->where('queue', 'ai')->count())->toBe(1);

    $singleAudit = CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_QUEUE_RETRIED)
        ->where('auditable_id', $singleUuid)
        ->first();

    expect($singleAudit)->not->toBeNull();
    expect($singleAudit?->tenant_id)->toBe($tenant->id);
    expect($singleAudit?->actor_user_id)->toBe($superadmin->id);

    // Retry all scoped to queue=exports only requeues exports job.
    $this->actingAs($superadmin)
        ->from('http://presentify.test/queue-monitor')
        ->post('http://presentify.test/queue-monitor/failed/retry-all', ['queue' => 'exports'])
        ->assertRedirect('http://presentify.test/queue-monitor');

    expect(DB::table('failed_jobs')->where('uuid', $bulkUuidA)->exists())->toBeFalse();
    expect(DB::table('failed_jobs')->where('uuid', $bulkUuidB)->exists())->toBeTrue();
    expect(DB::table('jobs')->where('queue', 'exports')->count())->toBe(1);

    $bulkAudit = CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_QUEUE_RETRIED)
        ->where('auditable_id', 'exports')
        ->first();

    expect($bulkAudit)->not->toBeNull();
    expect($bulkAudit?->metadata_json['scope'] ?? null)->toBe('bulk');
});

it('deletes single failed job and flushes failed jobs with Central audit logging', function (): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Pembersih']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $uuidDelete = insertFailedJob('App\\Jobs\\Cleanup\\StaleSessionJob', 'maintenance');
    $uuidFlushA = insertFailedJob('App\\Jobs\\Mail\\SendInviteJob', 'mail');
    $uuidFlushB = insertFailedJob('App\\Jobs\\AI\\ProcessLeaveOcrJob', 'ai');

    // Delete single failed job.
    $this->actingAs($superadmin)
        ->from('http://presentify.test/queue-monitor')
        ->delete("http://presentify.test/queue-monitor/failed/{$uuidDelete}")
        ->assertRedirect('http://presentify.test/queue-monitor');

    expect(DB::table('failed_jobs')->where('uuid', $uuidDelete)->exists())->toBeFalse();
    expect(CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_QUEUE_DELETED)
        ->where('auditable_id', $uuidDelete)
        ->exists())->toBeTrue();

    // Flush scoped to queue=mail keeps ai failed job intact.
    $this->actingAs($superadmin)
        ->from('http://presentify.test/queue-monitor')
        ->delete('http://presentify.test/queue-monitor/failed', ['queue' => 'mail'])
        ->assertRedirect('http://presentify.test/queue-monitor');

    expect(DB::table('failed_jobs')->where('uuid', $uuidFlushA)->exists())->toBeFalse();
    expect(DB::table('failed_jobs')->where('uuid', $uuidFlushB)->exists())->toBeTrue();

    // Flush all remaining failed jobs.
    $this->actingAs($superadmin)
        ->from('http://presentify.test/queue-monitor')
        ->delete('http://presentify.test/queue-monitor/failed')
        ->assertRedirect('http://presentify.test/queue-monitor');

    expect(DB::table('failed_jobs')->count())->toBe(0);
    expect(CentralAuditTrail::query()
        ->where('action', CentralAuditTrail::ACTION_QUEUE_DELETED)
        ->count())->toBe(3);
});
