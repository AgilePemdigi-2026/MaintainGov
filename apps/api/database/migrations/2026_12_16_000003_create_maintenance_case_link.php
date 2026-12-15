<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_case_link', function (Blueprint $table) {
            $table->unsignedBigInteger('source_case_id')->primary();
            $table->unsignedBigInteger('target_case_id')->index();
            $table->unsignedBigInteger('confirmed_by');
            $table->timestamp('confirmed_at');
            $table->foreign('source_case_id')->references('case_id')->on('maintenance_case')->restrictOnDelete();
            $table->foreign('target_case_id')->references('case_id')->on('maintenance_case')->restrictOnDelete();
            $table->foreign('confirmed_by')->references('user_id')->on('pengguna_sistem')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_case_link')->exists()) {
            throw new RuntimeException('Rollback refused: confirmed case links exist.');
        }
        Schema::dropIfExists('maintenance_case_link');
    }
};
