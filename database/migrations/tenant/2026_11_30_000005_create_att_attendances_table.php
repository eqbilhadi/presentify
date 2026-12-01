<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')
                ->constrained('org_members')
                ->cascadeOnDelete();
            $table->foreignId('unit_id')
                ->nullable()
                ->constrained('org_units')
                ->nullOnDelete();
            $table->foreignId('policy_id')
                ->nullable()
                ->constrained('att_policies')
                ->nullOnDelete();
            $table->date('attendance_date')->index();
            $table->string('work_pattern', 20)->default('fixed');
            $table->string('shift_code', 40)->nullable();
            $table->timestamp('check_in_at')->nullable()->index();
            $table->timestamp('check_out_at')->nullable();
            $table->string('check_in_method', 30)->nullable();
            $table->string('check_out_method', 30)->nullable();
            $table->string('status', 30)->default('present')->index();
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_leave_minutes')->default(0);
            $table->unsignedInteger('worked_minutes')->default(0);
            $table->json('geo_data')->nullable();
            $table->decimal('fraud_score', 5, 2)->nullable();
            $table->boolean('is_offline_sync')->default(false);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['member_id', 'attendance_date']);
            $table->index(['unit_id', 'attendance_date']);
            $table->index(['attendance_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_attendances');
    }
};
