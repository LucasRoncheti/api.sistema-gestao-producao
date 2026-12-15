<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->unsignedBigInteger('original_external_item_id')->nullable());
    }

    public function down(): void
    {
        if (DB::table('products')->whereNotNull('original_external_item_id')->exists()) {
            throw new RuntimeException('Existem itens que ainda dependem dos IDs externos originais.');
        }

        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('original_external_item_id'));
    }
};
