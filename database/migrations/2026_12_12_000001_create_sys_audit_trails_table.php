<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sys_audit_trails', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->string('actor_name', 150)->nullable();
            $table->string('actor_email', 150)->nullable();
            $table->string('tenant_id', 36)->nullable()->index();
            $table->string('action', 80)->index();
            $table->string('auditable_type', 180)->index();
            $table->string('auditable_id', 64)->nullable();
            $table->string('auditable_label', 255)->nullable();
            $table->string('summary', 500)->nullable();
            $table->json('before_json')->nullable();
            $table->json('after_json')->nullable();
            $table->json('metadata_json')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_audit_trails');
    }
};
