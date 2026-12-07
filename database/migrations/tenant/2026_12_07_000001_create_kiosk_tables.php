<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kiosk_devices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 150);
            $table->foreignId('unit_id')
                ->nullable()
                ->constrained('org_units')
                ->nullOnDelete();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('totp_secret', 128);
            $table->unsignedSmallInteger('rotation_seconds')->default(20);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'paired_at']);
        });

        Schema::create('kiosk_pairing_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->foreignUlid('kiosk_device_id')
                ->constrained('kiosk_devices')
                ->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamp('used_at')->nullable()->index();
            $table->foreignId('created_by_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['kiosk_device_id', 'used_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_pairing_codes');
        Schema::dropIfExists('kiosk_devices');
    }
};
