<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operator_general_pauses')) {
            Schema::create('operator_general_pauses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('pause_type', 40);
                $table->string('reason', 255);
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'ended_at']);
            });
        }

        if (! Schema::hasColumn('stage_log_pauses', 'operator_general_pause_id')) {
            Schema::table('stage_log_pauses', function (Blueprint $table) {
                $table->foreignId('operator_general_pause_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('operator_general_pauses')
                    ->nullOnDelete();
                $table->string('pause_scope', 30)->default('product')->after('operator_general_pause_id');
                $table->string('pause_type', 40)->nullable()->after('pause_scope');
                $table->index(['operator_general_pause_id', 'resumed_at']);
            });
        }

        if (! Schema::hasTable('product_stage_returns')) {
            Schema::create('product_stage_returns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('from_stage_id')->constrained('stages')->cascadeOnDelete();
                $table->foreignId('to_stage_id')->constrained('stages')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('reason', 255);
                $table->timestamp('returned_at')->useCurrent();
                $table->timestamps();

                $table->index(['product_id', 'returned_at']);
                $table->index(['user_id', 'returned_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_stage_returns');

        if (Schema::hasColumn('stage_log_pauses', 'operator_general_pause_id')) {
            Schema::table('stage_log_pauses', function (Blueprint $table) {
                $table->dropIndex(['operator_general_pause_id', 'resumed_at']);
                $table->dropConstrainedForeignId('operator_general_pause_id');
                $table->dropColumn(['pause_scope', 'pause_type']);
            });
        }

        Schema::dropIfExists('operator_general_pauses');
    }
};
