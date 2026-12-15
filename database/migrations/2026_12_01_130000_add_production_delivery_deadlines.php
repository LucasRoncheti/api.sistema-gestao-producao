<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->date('expected_delivery_date')->nullable());

        Schema::create('production_deadline_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->smallInteger('warning_starts_day')->default(-1);
            $table->smallInteger('late_starts_day')->default(0);
        });

        DB::table('production_deadline_settings')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('production_deadline_settings');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('expected_delivery_date'));
    }
};
