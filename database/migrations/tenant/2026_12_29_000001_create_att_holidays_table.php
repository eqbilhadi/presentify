<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_holidays', function (Blueprint $table): void {
            $table->id();
            $table->date('holiday_date')->index();
            $table->string('name', 150);
            $table->string('holiday_type', 30)->default('national');
            $table->boolean('is_recurring')->default(false);
            $table->foreignId('unit_id')
                ->nullable()
                ->constrained('org_units')
                ->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['holiday_date', 'unit_id'], 'att_holidays_date_unit_idx');
            $table->index(['is_recurring', 'holiday_date'], 'att_holidays_recurring_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_holidays');
    }
};
