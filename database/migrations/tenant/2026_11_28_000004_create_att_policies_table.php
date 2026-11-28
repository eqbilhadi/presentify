<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_policies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 50)->nullable()->unique();
            $table->text('description')->nullable();
            $table->foreignId('unit_id')->nullable()->constrained('org_units')->nullOnDelete();
            $table->string('target_position', 150)->nullable();
            $table->enum('work_pattern', ['fixed', 'shift', 'flexi'])->default('fixed');
            $table->json('rules_json');
            $table->json('custom_fields_schema')->nullable();
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('work_pattern');
            $table->index('is_default');
            $table->index('is_active');
            $table->index(['unit_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_policies');
    }
};
