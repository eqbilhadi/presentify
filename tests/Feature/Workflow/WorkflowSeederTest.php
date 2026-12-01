<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\Workflow;
use Database\Seeders\TenantUnitSeeder;
use Database\Seeders\TenantWorkflowSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\PermissionRegistrar;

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

function createWorkflowSeederTestTenant(array &$createdTenants, string $slug): Tenant
{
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

it('seeds sample approval workflows idempotently for government and school tenants', function () use (&$createdTenants) {
    $govTenant = createWorkflowSeederTestTenant($createdTenants, 'disdukcapil'.uniqid());
    $schoolTenant = createWorkflowSeederTestTenant($createdTenants, 'sman1contoh');

    tenancy()->initialize($govTenant);
    $this->seed(TenantUnitSeeder::class);
    $this->seed(TenantWorkflowSeeder::class);

    $piakUnitId = Unit::query()->where('code', 'PIAK')->value('id');
    $verifierRoleId = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->value('id');
    $adminRoleId = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->value('id');

    $piakWorkflow = Workflow::query()->where('code', 'WF-CUTI-PIAK')->firstOrFail();
    $defaultLeaveWorkflow = Workflow::query()->where('code', 'WF-CUTI-ASN')->firstOrFail();

    expect(Workflow::query()->count())->toBe(4)
        ->and(Workflow::query()->where('target_type', Workflow::TARGET_LEAVE_REQUEST)->where('is_default', true)->count())->toBe(1)
        ->and(Workflow::query()->where('target_type', Workflow::TARGET_ATTENDANCE_CORRECTION)->where('is_default', true)->count())->toBe(1)
        ->and(Workflow::query()->where('is_active', false)->count())->toBe(1)
        ->and($piakWorkflow->unit_id)->toBe($piakUnitId)
        ->and($piakWorkflow->steps_json[1]['approver_role_id'] ?? null)->toBe($adminRoleId)
        ->and($defaultLeaveWorkflow->steps_json[2]['approver_role_id'] ?? null)->toBe($verifierRoleId);

    // Running twice must remain idempotent.
    $this->seed(TenantWorkflowSeeder::class);
    expect(Workflow::query()->count())->toBe(4);
    tenancy()->end();

    tenancy()->initialize($schoolTenant);
    $this->seed(TenantUnitSeeder::class);
    $this->seed(TenantWorkflowSeeder::class);

    $tuUnitId = Unit::query()->where('code', 'TU')->value('id');
    $tuWorkflow = Workflow::query()->where('code', 'WF-TU-DINAS')->firstOrFail();

    expect(Workflow::query()->count())->toBe(3)
        ->and(Workflow::query()->where('code', 'WF-GURU-IZIN')->value('is_default'))->toBeTruthy()
        ->and($tuWorkflow->unit_id)->toBe($tuUnitId);
});
