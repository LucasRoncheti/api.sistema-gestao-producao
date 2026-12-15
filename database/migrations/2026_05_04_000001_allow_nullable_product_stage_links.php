<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE products DROP FOREIGN KEY products_current_stage_id_foreign');
        DB::statement('ALTER TABLE products DROP FOREIGN KEY products_stage_queue_id_foreign');

        DB::statement('ALTER TABLE products MODIFY current_stage_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE products MODIFY stage_queue_id BIGINT UNSIGNED NULL');

        DB::statement('ALTER TABLE products ADD CONSTRAINT products_current_stage_id_foreign FOREIGN KEY (current_stage_id) REFERENCES stages(id) ON DELETE SET NULL');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_stage_queue_id_foreign FOREIGN KEY (stage_queue_id) REFERENCES stage_queues(id) ON DELETE SET NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE products DROP FOREIGN KEY products_current_stage_id_foreign');
        DB::statement('ALTER TABLE products DROP FOREIGN KEY products_stage_queue_id_foreign');

        DB::statement('ALTER TABLE products MODIFY current_stage_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE products MODIFY stage_queue_id BIGINT UNSIGNED NOT NULL');

        DB::statement('ALTER TABLE products ADD CONSTRAINT products_current_stage_id_foreign FOREIGN KEY (current_stage_id) REFERENCES stages(id)');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_stage_queue_id_foreign FOREIGN KEY (stage_queue_id) REFERENCES stage_queues(id)');
    }
};
