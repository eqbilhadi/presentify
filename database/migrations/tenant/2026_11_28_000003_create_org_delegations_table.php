<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_delegations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_member_id')->constrained('org_members')->cascadeOnDelete();
            $table->foreignId('to_member_id')->constrained('org_members')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('org_units')->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['from_member_id', 'is_active']);
            $table->index(['to_member_id', 'is_active']);
            $table->index(['unit_id', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_delegations');
    }
};
