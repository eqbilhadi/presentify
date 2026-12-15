<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auth_sso_tokens', function (Blueprint $table): void {
            $table->foreignId('impersonated_by_user_id')
                ->nullable()
                ->after('target_tenant_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('impersonation_reason', 255)
                ->nullable()
                ->after('impersonated_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('auth_sso_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('impersonated_by_user_id');
            $table->dropColumn('impersonation_reason');
        });
    }
};
