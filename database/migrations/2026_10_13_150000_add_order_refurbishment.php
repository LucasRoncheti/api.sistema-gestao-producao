<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->string('order_purpose', 20)->default('production'));
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_refurbishment')->default(false);
            $table->json('refurbishment_supply_selections')->nullable();
            $table->timestamp('stock_output_recorded_at')->nullable();
        });
        DB::table('products')->where('product_status', 'done')->whereIn('order_id', DB::table('orders')->where('order_type', 'stock')->select('order_id'))->update(['stock_output_recorded_at' => now()]);
        DB::table('local_order_sequences')->insert(['name' => 'stock', 'value' => 0]);
    }

    public function down(): void
    {
        if (DB::table('products')->where('is_refurbishment', true)->exists()) {
            throw new RuntimeException('Preserve os pedidos de reforma antes de reverter esta migration.');
        }
        DB::table('local_order_sequences')->where('name', 'stock')->delete();
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['is_refurbishment', 'refurbishment_supply_selections', 'stock_output_recorded_at']));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('order_purpose'));
    }
};
