<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('att_attendances', function (Blueprint $table): void {
            $table->uuid('client_uuid')->nullable()->unique()->after('id');
            $table->string('check_in_photo_path', 500)->nullable()->after('check_out_method');
            $table->string('check_out_photo_path', 500)->nullable()->after('check_in_photo_path');
            $table->string('device_fingerprint', 128)->nullable()->index()->after('geo_data');
            $table->json('liveness_meta')->nullable()->after('device_fingerprint');
            $table->json('integrity_flags')->nullable()->after('liveness_meta');
            $table->timestamp('client_recorded_at')->nullable()->after('is_offline_sync');
            $table->string('offline_payload_signature', 128)->nullable()->after('client_recorded_at');
        });
    }

    public function down(): void
    {
        Schema::table('att_attendances', function (Blueprint $table): void {
            $table->dropUnique(['client_uuid']);
            $table->dropIndex(['device_fingerprint']);
            $table->dropColumn([
                'client_uuid',
                'check_in_photo_path',
                'check_out_photo_path',
                'device_fingerprint',
                'liveness_meta',
                'integrity_flags',
                'client_recorded_at',
                'offline_payload_signature',
            ]);
        });
    }
};
