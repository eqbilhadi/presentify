<?php

declare(strict_types=1);

use App\Models\AiUsageLog;
use App\Models\CentralAuditTrail;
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

it('enforces Central domain isolation and permission:system.audit.view on /dashboard/system-health', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $plainUser = User::factory()->create(['name' => 'Central Tanpa Izin Health']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->get('http://presentify.test/dashboard/system-health')
        ->assertRedirect('http://presentify.test/login');

    $this->actingAs($plainUser)
        ->get('http://presentify.test/dashboard/system-health')
        ->assertForbidden();

    $slug = 'hlthiso'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Isolasi Health',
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
        ->get("http://{$tenant->slug}.presentify.test/dashboard/system-health")
        ->assertNotFound();
});

it('aggregates queue backlog per job type, 24h vs total failures, throughput series, and supports audited retry', function () use (&$createdTenants): void {
    $this->seed(CentralRolesAndPermissionsSeeder::class);
    $this->seed(CentralMenuSeeder::class);

    $superadmin = User::factory()->create(['name' => 'Superadmin Sistem']);
    $superadmin->assignRole('superadmin_saas');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $slug = 'hlthops'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi Monitor Sistem',
        'slug' => $slug,
        'is_active' => true,
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    // 2 pending OCR jobs (1 reserved, 1 waiting) + 1 pending Fraud job.
    DB::table('jobs')->insert([
        [
            'queue' => 'ai',
            'payload' => json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => 'App\\Jobs\\AI\\ProcessLeaveDocumentOcrJob',
                'tenant_id' => $tenant->id,
            ], JSON_THROW_ON_ERROR),
            'attempts' => 1,
            'reserved_at' => time(),
            'available_at' => time(),
            'created_at' => time(),
        ],
        [
            'queue' => 'ai',
            'payload' => json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => 'App\\Jobs\\AI\\ProcessLeaveDocumentOcrJob',
                'tenant_id' => $tenant->id,
            ], JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ],
        [
            'queue' => 'default',
            'payload' => json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => 'App\\Jobs\\AI\\AnalyzeAttendanceFraudJob',
                'tenant_id' => $tenant->id,
            ], JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ],
    ]);

    // 1 recent failed Fraud job (within 24h) + 1 old failed OCR job (3 days ago -> outside 24h).
    $recentFailedUuid = (string) Str::uuid();
    $oldFailedUuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        [
            'uuid' => $recentFailedUuid,
            'connection' => 'database',
            'queue' => 'ai',
            'payload' => json_encode([
                'uuid' => $recentFailedUuid,
                'displayName' => 'App\\Jobs\\AI\\AnalyzeAttendanceFraudJob',
                'tenant_id' => $tenant->id,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => 'App\\Jobs\\AI\\AnalyzeAttendanceFraudJob', 'command' => 'O:8:"stdClass":0:{}'],
            ], JSON_THROW_ON_ERROR),
            'exception' => "RuntimeException: Gemini gateway timeout\n#0 /app/Fraud.php(12)",
            'failed_at' => now()->subHour(),
        ],
        [
            'uuid' => $oldFailedUuid,
            'connection' => 'database',
            'queue' => 'ai',
            'payload' => json_encode([
                'uuid' => $oldFailedUuid,
                'displayName' => 'App\\Jobs\\AI\\ProcessLeaveDocumentOcrJob',
                'tenant_id' => $tenant->id,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => 'App\\Jobs\\AI\\ProcessLeaveDocumentOcrJob', 'command' => 'O:8:"stdClass":0:{}'],
            ], JSON_THROW_ON_ERROR),
            'exception' => 'RuntimeException: OCR image unreadable',
            'failed_at' => now()->subDays(3),
        ],
    ]);

    AiUsageLog::query()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $superadmin->id,
        'feature' => AiUsageLog::FEATURE_OCR_DOCUMENT,
        'model' => 'mock-deterministic-v1',
        'prompt_tokens' => 200,
        'completion_tokens' => 100,
        'latency_ms' => 120,
        'status' => AiUsageLog::STATUS_SUCCESS,
    ]);

    $this->actingAs($superadmin)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/system-health')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('central/dashboards/system-health')
            ->where('range', '24h')
            ->where('metrics.pending_jobs_count', 3)
            ->where('metrics.reserved_jobs_count', 1)
            ->where('metrics.failed_jobs_total', 2)
            ->where('metrics.failed_jobs_24h', 1)
            ->where('metrics.queues_count', 2)
            ->where('metrics.ai_jobs_completed_24h', 1)
            ->has('throughput_vs_failures_series', 24)
            ->has('backlog_by_job_type', 2)
            ->where('backlog_by_job_type.0.job_type', 'ProcessLeaveDocumentOcrJob')
            ->where('backlog_by_job_type.0.pending_count', 2)
            ->where('backlog_by_job_type.0.failed_count', 1)
            ->where('backlog_by_job_type.0.total_count', 3)
            ->where('backlog_by_job_type.1.job_type', 'AnalyzeAttendanceFraudJob')
            ->where('backlog_by_job_type.1.pending_count', 1)
            ->where('backlog_by_job_type.1.failed_count', 1)
            ->has('backlog_by_queue', 2)
            ->has('failed_jobs', 2)
            ->where('failed_jobs.0.uuid', $recentFailedUuid)
            ->where('failed_jobs.0.tenant_name', 'Instansi Monitor Sistem'));

    // 7d range produces 7 daily buckets.
    $this->actingAs($superadmin)
        ->withoutVite()
        ->get('http://presentify.test/dashboard/system-health?range=7d')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', '7d')
            ->has('throughput_vs_failures_series', 7));

    // Audited retry triggered from /dashboard/system-health redirects back and writes sys_audit_trails.
    $this->actingAs($superadmin)
        ->from('http://presentify.test/dashboard/system-health')
        ->post("http://presentify.test/queue-monitor/failed/{$recentFailedUuid}/retry")
        ->assertRedirect('http://presentify.test/dashboard/system-health');

    expect(DB::table('failed_jobs')->where('uuid', $recentFailedUuid)->exists())->toBeFalse()
        ->and(CentralAuditTrail::query()
            ->where('action', CentralAuditTrail::ACTION_QUEUE_RETRIED)
            ->where('auditable_id', $recentFailedUuid)
            ->exists())->toBeTrue();
});
