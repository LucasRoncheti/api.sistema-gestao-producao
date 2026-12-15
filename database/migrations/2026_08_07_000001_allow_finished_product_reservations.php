<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->dropForeign(['supply_id']);
            $table->foreignId('supply_id')->nullable()->change();
            $table->foreign('supply_id')->references('id')->on('supplies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->dropForeign(['supply_id']);
            $table->foreignId('supply_id')->nullable(false)->change();
            $table->foreign('supply_id')->references('id')->on('supplies')->restrictOnDelete();
        });
    }
};
