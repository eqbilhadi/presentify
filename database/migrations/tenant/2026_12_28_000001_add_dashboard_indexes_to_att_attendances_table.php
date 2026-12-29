<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('att_attendances', function (Blueprint $table): void {
            $table->index(['is_offline_sync', 'updated_at'], 'att_attendances_offline_updated_idx');
            $table->index(['unit_id', 'attendance_date', 'status'], 'att_attendances_unit_date_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('att_attendances', function (Blueprint $table): void {
            $table->dropIndex('att_attendances_offline_updated_idx');
            $table->dropIndex('att_attendances_unit_date_status_idx');
        });
    }
};
