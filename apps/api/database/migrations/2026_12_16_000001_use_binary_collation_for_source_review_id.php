<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        // Match the parser's case-sensitive IDs without changing stored values.
        // SQLite's existing default BINARY comparison needs no migration.
        DB::statement(
            'ALTER TABLE ulasan MODIFY source_review_id VARCHAR(100) '
            .'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL'
        );
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        // Restore the inherited table collation, but refuse a lossy rollback
        // if distinct IDs would collide under that collation.
        $table = DB::selectOne(
            'SELECT TABLE_COLLATION AS table_collation FROM information_schema.TABLES '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['ulasan']
        );
        $collation = $table?->table_collation;
        if (! is_string($collation) || ! preg_match('/\Autf8mb4_[a-zA-Z0-9_]+\z/', $collation)) {
            throw new \RuntimeException('Cannot determine a safe utf8mb4 rollback collation.');
        }

        $collision = DB::selectOne(
            'SELECT batch_id FROM ulasan GROUP BY batch_id, source_review_id COLLATE '
            .$collation.' HAVING COUNT(*) > 1 LIMIT 1'
        );
        if ($collision !== null) {
            throw new \RuntimeException('Rollback refused: distinct source review IDs would collide.');
        }

        DB::statement(
            'ALTER TABLE ulasan MODIFY source_review_id VARCHAR(100) '
            .'CHARACTER SET utf8mb4 COLLATE '.$collation.' NOT NULL'
        );
    }
};
