<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'role')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `users` MODIFY `role` ENUM('admin','operator','painel') NOT NULL DEFAULT 'operator'");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'role')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::table('users')->where('role', 'painel')->update(['role' => 'operator']);
            DB::statement("ALTER TABLE `users` MODIFY `role` ENUM('admin','operator') NOT NULL DEFAULT 'operator'");
        }
    }
};
