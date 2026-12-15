<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplies', function (Blueprint $table) {
            $table->decimal('stock_unit_quantity', 16, 4)->default(0)->after('current_stock');
            $table->decimal('sheet_height_cm', 10, 2)->nullable()->after('unit_measure');
            $table->decimal('sheet_width_cm', 10, 2)->nullable()->after('sheet_height_cm');
        });
        Schema::table('product_supply_compositions', function (Blueprint $table) {
            $table->decimal('piece_quantity', 16, 4)->default(1)->after('quantity');
            $table->decimal('height_cm', 10, 2)->nullable()->after('piece_quantity');
            $table->decimal('width_cm', 10, 2)->nullable()->after('height_cm');
        });
    }

    public function down(): void
    {
        Schema::table('product_supply_compositions', fn (Blueprint $table) => $table->dropColumn(['piece_quantity', 'height_cm', 'width_cm']));
        Schema::table('supplies', fn (Blueprint $table) => $table->dropColumn(['stock_unit_quantity', 'sheet_height_cm', 'sheet_width_cm']));
    }
};
