<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_stages')) {
            return;
        }

        Schema::create('user_stages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->foreignId('stage_id')
                ->constrained('stages')
                ->cascadeOnDelete();

            $table->timestamps();

            // um usuário não pode ter o mesmo stage repetido
            $table->unique(['user_id', 'stage_id']);

            $table->index(['user_id']);
            $table->index(['stage_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_stages');
    }
};
