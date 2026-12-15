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
            $table->string('order_source', 20)->default('vhsys');
            $table->uuid('local_request_key')->nullable()->unique();
        });
        Schema::table('products', fn (Blueprint $table) => $table->unsignedBigInteger('external_item_id')->nullable()->change());
        Schema::create('local_order_sequences', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->unsignedBigInteger('value')->default(0);
        });
        DB::table('local_order_sequences')->insert(['name' => 'customer', 'value' => 0]);
    }

    public function down(): void
    {
        if (DB::table('orders')->where('order_source', 'local')->exists() || DB::table('products')->whereNull('external_item_id')->exists()) {
            throw new RuntimeException('O rollback não pode remover o suporte a pedidos locais enquanto esses registros existirem. Preserve ou exporte os pedidos antes de reverter.');
        }
        Schema::dropIfExists('local_order_sequences');
        Schema::table('products', fn (Blueprint $table) => $table->unsignedBigInteger('external_item_id')->nullable(false)->change());
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['local_request_key']);
            $table->dropColumn(['order_source', 'local_request_key']);
        });
    }
};
