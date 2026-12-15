<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrdersIndexPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_are_loaded_in_batches_instead_of_queries_per_order(): void
    {
        foreach (range(1, 12) as $sequence) {
            $order = Orders::query()->create([
                'order_id' => "PERF-{$sequence}",
                'order_sequence' => (string) $sequence,
                'client_id' => $sequence,
                'client_name' => "Cliente {$sequence}",
                'order_date' => now(),
                'order_status' => 'pending',
            ]);

            Products::query()->create([
                'order_id' => $order->order_id,
                'product_description' => "Produto {$sequence}",
                'product_status' => 'pending',
                'external_item_id' => 10000 + $sequence,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson('/api/v1/orders');
        $queryCount = count(DB::getQueryLog());

        DB::disableQueryLog();

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(12, 'data')
            ->assertJsonCount(1, 'data.0.products');

        $this->assertLessThanOrEqual(
            10,
            $queryCount,
            "A listagem executou {$queryCount} consultas; o total não deve crescer por pedido."
        );
    }
}
