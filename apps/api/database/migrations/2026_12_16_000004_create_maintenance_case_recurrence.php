<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_case_recurrence', function (Blueprint $table) {
            $table->unsignedBigInteger('source_case_id')->primary();
            $table->unsignedBigInteger('target_case_id')->index();
            $table->unsignedBigInteger('confirmed_by');
            // Both audit times are explicitly supplied by the service.
            $table->dateTime('reference_at');
            $table->unsignedInteger('new_evidence_count');
            $table->char('evidence_token', 64);
            $table->dateTime('confirmed_at');
            $table->foreign('source_case_id')->references('case_id')->on('maintenance_case')->restrictOnDelete();
            $table->foreign('target_case_id')->references('case_id')->on('maintenance_case')->restrictOnDelete();
            $table->foreign('confirmed_by')->references('user_id')->on('pengguna_sistem')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_case_recurrence')->exists()) {
            throw new RuntimeException('Rollback refused: confirmed recurrence records exist.');
        }
        Schema::dropIfExists('maintenance_case_recurrence');
    }
};
