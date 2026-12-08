<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_overtime_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('org_members')->cascadeOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('org_units')->nullOnDelete();
            $table->foreignId('policy_id')->nullable()->constrained('att_policies')->nullOnDelete();
            $table->foreignId('workflow_id')->nullable()->constrained('wf_workflows')->nullOnDelete();
            $table->foreignId('attendance_id')->nullable()->constrained('att_attendances')->nullOnDelete();
            $table->date('overtime_date');
            $table->string('start_time', 8);
            $table->string('end_time', 8);
            $table->unsignedInteger('duration_minutes')->default(0);
            $table->unsignedInteger('approved_minutes')->nullable();
            $table->string('overtime_type', 30)->default('workday');
            $table->text('reason');
            $table->enum('status', ['draft', 'pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->unsignedInteger('current_step')->default(1);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
            $table->index(['unit_id', 'status']);
            $table->index(['overtime_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_overtime_requests');
    }
};
