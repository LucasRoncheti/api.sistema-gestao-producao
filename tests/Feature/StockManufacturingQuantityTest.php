<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockManufacturingQuantityTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_cards_receive_only_quantities_currently_in_manufacturing(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));

        $supply = Supply::query()->create([
            'name' => 'Tampo fabricado',
            'unit_measure' => 'UN',
            'current_stock' => 2,
            'minimum_stock' => 0,
            'status' => 'active',
        ]);
        $catalogProduct = ProdutoVhsys::query()->create([
            'id_vhsys' => 7001,
            'nome' => 'Cadeira fabricada',
            'unidade' => 'UN',
            'estoque_informado' => 5,
            'ativo' => true,
            'dados_json' => [],
            'stock_type' => 'product',
        ]);

        $this->createStockOrder('EST-ATIVO', 'in_progress');
        Products::query()->create([
            'order_id' => 'EST-ATIVO',
            'product_description' => $supply->name,
            'product_quantity' => 3,
            'product_status' => 'in_progress',
            'external_item_id' => 7101,
            'external_additional_info' => [
                'stock_order' => true,
                'output_supply_id' => $supply->id,
            ],
        ]);
        Products::query()->create([
            'order_id' => 'EST-ATIVO',
            'product_description' => $catalogProduct->nome,
            'product_quantity' => 4.5,
            'product_status' => 'in_progress',
            'external_item_id' => 7102,
            'external_product_id' => $catalogProduct->id_vhsys,
            'external_additional_info' => [
                'stock_order' => true,
                'stock_product_id' => $catalogProduct->id_vhsys,
            ],
        ]);

        $this->createStockOrder('EST-PENDENTE', 'pending');
        Products::query()->create([
            'order_id' => 'EST-PENDENTE',
            'product_description' => $supply->name,
            'product_quantity' => 20,
            'product_status' => 'pending',
            'external_item_id' => 7103,
            'external_additional_info' => [
                'stock_order' => true,
                'output_supply_id' => $supply->id,
            ],
        ]);

        $this->getJson('/api/v1/stock/supplies')
            ->assertOk()
            ->assertJsonPath('data.0.id', $supply->id)
            ->assertJsonPath('data.0.manufacturing_quantity', 3);

        $this->getJson('/api/v1/produtos-vhsys')
            ->assertOk()
            ->assertJsonPath('data.0.id', $catalogProduct->id)
            ->assertJsonPath('data.0.manufacturing_quantity', 4.5);
    }

    private function createStockOrder(string $orderId, string $status): void
    {
        Orders::query()->create([
            'order_id' => $orderId,
            'order_type' => 'stock',
            'order_sequence' => $orderId,
            'client_id' => 0,
            'client_name' => 'Estoque',
            'order_date' => now(),
            'order_status' => $status,
        ]);
    }
}
