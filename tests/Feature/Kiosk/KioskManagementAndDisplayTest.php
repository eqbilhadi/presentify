<?php

declare(strict_types=1);

use App\Http\Middleware\Tenant\EnsureValidKioskToken;
use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\KioskDevice;
use App\Models\Member;
use App\Models\Menu;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\Kiosk\KioskPairingService;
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
    CarbonImmutable::setTestNow();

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
 *     slug: string,
 *     admin: User,
 *     employee: User,
 *     employeeMember: Member,
 *     unit: Unit,
 * }
 */
function setupKioskUiTenant(array &$createdTenants): array
{
    $slug = 'kui'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $admin = User::factory()->create();
    $employee = User::factory()->create();

    foreach ([$admin, $employee] as $user) {
        TenantUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);

    $adminRole = Role::query()->where('name', 'admin_tenant')->where('guard_name', 'web')->firstOrFail();
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();

    $admin->assignRole($adminRole);
    $employee->assignRole($memberRole);

    $unit = Unit::query()->create([
        'name' => 'Lobi Pelayanan Terpadu',
        'code' => 'LPT',
        'is_active' => true,
    ]);

    Member::query()->create([
        'global_user_id' => $admin->id,
        'unit_id' => $unit->id,
        'nip' => 'ADM-'.$slug,
        'name' => $admin->name,
        'is_active' => true,
    ]);

    $employeeMember = Member::query()->create([
        'global_user_id' => $employee->id,
        'unit_id' => $unit->id,
        'nip' => '199001012026011001',
        'name' => $employee->name,
        'device_fingerprint' => str_repeat('f', 64),
        'is_active' => true,
    ]);

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Kiosk',
        'code' => 'KSK',
        'work_pattern' => AttendancePolicy::PATTERN_FIXED,
        'priority' => 100,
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
                AttendancePolicy::METHOD_QR_KIOSK,
                AttendancePolicy::METHOD_BROWSER_REMOTE,
            ],
            'geofence' => [
                'enabled' => false,
                'radius_meters' => 100,
                'locations' => [],
            ],
        ],
    ]);

    tenancy()->end();

    return [
        'tenant' => $tenant,
        'slug' => $slug,
        'admin' => $admin,
        'employee' => $employee,
        'employeeMember' => $employeeMember,
        'unit' => $unit,
    ];
}

it('enforces kiosk.manage permission and allows admin CRUD, pairing code generation, and revocation', function () use (&$createdTenants): void {
    $ctx = setupKioskUiTenant($createdTenants);
    $baseUrl = "http://{$ctx['slug']}.presentify.test";

    // Regular member blocked with 403
    $this->actingAs($ctx['employee'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/kiosk")
        ->assertForbidden();

    // Admin views Mode Kiosk panel
    $this->actingAs($ctx['admin'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$baseUrl}/kiosk")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/kiosk/index')
            ->has('devices', 0)
            ->where('summary.total', 0),
        );

    // Admin creates device -> flashes 6-digit pairing code
    $storeResponse = $this->actingAs($ctx['admin'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/kiosk/devices", [
            'name' => 'Anjungan Lobi Selatan',
            'unit_id' => $ctx['unit']->id,
            'rotation_seconds' => 25,
        ]);

    $storeResponse->assertRedirect("{$baseUrl}/kiosk")
        ->assertSessionHas('issued_kiosk_pairing_code');

    tenancy()->initialize($ctx['tenant']);
    $device = KioskDevice::query()->where('name', 'Anjungan Lobi Selatan')->firstOrFail();
    $menu = Menu::query()->where('route_name', 'tenant.kiosk.index')->first();
    tenancy()->end();

    expect($device->rotation_seconds)->toBe(25)
        ->and($menu)->not->toBeNull()
        ->and($menu?->label_name)->toBe('Mode Kiosk');

    // Admin updates rotation seconds
    $this->actingAs($ctx['admin'])
        ->withoutMiddleware(ScopeSessions::class)
        ->patch("{$baseUrl}/kiosk/devices/{$device->id}", [
            'name' => 'Anjungan Lobi Selatan v2',
            'unit_id' => $ctx['unit']->id,
            'rotation_seconds' => 15,
        ])
        ->assertRedirect("{$baseUrl}/kiosk");

    // Admin generates fresh pairing code
    $this->actingAs($ctx['admin'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/kiosk/devices/{$device->id}/pairing-code")
        ->assertRedirect("{$baseUrl}/kiosk")
        ->assertSessionHas('issued_kiosk_pairing_code');

    // Admin revokes device
    $this->actingAs($ctx['admin'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$baseUrl}/kiosk/devices/{$device->id}/revoke")
        ->assertRedirect("{$baseUrl}/kiosk");

    tenancy()->initialize($ctx['tenant']);
    expect($device->fresh()?->is_active)->toBeFalse();
    tenancy()->end();
});

it('pairs kiosk screen via 6-digit code, renders fullscreen SVG QR display, and supports alternating shared scan', function () use (&$createdTenants): void {
    $ctx = setupKioskUiTenant($createdTenants);
    $baseUrl = "http://{$ctx['slug']}.presentify.test";
    $fixedNow = CarbonImmutable::parse('2026-12-07 08:02:00', 'Asia/Jakarta');
    CarbonImmutable::setTestNow($fixedNow);

    // Unpaired browser visiting /kiosk/display is redirected to /kiosk/pair
    $this->get("{$baseUrl}/kiosk/display")
        ->assertRedirect("{$baseUrl}/kiosk/pair");

    // Pairing page renders fullscreen
    $this->get("{$baseUrl}/kiosk/pair")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/kiosk/pair')
            ->has('tenantBranding.name'),
        );

    tenancy()->initialize($ctx['tenant']);
    $pairingService = app(KioskPairingService::class);
    $device = $pairingService->createDevice('Anjungan Pintu Utama', $ctx['unit']->id, 20);
    $issued = $pairingService->generatePairingCode($device, null, null, $fixedNow);
    tenancy()->end();

    // Claim 6-digit code via JSON returns scoped token + sets cookie
    $claimResponse = $this->postJson("{$baseUrl}/kiosk/pair", [
        'code' => $issued['code'],
    ]);

    $claimResponse->assertOk()
        ->assertJsonPath('device.id', $device->id);

    /** @var string $kioskToken */
    $kioskToken = $claimResponse->json('token');

    // Fullscreen display renders SVG QR with valid kiosk token header
    $this->withHeader(EnsureValidKioskToken::TOKEN_HEADER, $kioskToken)
        ->get("{$baseUrl}/kiosk/display")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/kiosk/display')
            ->where('device.id', $device->id)
            ->has('initialQr.qr_svg')
            ->where('initialQr.rotation_seconds', 20),
        );

    // Alternating shared scan: Check-In by NIP (even though employee has personal bound device!)
    $this->withHeader('Authorization', "Bearer {$kioskToken}")
        ->postJson("{$baseUrl}/kiosk/scan", [
            'identifier' => '199001012026011001',
            'mode' => 'auto',
        ])
        ->assertOk()
        ->assertJsonPath('action', 'check_in')
        ->assertJsonPath('member_name', $ctx['employeeMember']->name);

    // Alternating shared scan later: auto switches to Check-Out
    CarbonImmutable::setTestNow($fixedNow->addHours(9));
    $this->withHeader('Authorization', "Bearer {$kioskToken}")
        ->postJson("{$baseUrl}/kiosk/scan", [
            'identifier' => '199001012026011001',
            'mode' => 'auto',
        ])
        ->assertOk()
        ->assertJsonPath('action', 'check_out');

    // Unknown NIP rejected with 422
    $this->withHeader('Authorization', "Bearer {$kioskToken}")
        ->postJson("{$baseUrl}/kiosk/scan", [
            'identifier' => 'UNKNOWN-NIP',
            'mode' => 'auto',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['identifier']);

    tenancy()->initialize($ctx['tenant']);
    $attendance = Attendance::query()->where('member_id', $ctx['employeeMember']->id)->firstOrFail();
    expect($attendance->check_in_method)->toBe(AttendancePolicy::METHOD_QR_KIOSK)
        ->and($attendance->check_out_method)->toBe(AttendancePolicy::METHOD_QR_KIOSK);
    tenancy()->end();
});
