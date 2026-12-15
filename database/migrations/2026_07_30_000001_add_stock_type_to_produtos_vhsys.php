<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produtos_vhsys', fn (Blueprint $table) => $table->string('stock_type', 20)->default('product')->index());
    }

    public function down(): void
    {
        Schema::table('produtos_vhsys', fn (Blueprint $table) => $table->dropColumn('stock_type'));
    }
};
