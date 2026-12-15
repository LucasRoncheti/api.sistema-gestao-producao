<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supply_compositions', function (Blueprint $table) {
            $table->json('pieces')->nullable()->after('quantity_per_unit');
        });
    }

    public function down(): void
    {
        Schema::table('supply_compositions', function (Blueprint $table) {
            $table->dropColumn('pieces');
        });
    }
};
