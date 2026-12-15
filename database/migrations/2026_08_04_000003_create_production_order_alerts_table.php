<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index('order_status', 'orders_order_status_index');
        });

        Schema::create('production_order_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('order_id');
            $table->timestamp('detected_at');
            $table->timestamp('acknowledged_at')->nullable()->index();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('order_id');
            $table->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
        });

        $now = now();
        $existingOrders = DB::table('orders')
            ->where('order_status', 'in_progress')
            ->pluck('order_id')
            ->map(fn ($orderId) => [
                'order_id' => $orderId,
                'detected_at' => $now,
                'acknowledged_at' => $now,
                'acknowledged_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

        if ($existingOrders !== []) {
            DB::table('production_order_alerts')->insert($existingOrders);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_order_alerts');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_order_status_index');
        });
    }
};
