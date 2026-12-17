<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_push_evidence', function (Blueprint $table) {
            $table->id('evidence_id');
            $table->unsignedBigInteger('backlog_id');
            $table->string('branch', 100)->nullable();
            $table->string('commit_sha', 64);
            $table->dateTime('occurred_at')->nullable();
            $table->dateTime('recorded_at');
            $table->string('evidence_source', 32);
            $table->unique(['backlog_id', 'commit_sha'], 'maintenance_push_evidence_unique');
            $table->foreign('backlog_id')->references('backlog_id')->on('maintenance_backlog')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('maintenance_push_evidence')->exists()) {
            throw new RuntimeException('Rollback refused: push evidence exists.');
        }
        Schema::dropIfExists('maintenance_push_evidence');
    }
};
