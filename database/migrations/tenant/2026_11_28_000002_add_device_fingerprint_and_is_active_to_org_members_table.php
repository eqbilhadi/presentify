<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_members', function (Blueprint $table) {
            $table->string('device_fingerprint')->nullable()->after('nip');
            $table->boolean('is_active')->default(true)->after('status');

            $table->index('device_fingerprint');
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('org_members', function (Blueprint $table) {
            $table->dropIndex(['device_fingerprint']);
            $table->dropIndex(['is_active']);
            $table->dropColumn(['device_fingerprint', 'is_active']);
        });
    }
};
