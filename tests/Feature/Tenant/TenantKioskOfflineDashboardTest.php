<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\KioskDevice;
use App\Models\KioskPairingCode;
use App\Models\Member;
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
function createTenantForKioskDashboard(array &$createdTenants, string $prefix = 'tkiosk'): Tenant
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
function createMemberForKioskDashboard(string $name, ?int $unitId, string $roleName, string $nip): array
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

it('enforces tenant domain isolation and dashboard.kiosk.view permission', function () use (&$createdTenants): void {
    $tenant = createTenantForKioskDashboard($createdTenants, 'tkperm');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $centralHost = "http://{$baseDomain}";
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";

    $this->get("{$tenantHost}/dashboard/kiosk-offline")->assertRedirect();

    $centralUser = User::factory()->create();
    $this->actingAs($centralUser)
        ->get("{$centralHost}/dashboard/kiosk-offline")
        ->assertNotFound();

    tenancy()->initialize($tenant);
    try {
        $unit = Unit::query()->create(['name' => 'Umum', 'code' => 'UMM', 'is_active' => true]);
        [$verifierUser] = createMemberForKioskDashboard('Verifikator', $unit->id, 'verifier', 'VRF-01');
        [$memberUser] = createMemberForKioskDashboard('Member', $unit->id, 'member', 'PGW-01');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->actingAs($verifierUser)->get("{$tenantHost}/dashboard/kiosk-offline")->assertForbidden();
    $this->actingAs($memberUser)->get("{$tenantHost}/dashboard/kiosk-offline")->assertForbidden();
});

it('accurately splits check-in methods, kiosk fleet status, scan activity, and 24h offline sync logs', function () use (&$createdTenants): void {
    $tenant = createTenantForKioskDashboard($createdTenants, 'tkagg');
    $baseDomain = config('tenancy.base_domain', 'presentify.test');
    $tenantHost = "http://{$tenant->slug}.{$baseDomain}";
    $now = CarbonImmutable::now('Asia/Jakarta');

    tenancy()->initialize($tenant);
    try {
        AttendancePolicy::query()->create([
            'name' => 'Kebijakan Default',
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'rules_json' => ['timezone' => 'Asia/Jakarta'],
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $unitLobby = Unit::query()->create(['name' => 'Lobi Utama', 'code' => 'LBY', 'is_active' => true]);
        $unitGudang = Unit::query()->create(['name' => 'Gudang Barat', 'code' => 'GDG', 'is_active' => true]);

        [$adminUser] = createMemberForKioskDashboard('Admin Kiosk', $unitLobby->id, 'admin_tenant', 'ADM-01');
        [, $staffA] = createMemberForKioskDashboard('Pegawai A', $unitLobby->id, 'member', 'PGW-01');
        [, $staffB] = createMemberForKioskDashboard('Pegawai B', $unitGudang->id, 'member', 'PGW-02');

        $kioskOnline = KioskDevice::query()->create([
            'name' => 'Anjungan Lobi A',
            'unit_id' => $unitLobby->id,
            'token_hash' => hash('sha256', 'token-online'),
            'totp_secret' => 'SECRET1234567890',
            'rotation_seconds' => 20,
            'is_active' => true,
            'paired_at' => $now->subDays(2),
            'last_heartbeat_at' => $now->subMinutes(2),
        ]);

        $kioskWaiting = KioskDevice::query()->create([
            'name' => 'Anjungan Gudang B',
            'unit_id' => $unitGudang->id,
            'token_hash' => null,
            'totp_secret' => 'SECRET0987654321',
            'rotation_seconds' => 25,
            'is_active' => true,
            'paired_at' => null,
            'last_heartbeat_at' => null,
        ]);

        KioskDevice::query()->create([
            'name' => 'Anjungan Nonaktif',
            'unit_id' => $unitGudang->id,
            'token_hash' => null,
            'totp_secret' => 'SECRETREVOKED123',
            'rotation_seconds' => 20,
            'is_active' => false,
            'paired_at' => null,
            'last_heartbeat_at' => null,
        ]);

        KioskPairingCode::query()->create([
            'code_hash' => hash('sha256', 'PAIR-1234'),
            'kiosk_device_id' => $kioskWaiting->id,
            'expires_at' => $now->addMinutes(15),
        ]);

        // 1. Mobile online check-in
        Attendance::query()->create([
            'member_id' => $staffA->id,
            'unit_id' => $unitLobby->id,
            'attendance_date' => $now->toDateString(),
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => $now->subHours(3),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => false,
        ]);

        // 2. Kiosk QR check-in + check-out (2 scans on Anjungan Lobi A)
        Attendance::query()->create([
            'member_id' => $staffB->id,
            'unit_id' => $unitLobby->id,
            'attendance_date' => $now->toDateString(),
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => $now->subHours(4),
            'check_out_at' => $now->subHour(),
            'check_in_method' => AttendancePolicy::METHOD_QR_KIOSK,
            'check_out_method' => AttendancePolicy::METHOD_QR_KIOSK,
            'status' => Attendance::STATUS_PRESENT,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'worked_minutes' => 180,
            'is_offline_sync' => false,
            'integrity_flags' => [
                'kiosk' => [
                    'check_in' => ['device_id' => $kioskOnline->id, 'device_name' => $kioskOnline->name],
                    'check_out' => ['device_id' => $kioskOnline->id, 'device_name' => $kioskOnline->name],
                ],
            ],
        ]);

        // 3. Offline sync check-in recorded 30 minutes before synced
        $offlineAttendance = Attendance::query()->create([
            'member_id' => $staffA->id,
            'unit_id' => $unitGudang->id,
            'attendance_date' => $now->subDay()->toDateString(),
            'work_pattern' => AttendancePolicy::PATTERN_FIXED,
            'check_in_at' => $now->subMinutes(40),
            'check_in_method' => AttendancePolicy::METHOD_GPS_SELFIE,
            'status' => Attendance::STATUS_LATE,
            'late_minutes' => 10,
            'early_leave_minutes' => 0,
            'worked_minutes' => 0,
            'is_offline_sync' => true,
            'client_recorded_at' => $now->subMinutes(40),
            'offline_payload_signature' => 'sig-valid-hmac',
        ]);
        $offlineAttendance->forceFill([
            'created_at' => $now->subMinutes(10),
            'updated_at' => $now->subMinutes(10),
        ])->saveQuietly();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } finally {
        tenancy()->end();
        DB::purge('tenant');
    }

    $this->withoutVite()
        ->actingAs($adminUser)
        ->get("{$tenantHost}/dashboard/kiosk-offline?range=7d")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/dashboards/kiosk-offline')
            ->where('range', '7d')
            ->where('metrics.total_kiosks_count', 3)
            ->where('metrics.online_kiosks_count', 1)
            ->where('metrics.waiting_pair_kiosks_count', 1)
            ->where('metrics.revoked_kiosks_count', 1)
            ->where('metrics.active_pairing_codes_count', 1)
            ->where('metrics.total_check_ins_in_range', 3)
            ->where('metrics.kiosk_scans_in_range_count', 2)
            ->where('metrics.offline_sync_24h_count', 1)
            ->where('metrics.avg_sync_delay_minutes', 30)
            ->has('method_distribution', 3)
            ->where('method_distribution.0.count', 1)
            ->where('method_distribution.1.count', 1)
            ->where('method_distribution.2.count', 1)
            ->has('kiosk_activity', 1)
            ->where('kiosk_activity.0.device_name', 'Anjungan Lobi A')
            ->where('kiosk_activity.0.scans_count', 2)
            ->has('kiosk_fleet', 3)
            ->has('offline_sync_logs', 1)
            ->where('offline_sync_logs.0.has_signature', true)
            ->where('offline_sync_logs.0.delay_minutes', 30)
        );
});
