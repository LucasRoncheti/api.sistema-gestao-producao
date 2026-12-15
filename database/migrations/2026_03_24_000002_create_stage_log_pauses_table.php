<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stage_log_pauses')) {
            return;
        }

        Schema::create('stage_log_pauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stage_log_id')->constrained('stages_logs')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255);
            $table->timestamp('paused_at')->useCurrent();
            $table->timestamp('resumed_at')->nullable();
            $table->timestamps();

            $table->index(['stage_log_id', 'resumed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stage_log_pauses');
    }
};
