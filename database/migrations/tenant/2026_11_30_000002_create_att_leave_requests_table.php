<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('org_members')->cascadeOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('org_units')->nullOnDelete();
            $table->foreignId('policy_id')->nullable()->constrained('att_policies')->nullOnDelete();
            $table->foreignId('workflow_id')->nullable()->constrained('wf_workflows')->nullOnDelete();
            $table->string('request_type', 50)->default('leave');
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('total_days')->default(1);
            $table->text('reason')->nullable();
            $table->json('custom_data')->nullable();
            $table->json('ocr_payload')->nullable();
            $table->string('attachment_path')->nullable();
            $table->enum('status', ['draft', 'pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->unsignedInteger('current_step')->default(1);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
            $table->index(['unit_id', 'status']);
            $table->index(['start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_leave_requests');
    }
};
