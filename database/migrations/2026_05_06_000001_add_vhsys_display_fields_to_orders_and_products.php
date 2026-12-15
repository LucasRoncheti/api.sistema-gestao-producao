<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'vhsys_order_notes')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->text('vhsys_order_notes')->nullable()->after('order_notes');
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'product_quantity')) {
                    $table->decimal('product_quantity', 12, 4)->nullable()->after('product_description');
                }

                if (! Schema::hasColumn('products', 'product_image_url')) {
                    $table->text('product_image_url')->nullable()->after('product_quantity');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (Schema::hasColumn('products', 'product_image_url')) {
                    $table->dropColumn('product_image_url');
                }

                if (Schema::hasColumn('products', 'product_quantity')) {
                    $table->dropColumn('product_quantity');
                }
            });
        }

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'vhsys_order_notes')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('vhsys_order_notes');
            });
        }
    }
};
