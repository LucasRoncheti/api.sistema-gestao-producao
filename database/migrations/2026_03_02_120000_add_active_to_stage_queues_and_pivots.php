<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('stage_queues', function (Blueprint $table) {
            $table->boolean('active')->default(true)->after('queue_notes');
            $table->index('active');
        });

        Schema::table('stage_queue_stages', function (Blueprint $table) {
            $table->boolean('active')->default(true)->after('stage_order');
            $table->index('active');

            $table->dropUnique('stage_queue_stages_stage_queue_id_stage_id_unique');
            $table->dropUnique('stage_queue_stages_stage_queue_id_stage_order_unique');

            $table->unique(['stage_queue_id', 'stage_id', 'active']);
            $table->unique(['stage_queue_id', 'stage_order', 'active']);
        });

        Schema::table('user_stages', function (Blueprint $table) {
            $table->boolean('active')->default(true)->after('stage_id');
            $table->index('active');

            $table->dropUnique('user_stages_user_id_stage_id_unique');
            $table->unique(['user_id', 'stage_id', 'active']);
        });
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
};
