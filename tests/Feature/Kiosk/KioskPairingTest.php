<?php

declare(strict_types=1);

use App\Http\Middleware\Tenant\EnsureValidKioskToken;
use App\Models\AuditTrail;
use App\Models\KioskDevice;
use App\Models\KioskPairingCode;
use App\Models\Member;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Services\Kiosk\KioskPairingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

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
 * @return array{tenant: Tenant, slug: string, adminUser: User, adminMember: Member, unit: Unit}
 */
function setupKioskTenant(array &$createdTenants): array
{
    $slug = 'ksk'.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $adminUser = User::factory()->create();
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $adminUser->id,
        'is_active' => true,
    ]);

    tenancy()->initialize($tenant);

    $unit = Unit::query()->create([
        'name' => 'Lobi Pelayanan Utama',
        'code' => 'LOBI-01',
        'is_active' => true,
    ]);

    $adminMember = Member::query()->create([
        'global_user_id' => $adminUser->id,
        'unit_id' => $unit->id,
        'nip' => 'ADM-'.$slug,
        'name' => $adminUser->name,
        'is_active' => true,
    ]);

    return [
        'tenant' => $tenant,
        'slug' => $slug,
        'adminUser' => $adminUser,
        'adminMember' => $adminMember,
        'unit' => $unit,
    ];
}

it('generates a 6-digit hashed pairing code with 10-minute TTL and invalidates previous unused codes', function () use (&$createdTenants): void {
    $ctx = setupKioskTenant($createdTenants);
    $service = app(KioskPairingService::class);
    $now = CarbonImmutable::parse('2026-12-07 08:00:00', 'Asia/Jakarta');

    $device = $service->createDevice(
        name: 'Anjungan Lobi Barat',
        unitId: $ctx['unit']->id,
        rotationSeconds: 20,
        actorMember: $ctx['adminMember'],
        actorUser: $ctx['adminUser'],
    );

    expect($device->id)->toBeString()->toHaveLength(26)
        ->and($device->isPaired())->toBeFalse()
        ->and($device->totp_secret)->not->toBeEmpty();

    $first = $service->generatePairingCode(
        device: $device,
        createdByMember: $ctx['adminMember'],
        actorUser: $ctx['adminUser'],
        now: $now,
    );

    expect($first['code'])->toMatch('/^\d{6}$/')
        ->and($first['pairing_code']->code_hash)->toBe(KioskPairingService::hashSecret($first['code']))
        ->and($first['pairing_code']->code_hash)->not->toBe($first['code'])
        ->and($first['expires_at']->equalTo($now->addMinutes(10)))->toBeTrue();

    $second = $service->generatePairingCode(
        device: $device,
        createdByMember: $ctx['adminMember'],
        actorUser: $ctx['adminUser'],
        now: $now->addMinute(),
    );

    $firstCodeFresh = KioskPairingCode::query()->findOrFail($first['pairing_code']->id);
    expect($firstCodeFresh->isExpired($now->addMinute()))->toBeTrue()
        ->and($second['pairing_code']->isExpired($now->addMinute()))->toBeFalse();

    $auditActions = AuditTrail::query()->pluck('action')->all();
    expect($auditActions)->toContain('kiosk_device_created', 'kiosk_pairing_code_generated');
});

it('claims a valid 6-digit pairing code into a scoped SHA-256 kiosk token and rejects reused or expired codes', function () use (&$createdTenants): void {
    $ctx = setupKioskTenant($createdTenants);
    $service = app(KioskPairingService::class);
    $now = CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta');

    $device = $service->createDevice(
        name: 'Anjungan Pintu Masuk',
        unitId: $ctx['unit']->id,
        rotationSeconds: 15,
        actorMember: $ctx['adminMember'],
        actorUser: $ctx['adminUser'],
    );

    $generated = $service->generatePairingCode(
        device: $device,
        createdByMember: $ctx['adminMember'],
        actorUser: $ctx['adminUser'],
        now: $now,
    );

    // Reject expired code after 10 minutes
    expect(fn () => $service->claimPairingCode($generated['code'], $now->addMinutes(11)))
        ->toThrow(ValidationException::class, 'kedaluwarsa');

    // Claim within TTL (with spaces/dashes stripped)
    $formattedCode = substr($generated['code'], 0, 3).'-'.substr($generated['code'], 3, 3);
    $claimed = $service->claimPairingCode($formattedCode, $now->addMinutes(2));

    expect($claimed['token'])->toStartWith(KioskPairingService::KIOSK_TOKEN_PREFIX)
        ->and($claimed['scopes'])->toBe(['kiosk.qr.display', 'kiosk.scan'])
        ->and($claimed['device']->isPaired())->toBeTrue()
        ->and($claimed['device']->token_hash)->toBe(KioskPairingService::hashSecret($claimed['token']));

    // Reject already-used code
    expect(fn () => $service->claimPairingCode($generated['code'], $now->addMinutes(3)))
        ->toThrow(ValidationException::class, 'sudah pernah digunakan');

    // Reject malformed code
    expect(fn () => $service->claimPairingCode('12ab', $now->addMinutes(3)))
        ->toThrow(ValidationException::class, '6 digit angka');

    // Reject unknown code
    expect(fn () => $service->claimPairingCode('000000', $now->addMinutes(3)))
        ->toThrow(ValidationException::class);
});

it('enforces scoped kiosk token authentication via EnsureValidKioskToken middleware and blocks unauthorized scopes or revoked devices', function () use (&$createdTenants): void {
    $ctx = setupKioskTenant($createdTenants);
    $service = app(KioskPairingService::class);

    $device = $service->createDevice(
        name: 'Anjungan Lobi Timur',
        unitId: $ctx['unit']->id,
        rotationSeconds: 25,
        actorMember: $ctx['adminMember'],
        actorUser: $ctx['adminUser'],
    );

    $generated = $service->generatePairingCode(
        device: $device,
        createdByMember: $ctx['adminMember'],
        actorUser: $ctx['adminUser'],
    );
    $claimed = $service->claimPairingCode($generated['code']);
    $plainToken = $claimed['token'];

    tenancy()->end();

    Route::middleware([
        'web',
        InitializeTenancyBySubdomain::class,
        PreventAccessFromCentralDomains::class,
    ])->group(function (): void {
        Route::get('/_test/kiosk/qr', function (Request $request) {
            /** @var KioskDevice $kiosk */
            $kiosk = $request->attributes->get(EnsureValidKioskToken::REQUEST_DEVICE_ATTRIBUTE);

            return response()->json([
                'device_id' => $kiosk->id,
                'scopes' => $request->attributes->get(EnsureValidKioskToken::REQUEST_SCOPES_ATTRIBUTE),
            ]);
        })->middleware('kiosk.token:kiosk.qr.display');

        Route::get('/_test/kiosk/scan', function (Request $request) {
            /** @var KioskDevice $kiosk */
            $kiosk = $request->attributes->get(EnsureValidKioskToken::REQUEST_DEVICE_ATTRIBUTE);

            return response()->json(['device_id' => $kiosk->id]);
        })->middleware('kiosk.token:kiosk.scan');

        Route::get('/_test/kiosk/admin-only', function () {
            return response()->json(['ok' => true]);
        })->middleware('kiosk.token:kiosk.manage');
    });

    $baseUrl = "http://{$ctx['slug']}.presentify.test";

    // Missing token -> 401
    $this->getJson("{$baseUrl}/_test/kiosk/qr")
        ->assertUnauthorized();

    // Invalid token -> 401
    $this->withHeader('Authorization', 'Bearer ksk_invalid_token_value')
        ->getJson("{$baseUrl}/_test/kiosk/qr")
        ->assertUnauthorized();

    // Valid Bearer token with allowed scope kiosk.qr.display -> 200
    $this->withHeader('Authorization', "Bearer {$plainToken}")
        ->getJson("{$baseUrl}/_test/kiosk/qr")
        ->assertOk()
        ->assertJson([
            'device_id' => $device->id,
            'scopes' => ['kiosk.qr.display', 'kiosk.scan'],
        ]);

    // Valid X-Kiosk-Token header with allowed scope kiosk.scan -> 200
    $this->withHeader(EnsureValidKioskToken::TOKEN_HEADER, $plainToken)
        ->getJson("{$baseUrl}/_test/kiosk/scan")
        ->assertOk()
        ->assertJson(['device_id' => $device->id]);

    // Valid kiosk token attempting unauthorized scope kiosk.manage -> 403
    $this->withHeader('Authorization', "Bearer {$plainToken}")
        ->getJson("{$baseUrl}/_test/kiosk/admin-only")
        ->assertForbidden();

    // Revoking device immediately invalidates token -> 401
    tenancy()->initialize($ctx['tenant']);
    $service->revokeDevice($device->fresh() ?? $device, $ctx['adminMember'], $ctx['adminUser']);
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$plainToken}")
        ->getJson("{$baseUrl}/_test/kiosk/qr")
        ->assertUnauthorized();
});
