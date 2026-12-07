<?php

declare(strict_types=1);

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\KioskDevice;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\Kiosk\KioskPairingService;
use App\Services\Kiosk\KioskQrService;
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
 *     user: User,
 *     member: Member,
 *     device: KioskDevice,
 *     kioskToken: string,
 * }
 */
function setupKioskQrTenant(array &$createdTenants): array
{
    $slug = 'kqr'.uniqid();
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

    $role = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();
    $user->assignRole($role);

    $unit = Unit::query()->create([
        'name' => 'Lobi Pelayanan',
        'code' => 'LOBI',
        'is_active' => true,
    ]);

    $member = Member::query()->create([
        'global_user_id' => $user->id,
        'unit_id' => $unit->id,
        'nip' => 'EMP-'.$slug,
        'name' => $user->name,
        'is_active' => true,
    ]);

    AttendancePolicy::query()->create([
        'name' => 'Kebijakan Kiosk QR',
        'code' => 'KIOSK-QR',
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

    $pairingService = app(KioskPairingService::class);
    $device = $pairingService->createDevice(
        name: 'Anjungan Lobi Utama',
        unitId: $unit->id,
        rotationSeconds: 20,
        actorMember: $member,
        actorUser: $user,
    );
    $generated = $pairingService->generatePairingCode($device, $member, $user);
    $claimed = $pairingService->claimPairingCode($generated['code']);

    tenancy()->end();

    return [
        'tenant' => $tenant,
        'slug' => $slug,
        'user' => $user,
        'member' => $member,
        'device' => $claimed['device'],
        'kioskToken' => $claimed['token'],
    ];
}

it('serves rotating TOTP QR tokens on GET /kiosk/qr-token only for authorized kiosk devices', function () use (&$createdTenants): void {
    $ctx = setupKioskQrTenant($createdTenants);
    $url = "http://{$ctx['slug']}.presentify.test/kiosk/qr-token";

    // Unauthenticated request rejected
    $this->getJson($url)->assertUnauthorized();

    // Authorized kiosk token returns dynamic QR payload with no-store cache header
    $response = $this->withHeader('Authorization', "Bearer {$ctx['kioskToken']}")
        ->getJson($url);

    $response->assertOk()
        ->assertJsonStructure([
            'qr_token',
            'device_id',
            'device_name',
            'unit_id',
            'window',
            'rotation_seconds',
            'remaining_seconds',
            'generated_at',
            'expires_at',
        ])
        ->assertJsonPath('device_id', $ctx['device']->id)
        ->assertJsonPath('rotation_seconds', 20);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('records qr_kiosk check-in and check-out with valid rotating QR token and rejects missing, expired, or tampered tokens', function () use (&$createdTenants): void {
    $ctx = setupKioskQrTenant($createdTenants);
    $baseUrl = "http://{$ctx['slug']}.presentify.test";
    $fixedNow = CarbonImmutable::parse('2026-12-07 08:05:00', 'Asia/Jakarta');
    CarbonImmutable::setTestNow($fixedNow);

    // 1. Fetch active QR token from kiosk endpoint
    $qrResponse = $this->withHeader('Authorization', "Bearer {$ctx['kioskToken']}")
        ->getJson("{$baseUrl}/kiosk/qr-token")
        ->assertOk();

    /** @var string $activeQrToken */
    $activeQrToken = $qrResponse->json('qr_token');

    // 2. Missing kiosk_qr_token -> 422
    $this->actingAs($ctx['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_QR_KIOSK,
            'device_fingerprint' => str_repeat('a', 64),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['kiosk_qr_token']);

    // 3. Tampered QR token -> 422
    $parts = explode('.', $activeQrToken);
    $fakeQr = implode('.', [$parts[0], $parts[1], $parts[2], $parts[3] === '99999999' ? '88888888' : '99999999']);
    $this->actingAs($ctx['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_QR_KIOSK,
            'kiosk_qr_token' => $fakeQr,
            'device_fingerprint' => str_repeat('a', 64),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['kiosk_qr_token']);

    // 4. Expired QR token (old window beyond +-1 tolerance) -> 422
    tenancy()->initialize($ctx['tenant']);
    $expiredQr = app(KioskQrService::class)->generateQrToken(
        $ctx['device'],
        $fixedNow->subSeconds(60),
    )['qr_token'];
    tenancy()->end();

    $this->actingAs($ctx['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_QR_KIOSK,
            'kiosk_qr_token' => $expiredQr,
            'device_fingerprint' => str_repeat('a', 64),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['kiosk_qr_token']);

    // 5. Valid active QR token -> 201 Created with check_in_method = qr_kiosk
    $this->actingAs($ctx['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-in", [
            'method' => AttendancePolicy::METHOD_QR_KIOSK,
            'kiosk_qr_token' => $activeQrToken,
            'device_fingerprint' => str_repeat('a', 64),
        ])
        ->assertCreated()
        ->assertJsonPath('attendance.check_in_method', AttendancePolicy::METHOD_QR_KIOSK);

    // 6. Check-out later using fresh QR token -> 200 OK with check_out_method = qr_kiosk
    $checkOutTime = $fixedNow->addHours(9);
    CarbonImmutable::setTestNow($checkOutTime);

    $checkOutQr = $this->withHeader('Authorization', "Bearer {$ctx['kioskToken']}")
        ->getJson("{$baseUrl}/kiosk/qr-token")
        ->assertOk()
        ->json('qr_token');

    $this->actingAs($ctx['user'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$baseUrl}/attendance/check-out", [
            'method' => AttendancePolicy::METHOD_QR_KIOSK,
            'kiosk_qr_token' => $checkOutQr,
            'device_fingerprint' => str_repeat('a', 64),
        ])
        ->assertOk()
        ->assertJsonPath('attendance.check_out_method', AttendancePolicy::METHOD_QR_KIOSK);

    tenancy()->initialize($ctx['tenant']);
    $attendance = Attendance::query()->where('member_id', $ctx['member']->id)->firstOrFail();

    expect($attendance->check_in_method)->toBe(AttendancePolicy::METHOD_QR_KIOSK)
        ->and($attendance->check_out_method)->toBe(AttendancePolicy::METHOD_QR_KIOSK)
        ->and($attendance->integrity_flags['kiosk']['check_in']['device_id'] ?? null)->toBe($ctx['device']->id)
        ->and($attendance->integrity_flags['kiosk']['check_out']['device_id'] ?? null)->toBe($ctx['device']->id);
});
