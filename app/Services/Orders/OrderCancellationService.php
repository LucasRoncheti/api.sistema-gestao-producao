<?php

namespace App\Services\Orders;

use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\Products;
use App\Models\Stage_log;
use App\Models\StageLogPause;
use App\Models\User;
use App\Services\Stock\ProductionStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderCancellationService
{
    public const CANCELLED_STATUS = 'cancelled';

    public const OPERATOR_VISIBILITY_DAYS = 3;

    public const PRODUCTION_BLOCK_MESSAGE = 'Pedido cancelado. Nenhuma acao de producao pode ser executada.';

    public function cancel(Orders $order, ?User $user = null, ?string $reason = null): Orders
    {
        return DB::transaction(function () use ($order, $user, $reason) {
            $lockedOrder = Orders::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $cancelledAt = $lockedOrder->cancelled_at ?? now();

            $payload = [
                'order_status' => self::CANCELLED_STATUS,
            ];

            if (Schema::hasColumn('orders', 'cancelled_at')) {
                $payload['cancelled_at'] = $cancelledAt;
            }

            if (Schema::hasColumn('orders', 'cancelled_by')) {
                $payload['cancelled_by'] = $user?->id;
            }

            if (Schema::hasColumn('orders', 'cancellation_reason')) {
                $payload['cancellation_reason'] = $reason;
            }

            $lockedOrder->update($payload);

            $productQuery = Products::query()
                ->where('order_id', $lockedOrder->order_id)
                ->where('product_status', '!=', 'done');

            if (Schema::hasColumn('products', 'admin_paused')) {
                $productQuery->update([
                    'product_status' => self::CANCELLED_STATUS,
                    'admin_paused' => true,
                    'admin_pause_reason' => 'Pedido cancelado pelo admin.',
                    'admin_paused_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $productQuery->update([
                    'product_status' => self::CANCELLED_STATUS,
                    'updated_at' => now(),
                ]);
            }

            if (Schema::hasTable('production_item_queues')) {
                ProductionItemQueue::query()
                    ->whereIn('product_id', Products::query()
                        ->where('order_id', $lockedOrder->order_id)
                        ->select('id'))
                    ->whereNotIn('status', ['done', 'skipped'])
                    ->update([
                        'status' => 'skipped',
                        'finished_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            $openStageLogIds = Stage_log::query()
                ->whereIn('product_id', Products::query()
                    ->where('order_id', $lockedOrder->order_id)
                    ->select('id'))
                ->whereNull('stopped_at')
                ->pluck('id');

            if ($openStageLogIds->isNotEmpty()) {
                StageLogPause::query()
                    ->whereIn('stage_log_id', $openStageLogIds->all())
                    ->whereNull('resumed_at')
                    ->update([
                        'resumed_at' => now(),
                        'updated_at' => now(),
                    ]);

                Stage_log::query()
                    ->whereIn('id', $openStageLogIds->all())
                    ->update([
                        'stopped_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            app(ProductionStockService::class)->releaseOrder($lockedOrder);

            return $lockedOrder->fresh('products');
        });
    }

    public function isCancelled(Orders|Products|null $subject): bool
    {
        if (! $subject) {
            return false;
        }

        if ($subject instanceof Orders) {
            return (string) $subject->order_status === self::CANCELLED_STATUS
                || ! is_null($subject->cancelled_at ?? null);
        }

        if ((string) $subject->product_status === self::CANCELLED_STATUS) {
            return true;
        }

        $order = $subject->relationLoaded('order')
            ? $subject->order
            : $subject->order()->first(['id', 'order_id', 'order_status', 'cancelled_at']);

        return $this->isCancelled($order);
    }

    public function visibleForOperatorQuery($query)
    {
        if (! Schema::hasColumn('orders', 'cancelled_at')) {
            return $query->where('orders.order_status', 'in_progress');
        }

        return $query->where(function ($visibilityQuery) {
            $visibilityQuery
                ->where('orders.order_status', 'in_progress')
                ->orWhere(function ($cancelledQuery) {
                    $cancelledQuery
                        ->where('orders.order_status', self::CANCELLED_STATUS)
                        ->where('orders.cancelled_at', '>=', now()->subDays(self::OPERATOR_VISIBILITY_DAYS));
                });
        });
    }

    public function productionBlockedResponse(): JsonResponse
    {
        return response()->json([
            'message' => self::PRODUCTION_BLOCK_MESSAGE,
        ], 409);
    }
}
