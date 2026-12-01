<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wf_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_id')->nullable()->constrained('wf_workflows')->nullOnDelete();
            $table->string('approvable_type');
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedInteger('step_order');
            $table->string('step_name');
            $table->string('approver_type', 50)->default('unit_leader');
            $table->string('approver_role_id', 26)->nullable();
            $table->foreignId('assigned_member_id')->nullable()->constrained('org_members')->nullOnDelete();
            $table->foreignId('acted_by_member_id')->nullable()->constrained('org_members')->nullOnDelete();
            $table->foreignId('delegation_id')->nullable()->constrained('org_delegations')->nullOnDelete();
            $table->enum('status', ['pending', 'approved', 'rejected', 'skipped', 'cancelled'])->default('pending');
            $table->text('decision_notes')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->timestamps();

            $table->index(['approvable_type', 'approvable_id', 'step_order'], 'wf_approvals_approvable_step_idx');
            $table->index(['status', 'assigned_member_id']);
            $table->index(['status', 'approver_role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wf_approvals');
    }
};
