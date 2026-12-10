<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sys_ai_quotas', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->string('period_month', 7);
            $table->unsignedBigInteger('monthly_token_limit')->default(500000);
            $table->unsignedBigInteger('tokens_used')->default(0);
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'period_month']);
            $table->index(['period_month', 'is_enabled']);

            $table->foreign('tenant_id')
                ->references('id')
                ->on('sys_tenants')
                ->onUpdate('cascade')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_ai_quotas');
    }
};
