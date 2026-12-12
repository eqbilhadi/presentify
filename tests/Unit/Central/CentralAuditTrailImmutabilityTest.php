<?php

declare(strict_types=1);

use App\Models\CentralAuditTrail;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Central\CentralAuditTrailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('enforces immutability on CentralAuditTrail and redacts sensitive fields', function (): void {
    $actor = User::factory()->create(['name' => 'Superadmin Audit', 'email' => 'audit@presentify.test']);
    $service = app(CentralAuditTrailService::class);

    $entry = $service->record(
        action: CentralAuditTrail::ACTION_CENTRAL_USER_CREATED,
        auditableType: Tenant::class,
        auditableId: 'tenant-123',
        auditableLabel: 'Uji Sensitif',
        summary: 'Mencatat data dengan field sensitif.',
        before: [
            'name' => 'Lama',
            'password' => 'secret-old',
        ],
        after: [
            'name' => 'Baru',
            'api_key' => 'AIza-secret-key',
            'nested' => [
                'token_hash' => 'abc123',
                'safe' => 'tetap-tampil',
            ],
        ],
        metadata: [
            'two_factor_secret' => 'TOTP-SECRET',
            'source' => 'unit-test',
        ],
        actorUser: $actor,
    );

    expect($entry->actor_user_id)->toBe($actor->id)
        ->and($entry->actor_email)->toBe('audit@presentify.test')
        ->and($entry->before_json['password'] ?? null)->toBe('[REDACTED]')
        ->and($entry->after_json['api_key'] ?? null)->toBe('[REDACTED]')
        ->and($entry->after_json['nested']['token_hash'] ?? null)->toBe('[REDACTED]')
        ->and($entry->after_json['nested']['safe'] ?? null)->toBe('tetap-tampil')
        ->and($entry->metadata_json['two_factor_secret'] ?? null)->toBe('[REDACTED]')
        ->and($entry->metadata_json['source'] ?? null)->toBe('unit-test');

    expect(fn () => $entry->update(['summary' => 'Diubah paksa']))
        ->toThrow(LogicException::class);

    expect(fn () => $entry->delete())
        ->toThrow(LogicException::class);
});
