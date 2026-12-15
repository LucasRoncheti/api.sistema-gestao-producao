<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addActiveColumnAndIndex('stage_queues', 'queue_notes');
        $this->addActiveColumnAndIndex('stage_queue_stages', 'stage_order');
        $this->addActiveColumnAndIndex('user_stages', 'stage_id');

        $this->dropIndexIfExists('stage_queue_stages', 'stage_queue_stages_stage_queue_id_stage_id_unique');
        $this->dropIndexIfExists('stage_queue_stages', 'uq_stage_queue_stage');
        $this->dropIndexIfExists('stage_queue_stages', 'stage_queue_stages_stage_queue_id_stage_order_unique');
        $this->dropIndexIfExists('stage_queue_stages', 'uq_stage_queue_order');
        $this->addUniqueIndexIfMissing('stage_queue_stages', 'stage_queue_stages_stage_queue_id_stage_id_active_unique', ['stage_queue_id', 'stage_id', 'active']);
        $this->addUniqueIndexIfMissing('stage_queue_stages', 'stage_queue_stages_stage_queue_id_stage_order_active_unique', ['stage_queue_id', 'stage_order', 'active']);

        $this->dropIndexIfExists('user_stages', 'user_stages_user_id_stage_id_unique');
        $this->addUniqueIndexIfMissing('user_stages', 'user_stages_user_id_stage_id_active_unique', ['user_id', 'stage_id', 'active']);
    }

    public function down(): void
    {
        Schema::table('user_stages', function (Blueprint $table) {
            $table->dropUnique('user_stages_user_id_stage_id_active_unique');
            $table->unique(['user_id', 'stage_id']);
            $table->dropColumn('active');
        });

        Schema::table('stage_queue_stages', function (Blueprint $table) {
            $table->dropUnique('stage_queue_stages_stage_queue_id_stage_id_active_unique');
            $table->dropUnique('stage_queue_stages_stage_queue_id_stage_order_active_unique');

            $table->unique(['stage_queue_id', 'stage_id']);
            $table->unique(['stage_queue_id', 'stage_order']);
            $table->dropColumn('active');
        });

        Schema::table('stage_queues', function (Blueprint $table) {
            $table->dropColumn('active');
        });
    }

    private function addActiveColumnAndIndex(string $tableName, string $afterColumn): void
    {
        if (! Schema::hasColumn($tableName, 'active')) {
            Schema::table($tableName, function (Blueprint $table) use ($afterColumn) {
                $table->boolean('active')->default(true)->after($afterColumn);
            });
        }

        DB::statement("UPDATE `{$tableName}` SET `active` = 1 WHERE `active` IS NULL");

        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE `{$tableName}` MODIFY `active` TINYINT(1) NOT NULL DEFAULT 1");
        }

        $this->addIndexIfMissing($tableName, "{$tableName}_active_index", ['active']);
    }

    private function addIndexIfMissing(string $tableName, string $indexName, array $columns): void
    {
        if ($this->indexExists($tableName, $indexName)) {
            return;
        }

        $columnList = implode('`, `', $columns);

        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName) {
                $table->index($columns, $indexName);
            });

            return;
        }

        DB::statement("ALTER TABLE `{$tableName}` ADD INDEX `{$indexName}` (`{$columnList}`)");
    }

    private function addUniqueIndexIfMissing(string $tableName, string $indexName, array $columns): void
    {
        if ($this->indexExists($tableName, $indexName)) {
            return;
        }

        $columnList = implode('`, `', $columns);

        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName) {
                $table->unique($columns, $indexName);
            });

            return;
        }

        DB::statement("ALTER TABLE `{$tableName}` ADD UNIQUE `{$indexName}` (`{$columnList}`)");
    }

    private function dropIndexIfExists(string $tableName, string $indexName): void
    {
        if (! $this->indexExists($tableName, $indexName)) {
            return;
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table($tableName, function (Blueprint $table) use ($indexName) {
                $table->dropIndex($indexName);
            });

            return;
        }

        DB::statement("ALTER TABLE `{$tableName}` DROP INDEX `{$indexName}`");
    }

    private function indexExists(string $tableName, string $indexName): bool
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list('{$tableName}')");

            foreach ($indexes as $index) {
                if (($index->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        $result = DB::select(
            'SELECT COUNT(*) AS total FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
            [$tableName, $indexName]
        );

        return (int) ($result[0]->total ?? 0) > 0;
    }
};
