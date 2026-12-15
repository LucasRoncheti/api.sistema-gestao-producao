<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            return;
        }

        Schema::create('products', function (Blueprint $table) {
            $table->id();

            // mesmo tipo do orders.order_id (string)
            $table->string('order_id'); // se quiser, defina o mesmo tamanho: ->string('order_id', 255)

            $table->string('product_description');
            $table->string('product_notes')->nullable();

            $table->enum('product_status', ['pending', 'in_progress', 'done'])->default('pending');

            // estágios (padrão Laravel)
            $table->foreignId('current_stage_id')->nullable()->constrained('stages')->nullOnDelete();
            $table->foreignId('stage_queue_id')->nullable()->constrained('stage_queues')->nullOnDelete();

            $table->bigInteger('product_barcode')->unique();

            $table->unsignedBigInteger('external_item_id')->unique();
            $table->unsignedBigInteger('external_product_id')->nullable();

            $table->timestamps();

            // FK para orders.order_id (string)
            $table->foreign('order_id')
                ->references('order_id')
                ->on('orders')
                ->cascadeOnDelete();
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
