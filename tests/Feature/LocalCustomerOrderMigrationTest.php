<?php

namespace Tests\Feature;

use App\Models\Orders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LocalCustomerOrderMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_refurbishment_migration_preserves_completed_stock_outputs_and_blocks_loss_of_refurbishment_data(): void
    {
        $migration = require database_path('migrations/2026_10_13_150000_add_order_refurbishment.php');
        $migration->down();
        $order = Orders::query()->create(['order_id' => 'EST-000010', 'order_sequence' => '10', 'order_type' => 'stock', 'client_id' => 0, 'client_name' => 'Estoque', 'order_date' => now(), 'order_status' => 'done']);
        $itemId = DB::table('products')->insertGetId(['order_id' => $order->order_id, 'product_description' => 'Histórico', 'product_barcode' => 'migration-history', 'product_quantity' => 1, 'product_status' => 'done']);
        $migration->up();
        $this->assertNotNull(DB::table('products')->where('id', $itemId)->value('stock_output_recorded_at'));
        $this->assertDatabaseHas('local_order_sequences', ['name' => 'stock', 'value' => 0]);
        DB::table('products')->where('id', $itemId)->update(['is_refurbishment' => true]);
        try {
            $migration->down();
            $this->fail('Não deve apagar dados de reforma.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('reforma', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('products', 'refurbishment_supply_selections'));
        $this->assertDatabaseHas('local_order_sequences', ['name' => 'stock']);
    }

    public function test_empty_local_order_migration_can_be_reverted_and_applied_again(): void
    {
        $migration = require database_path('migrations/2026_10_13_120000_support_local_customer_orders.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('orders', 'order_source'));
        $this->assertFalse(Schema::hasTable('local_order_sequences'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('orders', 'order_source'));
        $this->assertSame(0, (int) DB::table('local_order_sequences')->value('value'));
    }
}
