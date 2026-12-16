<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BASE = ['Ready for Development', 'Sedang Dikerjakan', 'Ready for Pull Request', 'Selesai'];

    public function up(): void
    {
        // MySQL/MariaDB already use the extended enum from 2026_11_14_000004.
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('maintenance_backlog', function (Blueprint $table) {
                $table->enum('status', [...self::BASE, 'Ready for Merge'])->default('Ready for Development')->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            if (DB::table('maintenance_backlog')->where('status', 'Ready for Merge')->exists()) {
                throw new RuntimeException('Rollback would invalidate Ready for Merge records.');
            }
            Schema::table('maintenance_backlog', function (Blueprint $table) {
                $table->enum('status', self::BASE)->default('Ready for Development')->change();
            });
        }
    }
};
