<?php

namespace App\Services\Dashboard;

use App\Models\Products;
use App\Models\Stage_log;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductionOutputReportService
{
    public function build(int $days): array
    {
        $safeDays = in_array($days, [7, 15, 30, 90], true) ? $days : 30;
        $periodStart = Carbon::today()->subDays($safeDays - 1)->startOfDay();
        $periodEnd = Carbon::today()->endOfDay();

        $lastCompletions = Stage_log::query()
            ->select('product_id', DB::raw('MAX(stopped_at) as completed_at'))
            ->whereNotNull('stopped_at')
            ->groupBy('product_id');

        $completedProducts = Products::query()
            ->joinSub($lastCompletions, 'last_completions', function ($join) {
                $join->on('last_completions.product_id', '=', 'products.id');
            })
            ->where('products.product_status', 'done')
            // Supply manufacturing and converted catalog items belong to supplies,
            // including completions recorded before the catalog conversion.
            ->where(function ($query) {
                $query->whereNull('products.external_additional_info->output_supply_id')
                    ->orWhere('products.external_additional_info->output_supply_id', '<=', 0);
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('produtos_vhsys as supply_catalog')
                    ->where('supply_catalog.stock_type', 'supply')
                    ->where(function ($match) {
                        $match->whereColumn('supply_catalog.id_vhsys', 'products.external_product_id')
                            ->orWhereColumn('supply_catalog.id_vhsys', 'products.external_additional_info->stock_product_id');
                    });
            })
            ->whereBetween('last_completions.completed_at', [$periodStart, $periodEnd])
            ->where(function ($query) {
                $query->whereNull('products.is_removed')
                    ->orWhere('products.is_removed', false);
            })
            ->get([
                'products.id',
                'products.product_description',
                'products.product_quantity',
                'products.external_product_id',
                'last_completions.completed_at',
            ]);

        $items = $this->groupProducts($completedProducts);
        $daily = $this->buildDailySeries($completedProducts, $periodStart, $safeDays);

        return [
            'period' => [
                'days' => $safeDays,
                'from' => $periodStart->toDateString(),
                'to' => $periodEnd->toDateString(),
            ],
            'summary' => [
                'total_units' => round($items->sum('quantity'), 4),
                'product_types' => $items->count(),
                'completed_items' => $completedProducts->count(),
            ],
            'items' => $items->values()->all(),
            'daily' => $daily,
            'meta' => [
                'generated_at' => now()->toISOString(),
            ],
        ];
    }

    private function groupProducts(Collection $products): Collection
    {
        return $products
            ->groupBy(function ($product) {
                if ($product->external_product_id !== null) {
                    return 'external:'.$product->external_product_id;
                }

                return 'name:'.mb_strtolower(trim((string) $product->product_description));
            })
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'product_name' => trim((string) $first->product_description) ?: 'Produto sem descrição',
                    'external_product_id' => $first->external_product_id !== null
                        ? (int) $first->external_product_id
                        : null,
                    'quantity' => round($group->sum(fn ($product) => $this->quantity($product->product_quantity)), 4),
                    'completed_items' => $group->count(),
                ];
            })
            ->sortByDesc('quantity');
    }

    private function buildDailySeries(Collection $products, Carbon $periodStart, int $days): array
    {
        $quantitiesByDay = $products
            ->groupBy(fn ($product) => Carbon::parse($product->completed_at)->toDateString())
            ->map(fn (Collection $group) => round(
                $group->sum(fn ($product) => $this->quantity($product->product_quantity)),
                4
            ));

        return collect(range(0, $days - 1))
            ->map(function (int $offset) use ($periodStart, $quantitiesByDay) {
                $date = $periodStart->copy()->addDays($offset);

                return [
                    'date' => $date->toDateString(),
                    'label' => $date->format('d/m'),
                    'quantity' => (float) ($quantitiesByDay[$date->toDateString()] ?? 0),
                ];
            })
            ->all();
    }

    private function quantity(mixed $value): float
    {
        $quantity = is_numeric($value) ? (float) $value : 1;

        return $quantity > 0 ? $quantity : 1;
    }
}
