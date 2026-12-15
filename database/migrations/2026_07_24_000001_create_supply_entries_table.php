<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_id')->constrained('supplies')->restrictOnDelete();
            $table->foreignId('stock_movement_id')->unique()->constrained('stock_movements')->cascadeOnDelete();
            $table->string('supplier_name')->nullable()->index();
            $table->string('supplier_document', 30)->nullable();
            $table->string('invoice_number', 60)->nullable()->index();
            $table->string('invoice_series', 30)->nullable();
            $table->string('invoice_key', 44)->nullable()->index();
            $table->date('invoice_date')->nullable();
            $table->date('received_at');
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->decimal('total_cost', 15, 2)->nullable();
            $table->string('purchase_order', 60)->nullable();
            $table->string('batch_number', 60)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['supply_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supply_entries');
    }
};
