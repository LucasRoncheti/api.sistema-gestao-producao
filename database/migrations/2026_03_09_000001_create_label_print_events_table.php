<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('label_print_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('product_barcode');
            $table->foreignId('printed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('printed_at')->index();
            $table->timestamps();

            $table->index(['product_id', 'printed_at']);
            $table->index('product_barcode');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('label_print_events');
    }
};
