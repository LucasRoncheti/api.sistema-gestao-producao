<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('UPDATE products SET current_stage_id = NULL WHERE current_stage_id = 0');
            DB::statement('UPDATE products SET stage_queue_id = NULL WHERE stage_queue_id = 0');

            return;
        }

        $this->dropForeignIfExists('products', 'products_current_stage_id_foreign');
        $this->dropForeignIfExists('products', 'products_stage_queue_id_foreign');

        DB::statement('ALTER TABLE products MODIFY current_stage_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE products MODIFY stage_queue_id BIGINT UNSIGNED NULL');

        DB::statement('UPDATE products SET current_stage_id = NULL WHERE current_stage_id = 0');
        DB::statement('UPDATE products SET stage_queue_id = NULL WHERE stage_queue_id = 0');
        DB::statement('UPDATE products p LEFT JOIN stages s ON s.id = p.current_stage_id SET p.current_stage_id = NULL WHERE p.current_stage_id IS NOT NULL AND s.id IS NULL');
        DB::statement('UPDATE products p LEFT JOIN stage_queues sq ON sq.id = p.stage_queue_id SET p.stage_queue_id = NULL WHERE p.stage_queue_id IS NOT NULL AND sq.id IS NULL');

        $this->addForeignIfMissing('products', 'products_current_stage_id_foreign', 'current_stage_id', 'stages', 'id', 'SET NULL');
        $this->addForeignIfMissing('products', 'products_stage_queue_id_foreign', 'stage_queue_id', 'stage_queues', 'id', 'SET NULL');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        $this->dropForeignIfExists('products', 'products_current_stage_id_foreign');
        $this->dropForeignIfExists('products', 'products_stage_queue_id_foreign');

        DB::statement('ALTER TABLE products MODIFY current_stage_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE products MODIFY stage_queue_id BIGINT UNSIGNED NOT NULL');

        $this->addForeignIfMissing('products', 'products_current_stage_id_foreign', 'current_stage_id', 'stages', 'id', 'RESTRICT');
        $this->addForeignIfMissing('products', 'products_stage_queue_id_foreign', 'stage_queue_id', 'stage_queues', 'id', 'RESTRICT');
    }

    private function addForeignIfMissing(
        string $tableName,
        string $constraintName,
        string $column,
        string $referencedTable,
        string $referencedColumn,
        string $onDelete
    ): void {
        if ($this->foreignExists($tableName, $constraintName)) {
            return;
        }

        DB::statement(
            "ALTER TABLE `{$tableName}` ADD CONSTRAINT `{$constraintName}` FOREIGN KEY (`{$column}`) REFERENCES `{$referencedTable}`(`{$referencedColumn}`) ON DELETE {$onDelete}"
        );
    }

    private function dropForeignIfExists(string $tableName, string $constraintName): void
    {
        if (! $this->foreignExists($tableName, $constraintName)) {
            return;
        }

        DB::statement("ALTER TABLE `{$tableName}` DROP FOREIGN KEY `{$constraintName}`");
    }

    private function foreignExists(string $tableName, string $constraintName): bool
    {
        $result = DB::select(
            'SELECT COUNT(*) AS total FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = ? AND constraint_type = "FOREIGN KEY"',
            [$tableName, $constraintName]
        );

        return (int) ($result[0]->total ?? 0) > 0;
    }
};
