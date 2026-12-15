<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'updates')) {
            Schema::table('users', function (Blueprint $table) {
                $table->integer('updates')->default(0)->after('password');
            });
        }

        if (Schema::hasTable('stages') && Schema::hasColumn('stages', 'active')) {
            DB::statement('UPDATE `stages` SET `active` = 1 WHERE `active` IS NULL');

            if (DB::connection()->getDriverName() !== 'sqlite') {
                DB::statement('ALTER TABLE `stages` MODIFY `active` TINYINT(1) NOT NULL DEFAULT 1');
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'updates')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('updates');
            });
        }
    }
};
