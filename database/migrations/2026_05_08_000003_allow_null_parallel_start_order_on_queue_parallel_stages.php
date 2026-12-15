<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('queue_parallel_stages') || ! Schema::hasColumn('queue_parallel_stages', 'parallel_start_order')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        DB::statement('ALTER TABLE `queue_parallel_stages` MODIFY `parallel_start_order` INT NULL');
    }

    public function down(): void
    {
        if (! Schema::hasTable('queue_parallel_stages') || ! Schema::hasColumn('queue_parallel_stages', 'parallel_start_order')) {
            return;
        }

        DB::statement('UPDATE `queue_parallel_stages` SET `parallel_start_order` = 1 WHERE `parallel_start_order` IS NULL');

        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        DB::statement('ALTER TABLE `queue_parallel_stages` MODIFY `parallel_start_order` INT NOT NULL');
    }
};
