<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stages')) {
            return;
        }

        Schema::create('stages', function (Blueprint $table) {
            $table->id();
            $table->boolean('active')->default(true);
            $table->string('stage_key')->unique();   // ex: "draft", "cut", etc
            $table->string('stage_name');            // ex: "Corte"
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stages');
    }
};
