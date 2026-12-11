<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('att_fraud_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attendance_id')
                ->unique()
                ->constrained('att_attendances')
                ->cascadeOnDelete();
            $table->foreignId('member_id')
                ->constrained('org_members')
                ->cascadeOnDelete();
            $table->decimal('risk_score', 5, 2)->default(0);
            $table->string('risk_level', 20)->default('low')->index();
            $table->json('signals_json')->nullable();
            $table->string('model_name', 100)->nullable();
            $table->timestamp('analyzed_at')->nullable()->index();
            $table->string('review_status', 30)->default('pending')->index();
            $table->foreignId('reviewed_by_member_id')
                ->nullable()
                ->constrained('org_members')
                ->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'analyzed_at']);
            $table->index(['review_status', 'risk_level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('att_fraud_assessments');
    }
};
