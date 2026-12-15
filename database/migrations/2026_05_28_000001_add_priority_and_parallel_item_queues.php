<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'production_priority')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->unsignedTinyInteger('production_priority')->nullable()->after('order_status');
                $table->index('production_priority');
            });
        }

        if (! Schema::hasTable('production_item_queues')) {
            Schema::create('production_item_queues', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('stage_queue_id')->constrained('stage_queues')->cascadeOnDelete();
                $table->foreignId('current_stage_id')->nullable()->constrained('stages')->nullOnDelete();
                $table->unsignedInteger('position')->default(1);
                $table->enum('status', ['pending', 'in_progress', 'done', 'skipped'])->default('pending');
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->unique(['product_id', 'stage_queue_id']);
                $table->unique(['product_id', 'position']);
                $table->index(['stage_queue_id', 'current_stage_id', 'status'], 'piq_queue_stage_status_idx');
                $table->index(['product_id', 'status']);
            });
        }

        if (Schema::hasTable('stages_logs') && ! Schema::hasColumn('stages_logs', 'production_item_queue_id')) {
            Schema::table('stages_logs', function (Blueprint $table) {
                $table->foreignId('production_item_queue_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('production_item_queues')
                    ->nullOnDelete();
                $table->index(['production_item_queue_id', 'stage_id'], 'stage_logs_piq_stage_idx');
            });
        }

        if (Schema::hasTable('production_item_queues')) {
            DB::table('products')
                ->whereNotNull('stage_queue_id')
                ->orderBy('id')
                ->get(['id', 'stage_queue_id', 'current_stage_id', 'product_status', 'created_at', 'updated_at'])
                ->each(function ($product) {
                    $exists = DB::table('production_item_queues')
                        ->where('product_id', $product->id)
                        ->where('stage_queue_id', $product->stage_queue_id)
                        ->exists();

                    if ($exists) {
                        return;
                    }

                    $status = in_array($product->product_status, ['pending', 'in_progress', 'done'], true)
                        ? $product->product_status
                        : 'pending';

                    DB::table('production_item_queues')->insert([
                        'product_id' => $product->id,
                        'stage_queue_id' => $product->stage_queue_id,
                        'current_stage_id' => $product->current_stage_id,
                        'position' => 1,
                        'status' => $status,
                        'started_at' => $status === 'in_progress' ? now() : null,
                        'finished_at' => $status === 'done' ? ($product->updated_at ?? now()) : null,
                        'created_at' => $product->created_at ?? now(),
                        'updated_at' => $product->updated_at ?? now(),
                    ]);
                });

            if (Schema::hasTable('stages_logs') && Schema::hasColumn('stages_logs', 'production_item_queue_id')) {
                DB::table('stages_logs')
                    ->whereNull('production_item_queue_id')
                    ->orderBy('id')
                    ->get(['id', 'product_id'])
                    ->each(function ($stageLog) {
                        $queueId = DB::table('production_item_queues')
                            ->where('product_id', $stageLog->product_id)
                            ->orderBy('position')
                            ->value('id');

                        if ($queueId) {
                            DB::table('stages_logs')
                                ->where('id', $stageLog->id)
                                ->update(['production_item_queue_id' => $queueId]);
                        }
                    });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stages_logs') && Schema::hasColumn('stages_logs', 'production_item_queue_id')) {
            Schema::table('stages_logs', function (Blueprint $table) {
                $table->dropForeign(['production_item_queue_id']);
                $table->dropIndex('stage_logs_piq_stage_idx');
                $table->dropColumn('production_item_queue_id');
            });
        }

        Schema::dropIfExists('production_item_queues');

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'production_priority')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex(['production_priority']);
                $table->dropColumn('production_priority');
            });
        }
    }
};
