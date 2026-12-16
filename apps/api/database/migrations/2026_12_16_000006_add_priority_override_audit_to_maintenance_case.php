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
            $table->unsignedBigInteger('priority_override_by')->nullable();
            $table->dateTime('priority_override_at')->nullable();
            $table->decimal('priority_override_previous_score', 4, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_case')->whereNotNull('priority_override_at')->exists()) {
            throw new RuntimeException('Rollback refused: priority override evidence exists.');
        }
        Schema::table('maintenance_case', function (Blueprint $table) {
            $table->dropColumn(['priority_override_by', 'priority_override_at', 'priority_override_previous_score']);
        });
    }
};
