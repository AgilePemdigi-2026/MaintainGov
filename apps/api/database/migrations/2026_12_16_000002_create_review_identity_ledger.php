<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_identity', function (Blueprint $table) {
            $table->id('identity_id');
            $table->unsignedBigInteger('user_id');
            $table->string('app_key', 100);
            $table->string('source_namespace', 50);
            $table->string('source_review_id', 100);
            $table->char('identity_sha256', 64)->unique();
            $table->timestamp('first_observed_at');
            $table->index(['user_id', 'app_key']);
            $table->foreign('user_id')->references('user_id')->on('pengguna_sistem')->restrictOnDelete();
        });

        Schema::create('review_version', function (Blueprint $table) {
            $table->id('version_id');
            $table->unsignedBigInteger('identity_id');
            $table->char('content_sha256', 64);
            $table->timestamp('first_observed_at');
            $table->unique(['identity_id', 'content_sha256'], 'review_version_identity_content_unique');
            $table->foreign('identity_id')->references('identity_id')->on('review_identity')->restrictOnDelete();
        });

        Schema::table('ulasan', function (Blueprint $table) {
            // Retain existing review IDs, source text and maintenance links.
            // Historical rows remain null until a separately approved backfill.
            $table->unsignedBigInteger('review_version_id')->nullable();
            $table->index('review_version_id');
            $table->foreign('review_version_id')->references('version_id')->on('review_version')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('review_identity')->exists() || DB::table('review_version')->exists()
            || DB::table('ulasan')->whereNotNull('review_version_id')->exists()) {
            throw new RuntimeException('Rollback refused: review identity evidence exists.');
        }
        Schema::table('ulasan', function (Blueprint $table) {
            $table->dropForeign(['review_version_id']);
            $table->dropIndex(['review_version_id']);
            $table->dropColumn('review_version_id');
        });
        Schema::dropIfExists('review_version');
        Schema::dropIfExists('review_identity');
    }
};
