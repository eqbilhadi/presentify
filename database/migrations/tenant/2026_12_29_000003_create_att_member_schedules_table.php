<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_member_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')
                ->constrained('org_members')
                ->cascadeOnDelete();
            $table->foreignId('work_schedule_id')
                ->nullable()
                ->constrained('att_work_schedules')
                ->nullOnDelete();
            $table->json('custom_weekly_days_json')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('notes', 255)->nullable();
            $table->foreignId('assigned_by_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['member_id', 'effective_from', 'effective_to'],
                'att_member_schedules_member_effective_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_member_schedules');
    }
};
