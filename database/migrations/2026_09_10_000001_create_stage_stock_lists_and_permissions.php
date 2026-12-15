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
            $table->string('permission', 30)->default('view')->after('stage_id')->index();
        });

        DB::table('stock_setting_stage')->update(['permission' => 'edit']);

        Schema::create('stock_stage_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stage_id')->constrained('stages')->cascadeOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('position')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['stage_id', 'active', 'position']);
        });

        Schema::create('stock_stage_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_stage_list_id')->constrained('stock_stage_lists')->cascadeOnDelete();
            $table->foreignId('supply_id')->constrained('supplies')->restrictOnDelete();
            $table->foreignId('supply_variation_id')->constrained('supply_variations')->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['stock_stage_list_id', 'supply_variation_id'], 'stock_stage_list_variation_unique');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('collaborator_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->string('collaborator_name', 120)->nullable()->after('collaborator_id');
            $table->foreignId('stock_stage_list_id')->nullable()->after('collaborator_name')->constrained('stock_stage_lists')->nullOnDelete();
            $table->foreignId('stock_stage_list_item_id')->nullable()->after('stock_stage_list_id')->constrained('stock_stage_list_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_stage_list_item_id');
            $table->dropConstrainedForeignId('stock_stage_list_id');
            $table->dropConstrainedForeignId('collaborator_id');
            $table->dropColumn('collaborator_name');
        });
        Schema::dropIfExists('stock_stage_list_items');
        Schema::dropIfExists('stock_stage_lists');
        Schema::table('stock_setting_stage', function (Blueprint $table) {
            $table->dropIndex(['permission']);
            $table->dropColumn('permission');
        });
    }
};
