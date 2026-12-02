<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_location_anomalies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')
                ->constrained('org_members')
                ->cascadeOnDelete();
            $table->foreignId('attendance_id')
                ->nullable()
                ->constrained('att_attendances')
                ->nullOnDelete();
            $table->string('anomaly_type', 40)->index();
            $table->decimal('distance_meters', 10, 2)->nullable();
            $table->decimal('speed_kmh', 10, 2)->nullable();
            $table->json('meta_json')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['member_id', 'created_at']);
            $table->index(['attendance_id', 'anomaly_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_location_anomalies');
    }
};
