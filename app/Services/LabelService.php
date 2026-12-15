<?php

namespace App\Services;

use App\Models\LabelPrintEvent;
use App\Models\Products;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LabelService
{
    public function listProductionLabels(): Collection
    {
        $eventsAggregate = LabelPrintEvent::query()
            ->selectRaw('product_id, COUNT(*) as print_count, MIN(printed_at) as first_printed_at, MAX(printed_at) as last_printed_at')
            ->groupBy('product_id');

        return Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->leftJoinSub($eventsAggregate, 'label_events', function ($join) {
                $join->on('label_events.product_id', '=', 'products.id');
            })
            ->where('orders.order_status', 'in_progress')
            ->whereNotNull('products.product_barcode')
            ->orderByDesc('orders.order_sequence')
            ->orderBy('products.id')
            ->get([
                'products.id as product_id',
                'orders.id as order_id',
                'orders.order_id as order_reference',
                'orders.order_sequence',
                'orders.client_name',
                'products.product_description',
                'products.product_barcode',
                'products.product_status',
                DB::raw('COALESCE(label_events.print_count, 0) as print_count'),
                'label_events.first_printed_at',
                'label_events.last_printed_at',
            ])
            ->map(function ($item) {
                return [
                    'product_id' => (int) $item->product_id,
                    'order_id' => (string) $item->order_id,
                    'order_reference' => (string) $item->order_reference,
                    'order_sequence' => is_numeric($item->order_sequence)
                        ? (int) $item->order_sequence
                        : (string) $item->order_sequence,
                    'client_name' => (string) $item->client_name,
                    'product_description' => (string) $item->product_description,
                    'product_barcode' => (string) $item->product_barcode,
                    'product_status' => (string) $item->product_status,
                    'print_count' => (int) $item->print_count,
                    'first_printed_at' => $item->first_printed_at,
                    'last_printed_at' => $item->last_printed_at,
                ];
            });
    }

    public function registerPrintEvents(array $items, ?int $printedByUserId): int
    {
        $productIds = collect($items)->pluck('product_id')->all();

        $products = Products::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'product_barcode'])
            ->keyBy('id');

        $now = now();
        $rows = [];

        foreach ($items as $item) {
            $product = $products->get((int) $item['product_id']);

            if (! $product) {
                continue;
            }

            $rows[] = [
                'product_id' => (int) $product->id,
                'product_barcode' => (string) $item['product_barcode'],
                'printed_by_user_id' => $printedByUserId,
                'printed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (empty($rows)) {
            return 0;
        }

        LabelPrintEvent::query()->insert($rows);

        return count($rows);
    }
}
