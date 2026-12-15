<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_setting_stage', function (Blueprint $table) {
            $table->boolean('can_view')->default(false)->after('permission');
            $table->boolean('can_edit')->default(false)->after('can_view');
            $table->boolean('can_stage_list')->default(false)->after('can_edit');
        });

        DB::table('stock_setting_stage')
            ->where('permission', 'view')
            ->update(['can_view' => true]);

        DB::table('stock_setting_stage')
            ->where('permission', 'edit')
            ->update(['can_view' => true, 'can_edit' => true]);

        DB::table('stock_setting_stage')
            ->where('permission', 'stage_list')
            ->update(['can_stage_list' => true]);
    }

    public function down(): void
    {
        Schema::table('stock_setting_stage', function (Blueprint $table) {
            $table->dropColumn(['can_view', 'can_edit', 'can_stage_list']);
        });
    }
};
