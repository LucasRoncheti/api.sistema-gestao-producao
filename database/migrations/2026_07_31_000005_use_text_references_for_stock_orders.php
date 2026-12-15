<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->string('order_id', 64)->nullable()->change();
        });
        Schema::table('products', function (Blueprint $table) {
            $table->string('order_id', 64)->change();
        });

        $usedReferences = DB::table('orders')->pluck('order_id')->map(fn ($id) => (string) $id)->flip();
        foreach (DB::table('orders')->where('order_type', 'stock')->orderBy('id')->get(['id', 'order_id', 'order_sequence']) as $order) {
            if (str_starts_with((string) $order->order_id, 'EST-')) {
                continue;
            }

            $sequence = max(1, (int) $order->order_sequence);
            do {
                $reference = 'EST-'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
                $sequence++;
            } while ($usedReferences->has($reference));

            DB::table('products')->where('order_id', $order->order_id)->update(['order_id' => $reference]);
            DB::table('orders')->where('id', $order->id)->update(['order_id' => $reference]);
            $usedReferences->put($reference, true);
        }

        Schema::table('products', function (Blueprint $table) {
            $table->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        $numericIds = DB::table('orders')->pluck('order_id')
            ->filter(fn ($id) => ctype_digit((string) $id))
            ->map(fn ($id) => (int) $id);
        $nextId = ($numericIds->max() ?? 0) + 1;

        foreach (DB::table('orders')->where('order_type', 'stock')->orderBy('id')->get(['id', 'order_id']) as $order) {
            if (ctype_digit((string) $order->order_id)) {
                continue;
            }
            DB::table('products')->where('order_id', $order->order_id)->update(['order_id' => (string) $nextId]);
            DB::table('orders')->where('id', $order->id)->update(['order_id' => (string) $nextId]);
            $nextId++;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->change();
        });
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->change();
            $table->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
        });
    }
};
