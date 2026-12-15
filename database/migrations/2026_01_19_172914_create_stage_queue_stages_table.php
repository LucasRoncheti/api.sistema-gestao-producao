<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('stage_queue_stages')) {
            return;
        }

        Schema::create('stage_queue_stages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('stage_queue_id')
                ->constrained('stage_queues')
                ->cascadeOnDelete();

            $table->foreignId('stage_id')
                ->constrained('stages')
                ->cascadeOnDelete();

            $table->unsignedInteger('stage_order');

            $table->timestamps();

            // evita repetir o mesmo stage dentro da mesma fila
            $table->unique(['stage_queue_id', 'stage_id']);

            // evita repetir ordem dentro da mesma fila (1,2,3..)
            $table->unique(['stage_queue_id', 'stage_order']);

            $table->index(['stage_queue_id', 'stage_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stage_queue_stages');
    }
};
