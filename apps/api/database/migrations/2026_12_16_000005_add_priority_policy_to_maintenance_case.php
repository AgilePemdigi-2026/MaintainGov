<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maintenance_case', function (Blueprint $table) {
            $table->string('priority_model', 40)->nullable();
            $table->unsignedInteger('priority_frequency')->nullable();
            $table->string('priority_input_severity', 20)->nullable();
            $table->decimal('analytical_priority_score', 4, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_case')->whereNotNull('priority_model')->exists()) {
            throw new RuntimeException('Rollback refused: priority policy evidence exists.');
        }
        Schema::table('maintenance_case', function (Blueprint $table) {
            $table->dropColumn(['priority_model', 'priority_frequency', 'priority_input_severity', 'analytical_priority_score']);
        });
    }
};
