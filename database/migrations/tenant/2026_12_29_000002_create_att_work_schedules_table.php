<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 50)->unique();
            $table->string('description', 500)->nullable();
            $table->foreignId('unit_id')
                ->nullable()
                ->constrained('org_units')
                ->nullOnDelete();
            $table->foreignId('policy_id')
                ->nullable()
                ->constrained('att_policies')
                ->nullOnDelete();
            $table->json('weekly_days_json');
            $table->boolean('is_default')->default(false)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->index(['unit_id', 'is_active'], 'att_work_schedules_unit_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_work_schedules');
    }
};
