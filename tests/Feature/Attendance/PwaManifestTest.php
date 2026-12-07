<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

it('provides valid PWA manifest, icons, service worker script, and HTML manifest links', function () use (&$createdTenants): void {
    expect(File::exists(public_path('manifest.webmanifest')))->toBeTrue()
        ->and(File::exists(public_path('sw.js')))->toBeTrue()
        ->and(File::exists(public_path('icons/icon-192.png')))->toBeTrue()
        ->and(File::exists(public_path('icons/icon-512.png')))->toBeTrue()
        ->and(File::exists(public_path('icons/icon.svg')))->toBeTrue();

    $manifestRaw = File::get(public_path('manifest.webmanifest'));
    $manifest = json_decode($manifestRaw, true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['start_url'] ?? null)->toBe('/attendance/check-in')
        ->and($manifest['display'] ?? null)->toBe('standalone')
        ->and($manifest['icons'] ?? [])->toHaveCount(3);

    $swContent = File::get(public_path('sw.js'));
    expect($swContent)->toContain('/attendance/check-in')
        ->toContain('/attendance/offline-token');

    $slug = 'pwa'.uniqid();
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
    tenancy()->end();

    $response = $this->actingAs($user)
        ->withoutMiddleware(ScopeSessions::class)
        ->get("http://{$slug}.presentify.test/attendance/check-in");

    $response->assertOk()
        ->assertSee('rel="manifest"', false)
        ->assertSee('/manifest.webmanifest', false)
        ->assertSee('name="theme-color"', false);
});
