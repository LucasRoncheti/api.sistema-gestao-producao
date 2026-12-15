
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('stage_queues')) {
            return;
        }

        Schema::create('stage_queues', function (Blueprint $table) {
            $table->id();
            $table->string('queue_name');
            $table->string('queue_notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stage_queues');
    }
};
