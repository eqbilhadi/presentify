<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_member_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')
                ->constrained('org_members')
                ->cascadeOnDelete();
            $table->string('fingerprint_hash', 128)->index();
            $table->string('device_label', 150)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('bound_at');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->foreignId('revoked_by_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->string('revoke_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['member_id', 'revoked_at']);
            $table->index(['member_id', 'fingerprint_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_member_devices');
    }
};
