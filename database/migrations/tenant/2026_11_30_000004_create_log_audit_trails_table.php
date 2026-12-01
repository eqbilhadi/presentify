<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_audit_trails', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->foreignId('actor_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->string('actor_name', 150)->nullable();
            $table->string('action', 80)->index();
            $table->string('auditable_type', 120);
            $table->string('auditable_id', 64)->nullable();
            $table->string('auditable_label', 255)->nullable();
            $table->string('summary', 500)->nullable();
            $table->json('before_json')->nullable();
            $table->json('after_json')->nullable();
            $table->json('metadata_json')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_audit_trails');
    }
};
