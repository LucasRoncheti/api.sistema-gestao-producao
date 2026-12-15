<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_supply_compositions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('produtos_vhsys')->cascadeOnDelete();
            $table->foreignId('supply_id')->constrained('supplies')->restrictOnDelete();
            $table->decimal('quantity', 16, 4);
            $table->timestamps();
            $table->unique(['product_id', 'supply_id']);
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_supply_compositions');
    }
};
