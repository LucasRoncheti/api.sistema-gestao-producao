<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('external_status')->nullable()->after('order_status');
            $table->string('client_address')->nullable()->after('client_name');
            $table->string('client_city')->nullable()->after('client_address');
            $table->string('client_state', 10)->nullable()->after('client_city');
            $table->string('invoice_number')->nullable()->after('vhsys_order_notes');
            $table->string('carrier_name')->nullable()->after('invoice_number');
            $table->decimal('order_total', 14, 2)->nullable()->after('carrier_name');
            $table->json('external_payload')->nullable()->after('order_total');
            $table->timestamp('external_synced_at')->nullable()->after('external_payload');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_removed')->default(false)->after('product_status');
            $table->timestamp('removed_at')->nullable()->after('is_removed');
            $table->json('external_additional_info')->nullable()->after('external_product_id');
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn([
            'is_removed', 'removed_at', 'external_additional_info',
        ]));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn([
            'external_status', 'client_address', 'client_city', 'client_state', 'invoice_number',
            'carrier_name', 'order_total', 'external_payload', 'external_synced_at',
        ]));
    }
};
