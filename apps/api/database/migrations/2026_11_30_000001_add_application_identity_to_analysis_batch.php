<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analysis_batch', function (Blueprint $table) {
            $table->string('app_key', 100)->nullable();
            $table->char('canonical_sha256', 64)->nullable();

            $table->unique(
                ['user_id', 'app_key', 'canonical_sha256'],
                'analysis_batch_app_fingerprint_unique'
            );

            $table->index(
                ['app_key', 'status_analisis'],
                'analysis_batch_app_status_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('analysis_batch', function (Blueprint $table) {
            $table->dropUnique(
                'analysis_batch_app_fingerprint_unique'
            );

            $table->dropIndex(
                'analysis_batch_app_status_index'
            );

            $table->dropColumn([
                'app_key',
                'canonical_sha256'
            ]);
        });
    }
};
