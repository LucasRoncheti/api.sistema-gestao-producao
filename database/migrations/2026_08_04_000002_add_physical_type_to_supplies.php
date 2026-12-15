<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplies', function (Blueprint $table) {
            $table->string('physical_type', 30)->default('piece')->after('unit_measure');
            $table->string('physical_type_label', 80)->nullable()->after('physical_type');
        });
        DB::table('supplies')->where('unit_measure', 'M2')->update(['physical_type' => 'sheet']);
    }

    public function down(): void
    {
        Schema::table('supplies', fn (Blueprint $table) => $table->dropColumn(['physical_type', 'physical_type_label']));
    }
};
