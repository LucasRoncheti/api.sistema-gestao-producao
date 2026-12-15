<?php

namespace App\Services\Production;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductionOrderAlertService
{
    public function __construct(private readonly ProductionAlertReceiptService $receipts) {}

    public function pending(object $user): Collection
    {
        $this->registerNewOrders();

        $query = DB::table('production_order_alerts as alerts')
            ->join('orders', 'orders.order_id', '=', 'alerts.order_id')
            ->where('orders.order_status', 'in_progress');

        return $this->receipts->applyVisibility($query, ProductionAlertReceiptService::ORDER, 'alerts', $user)
            ->orderBy('alerts.detected_at')
            ->get([
                'alerts.id',
                'alerts.order_id',
                'orders.order_sequence',
                'orders.client_name',
                'alerts.detected_at',
            ])->map(fn ($alert) => [
                'id' => (int) $alert->id,
                'order_id' => (string) $alert->order_id,
                'order_number' => '#'.ltrim((string) ($alert->order_sequence ?: $alert->order_id), '#'),
                'client_name' => (string) $alert->client_name,
                'detected_at' => $alert->detected_at,
            ])->values();
    }

    public function acknowledge(array $alertIds, int $userId): int
    {
        return $this->receipts->acknowledge(
            ProductionAlertReceiptService::ORDER,
            'production_order_alerts',
            $alertIds,
            $userId,
        );
    }

    private function registerNewOrders(): void
    {
        $now = now();
        $rows = DB::table('orders')
            ->where('order_status', 'in_progress')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('production_order_alerts')
                    ->whereColumn('production_order_alerts.order_id', 'orders.order_id');
            })
            ->pluck('order_id')
            ->map(fn ($orderId) => [
                'order_id' => $orderId,
                'detected_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

        if ($rows !== []) {
            DB::table('production_order_alerts')->insertOrIgnore($rows);
        }
    }
}
