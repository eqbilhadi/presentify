<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_schedule_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')
                ->constrained('org_members')
                ->cascadeOnDelete();
            $table->date('schedule_date');
            $table->string('override_type', 20);
            $table->string('shift_code', 40)->nullable();
            $table->string('start_time', 5)->nullable();
            $table->string('end_time', 5)->nullable();
            $table->unsignedInteger('break_minutes')->default(0);
            $table->boolean('crosses_midnight')->default(false);
            $table->foreignId('policy_id')
                ->nullable()
                ->constrained('att_policies')
                ->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->foreignId('assigned_by_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['member_id', 'schedule_date'], 'att_schedule_overrides_member_date_unique');
            $table->index(['schedule_date', 'override_type'], 'att_schedule_overrides_date_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_schedule_overrides');
    }
};
