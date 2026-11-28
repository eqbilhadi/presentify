<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('org_units')->nullOnDelete();
            $table->string('path', 500)->default('');
            $table->unsignedInteger('depth')->default(0);
            $table->string('name');
            $table->string('code', 50)->nullable()->unique();
            $table->foreignId('leader_member_id')->nullable()->constrained('org_members')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('parent_id');
            $table->index('path');
            $table->index('depth');
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_units');
    }
};
