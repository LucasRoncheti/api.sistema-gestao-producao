<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_stages', function (Blueprint $table) {
            $table->boolean('can_view_new_orders')
                ->default(false)
                ->after('active');
            $table->index(
                ['user_id', 'active', 'can_view_new_orders'],
                'user_stages_new_order_visibility_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('user_stages', function (Blueprint $table) {
            $table->dropIndex('user_stages_new_order_visibility_index');
            $table->dropColumn('can_view_new_orders');
        });
    }
};
