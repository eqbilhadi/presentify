<?php

declare(strict_types=1);

use App\Services\AI\Exceptions\InvalidAiSqlException;
use App\Services\AI\ReadOnlySqlValidator;

it('allows valid read-only SELECT queries on whitelisted tenant tables and enforces row limit', function (): void {
    $validator = new ReadOnlySqlValidator;

    $sanitized = $validator->validateAndSanitize("```sql\nSELECT m.name, a.late_minutes FROM att_attendances a INNER JOIN org_members m ON m.id = a.member_id WHERE a.status = 'late';\n```");
    expect($sanitized)->toEndWith('LIMIT 100')
        ->and($sanitized)->not->toContain('```')
        ->and($sanitized)->not->toContain(';');

    $clamped = $validator->validateAndSanitize('SELECT id, name FROM org_units LIMIT 500');
    expect($clamped)->toBe('SELECT id, name FROM org_units LIMIT 100');

    $kept = $validator->validateAndSanitize('SELECT id, name FROM org_units LIMIT 15');
    expect($kept)->toBe('SELECT id, name FROM org_units LIMIT 15');

    // Keywords inside quoted string values must not cause false rejections.
    $withLiteral = $validator->validateAndSanitize("SELECT id, reason FROM att_leave_requests WHERE reason LIKE '%update%' LIMIT 10");
    expect($withLiteral)->toBe("SELECT id, reason FROM att_leave_requests WHERE reason LIKE '%update%' LIMIT 10");
});

it('blocks mutation, DDL, multi-statement, comment injection, forbidden tables, cross-schema, and sensitive columns', function (string $maliciousSql): void {
    $validator = new ReadOnlySqlValidator;

    expect(fn () => $validator->validateAndSanitize($maliciousSql))
        ->toThrow(InvalidAiSqlException::class);
})->with([
    'delete mutation' => 'DELETE FROM att_attendances WHERE id = 1',
    'update mutation' => "UPDATE org_members SET name = 'hacked' WHERE id = 1",
    'insert mutation' => "INSERT INTO org_units (name) VALUES ('evil')",
    'drop table' => 'DROP TABLE att_attendances',
    'multi statement' => 'SELECT id FROM org_members; DROP TABLE org_members',
    'line comment injection' => 'SELECT id FROM org_members -- bypass',
    'block comment injection' => 'SELECT /* evil */ id FROM org_members',
    'pragma command' => 'PRAGMA table_info(org_members)',
    'locking read' => 'SELECT id FROM org_members FOR UPDATE',
    'central users table' => 'SELECT id, email FROM users',
    'sys table prefix' => 'SELECT * FROM sys_tenants',
    'sys ai quotas' => 'SELECT * FROM sys_ai_quotas',
    'rbac roles table' => 'SELECT * FROM rbac_roles',
    'auth otp table' => 'SELECT * FROM auth_otp_tokens',
    'kiosk devices table' => 'SELECT * FROM kiosk_devices',
    'audit log table' => 'SELECT * FROM log_audit_trails',
    'sqlite master' => 'SELECT name FROM sqlite_master',
    'information schema' => 'SELECT table_name FROM information_schema.tables',
    'cross database reference' => 'SELECT id FROM presentify_db.org_members',
    'comma join forbidden table' => 'SELECT m.id FROM org_members m, users u',
    'sensitive device fingerprint column' => 'SELECT id, device_fingerprint FROM org_members',
]);
