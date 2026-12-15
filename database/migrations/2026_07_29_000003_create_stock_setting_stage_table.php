<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_setting_stage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_setting_id')->constrained('stock_settings')->cascadeOnDelete();
            $table->foreignId('stage_id')->constrained('stages')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['stock_setting_id', 'stage_id']);
        });

        DB::table('stock_settings')
            ->whereNotNull('responsible_stage_id')
            ->orderBy('id')
            ->each(function ($setting) {
                DB::table('stock_setting_stage')->insertOrIgnore([
                    'stock_setting_id' => $setting->id,
                    'stage_id' => $setting->responsible_stage_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_setting_stage');
    }
};
