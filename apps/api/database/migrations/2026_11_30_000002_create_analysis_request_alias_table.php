<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'analysis_request_alias',
            function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('batch_id');
                $table->string('request_key', 100);
                $table->char('source_sha256', 64);
                $table->timestamp('created_at')->nullable();

                $table->unique(
                    ['user_id', 'request_key'],
                    'analysis_request_alias_unique'
                );

                $table->foreign('user_id')
                    ->references('user_id')
                    ->on('pengguna_sistem')
                    ->restrictOnDelete();

                $table->foreign('batch_id')
                    ->references('batch_id')
                    ->on('analysis_batch')
                    ->cascadeOnDelete();
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_request_alias');
    }
};
