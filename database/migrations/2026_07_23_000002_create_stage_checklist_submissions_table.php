<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stage_checklist_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stage_log_id')->unique()->constrained('stages_logs')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('stage_id')->constrained('stages')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('observations')->nullable();
            $table->timestamp('completed_at');
            $table->timestamps();

            $table->index(['product_id', 'stage_id']);
        });

        Schema::create('stage_checklist_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')
                ->constrained('stage_checklist_submissions')
                ->cascadeOnDelete();
            $table->foreignId('checklist_item_id')
                ->nullable()
                ->constrained('stage_checklist_items')
                ->nullOnDelete();
            $table->string('description_snapshot');
            $table->boolean('answer');
            $table->timestamps();

            $table->unique(['submission_id', 'checklist_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stage_checklist_responses');
        Schema::dropIfExists('stage_checklist_submissions');
    }
};
