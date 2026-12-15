<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();
        });

        Schema::create('supply_subcategories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('supply_categories')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();

            $table->unique(['category_id', 'name']);
        });

        Schema::create('supplies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained('supply_categories')->nullOnDelete();
            $table->foreignId('subcategory_id')->nullable()->constrained('supply_subcategories')->nullOnDelete();
            $table->string('name')->index();
            $table->text('description')->nullable();
            $table->string('unit_measure', 30);
            $table->text('thumbnail_path')->nullable();
            $table->decimal('current_stock', 15, 4)->default(0);
            $table->decimal('minimum_stock', 15, 4)->default(0);
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->string('item_type', 20)->index();
            $table->unsignedBigInteger('item_id')->index();
            $table->string('movement_type', 30)->index();
            $table->decimal('quantity', 15, 4);
            $table->decimal('previous_stock', 15, 4);
            $table->decimal('new_stock', 15, 4);
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('supplies');
        Schema::dropIfExists('supply_subcategories');
        Schema::dropIfExists('supply_categories');
    }
};
