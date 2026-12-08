<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_correction_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('org_members')->cascadeOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('org_units')->nullOnDelete();
            $table->foreignId('policy_id')->nullable()->constrained('att_policies')->nullOnDelete();
            $table->foreignId('workflow_id')->nullable()->constrained('wf_workflows')->nullOnDelete();
            $table->foreignId('attendance_id')->nullable()->constrained('att_attendances')->nullOnDelete();
            $table->date('attendance_date');
            $table->string('correction_type', 40)->default('time_adjustment');
            $table->string('requested_check_in_time', 8)->nullable();
            $table->string('requested_check_out_time', 8)->nullable();
            $table->string('requested_status', 30)->nullable();
            $table->text('reason');
            $table->enum('status', ['draft', 'pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->unsignedInteger('current_step')->default(1);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
            $table->index(['unit_id', 'status']);
            $table->index(['attendance_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_correction_requests');
    }
};
