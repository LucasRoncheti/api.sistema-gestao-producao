<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('logs', function (Blueprint $table) {
            $table->string('event_key', 60)->nullable()->after('type')->index();
            $table->foreignId('stage_id')->nullable()->after('collaborator_name')->constrained('stages')->nullOnDelete();
            $table->string('stage_name', 120)->nullable()->after('stage_id');
            $table->foreignId('order_record_id')->nullable()->after('stage_name')->constrained('orders')->nullOnDelete();
            $table->string('order_sequence', 80)->nullable()->after('order_number');
            $table->string('client_name', 255)->nullable()->after('order_sequence');
            $table->string('product_name', 255)->nullable()->after('product_item_id');
            $table->index(['user_id', 'stage_id', 'created_at'], 'logs_user_stage_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('logs', function (Blueprint $table) {
            $table->dropIndex('logs_user_stage_created_index');
            $table->dropConstrainedForeignId('order_record_id');
            $table->dropConstrainedForeignId('stage_id');
            $table->dropColumn([
                'event_key',
                'stage_name',
                'order_sequence',
                'client_name',
                'product_name',
            ]);
        });
    }
};
