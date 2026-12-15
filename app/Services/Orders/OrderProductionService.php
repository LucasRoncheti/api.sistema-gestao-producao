<?php

namespace App\Services\Orders;

use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\StageQueueStage;
use App\Services\Stock\ProductionStockService;
use App\Services\Stock\RefurbishmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderProductionService
{
    public function start(Orders $order, Request $request, array $payload = []): array
    {
        $productionStockService = app(ProductionStockService::class);
        $hasProductionItemQueues = Schema::hasTable('production_item_queues');

        return DB::transaction(function () use ($order, $request, $payload, $productionStockService, $hasProductionItemQueues) {
            if (! empty($payload['variation_allocations'])) {
                $productionStockService->assignOrderVariations($order, $payload['variation_allocations']);
            }
            app(RefurbishmentService::class)->configureOrder($order, $payload['refurbishment_items'] ?? []);
            $stockControl = $productionStockService->reserveOrder($order, $request->user(), $payload['finished_stock_products'] ?? []);
            $pendingProducts = Products::query()
                ->where('order_id', $order->order_id)
                ->where('product_status', 'pending')
                ->get();

            if ($hasProductionItemQueues) {
                $productIdsWithQueues = ProductionItemQueue::query()
                    ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                    ->pluck('product_id')
                    ->map(fn ($id) => (int) $id)
                    ->flip();
                $fallbackQueueIds = $pendingProducts
                    ->filter(fn ($product) => $product->stage_queue_id && ! $productIdsWithQueues->has((int) $product->id))
                    ->pluck('stage_queue_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();
                $fallbackFirstStages = StageQueueStage::query()
                    ->where('active', true)
                    ->whereIn('stage_queue_id', $fallbackQueueIds->all())
                    ->orderBy('stage_order')
                    ->get()
                    ->groupBy('stage_queue_id')
                    ->map->first();
                $now = now();
                $newQueueRows = $pendingProducts
                    ->filter(fn ($product) => $product->stage_queue_id && ! $productIdsWithQueues->has((int) $product->id))
                    ->map(function ($product) use ($fallbackFirstStages, $now) {
                        $firstStage = $fallbackFirstStages->get((int) $product->stage_queue_id);

                        return [
                            'product_id' => (int) $product->id,
                            'stage_queue_id' => (int) $product->stage_queue_id,
                            'current_stage_id' => $product->current_stage_id ?: $firstStage?->stage_id,
                            'position' => 1,
                            'status' => 'pending',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    })
                    ->values()
                    ->all();

                if ($newQueueRows !== []) {
                    ProductionItemQueue::query()->insertOrIgnore($newQueueRows);
                }
            }

            $queueIds = $hasProductionItemQueues
                ? ProductionItemQueue::query()
                    ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                    ->where('status', 'pending')
                    ->pluck('stage_queue_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                : $pendingProducts
                    ->pluck('stage_queue_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

            $parallelStageIdsByQueue = QueueParallelStage::query()
                ->whereIn('stage_queue_id', $queueIds->all())
                ->where('active', true)
                ->get(['stage_queue_id', 'stage_id'])
                ->groupBy('stage_queue_id')
                ->map(function ($rows) {
                    return $rows->pluck('stage_id')
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->values();
                });

            $firstStageByQueue = StageQueueStage::query()
                ->where('active', true)
                ->whereIn('stage_queue_id', $queueIds->all())
                ->orderBy('stage_order')
                ->get()
                ->groupBy('stage_queue_id')
                ->map(function ($items, $queueId) use ($parallelStageIdsByQueue) {
                    $parallelIds = $parallelStageIdsByQueue->get((int) $queueId, collect());
                    $firstMainStage = $items->first(function ($row) use ($parallelIds) {
                        return ! $parallelIds->contains((int) $row->stage_id);
                    });

                    return $firstMainStage ?? $items->first();
                });

            $pendingQueueRowsByProductId = collect();
            if ($hasProductionItemQueues) {
                $pendingQueueRowsByProductId = ProductionItemQueue::query()
                    ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                    ->where('status', 'pending')
                    ->orderBy('position')
                    ->get()
                    ->groupBy('product_id');

                foreach ($firstStageByQueue as $queueId => $firstStage) {
                    ProductionItemQueue::query()
                        ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                        ->where('status', 'pending')
                        ->where('stage_queue_id', $queueId)
                        ->update([
                            'current_stage_id' => (int) $firstStage->stage_id,
                            'updated_at' => now(),
                        ]);
                }
            }

            foreach ($pendingProducts as $product) {
                if ($hasProductionItemQueues) {
                    $queueRows = $pendingQueueRowsByProductId->get((int) $product->id, collect());

                    $firstQueueRow = $queueRows->first();
                    if ($firstQueueRow) {
                        $firstQueueStage = $firstStageByQueue->get((int) $firstQueueRow->stage_queue_id);
                        if ($firstQueueStage) {
                            $product->update([
                                'stage_queue_id' => (int) $firstQueueRow->stage_queue_id,
                                'current_stage_id' => (int) $firstQueueStage->stage_id,
                            ]);
                        }
                    }

                    continue;
                }

                $firstQueueStage = $firstStageByQueue->get((int) $product->stage_queue_id);
                if (! $firstQueueStage) {
                    continue;
                }

                if ((int) $product->current_stage_id !== (int) $firstQueueStage->stage_id) {
                    $product->update([
                        'current_stage_id' => (int) $firstQueueStage->stage_id,
                    ]);
                }
            }

            $order->update([
                'order_status' => 'in_progress',
                ...array_intersect_key($payload, ['expected_delivery_date' => true]),
            ]);

            return $stockControl;
        });

    }
}
