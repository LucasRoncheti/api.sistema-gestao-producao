<?php

namespace App\Services\Orders;

use App\Models\Logs;
use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\Products;
use App\Models\ProdutoVhsys;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use App\Services\Stock\RefurbishmentService;
use App\Services\Vhsys\VhsysClient;
use Illuminate\Support\Facades\DB;

class LocalCustomerOrderService
{
    public function create(array $data, User $user): Orders
    {
        $existing = Orders::query()->where('local_request_key', $data['request_key'])->first();
        if ($existing) {
            return $existing;
        }
        $stock = ($data['order_kind'] ?? 'production') === 'stock';
        $client = $stock ? ['id' => 0, 'name' => 'Estoque', 'address' => '', 'city' => '', 'state' => ''] : app(VhsysClient::class)->consultarCliente($data['client_id']);

        return DB::transaction(function () use ($data, $user, $client, $stock) {
            $counter = DB::table('local_order_sequences')->where('name', $stock ? 'stock' : 'customer')->lockForUpdate()->first();
            $existing = Orders::query()->where('local_request_key', $data['request_key'])->first();
            if ($existing) {
                return $existing;
            }
            [$reference, $sequence] = app(LocalOrderIdentityService::class)->next($stock ? 'stock' : 'customer');
            $order = Orders::query()->create([
                'order_id' => $reference, 'order_sequence' => (string) $sequence,
                'order_type' => $stock ? 'stock' : 'customer', 'order_purpose' => $data['order_kind'] ?? 'production', 'order_source' => 'local', 'local_request_key' => $data['request_key'],
                'client_id' => $client['id'], 'client_name' => $client['name'],
                'client_address' => $client['address'], 'client_city' => $client['city'], 'client_state' => $client['state'],
                'order_date' => $data['order_date'], 'order_notes' => $data['order_notes'] ?? null,
                'carrier_name' => $data['carrier_name'] ?? null, 'order_total' => $data['order_total'] ?? null,
                'production_priority' => $data['production_priority'] ?? null, 'order_status' => 'pending',
            ]);
            $order->forceFill(['created_at' => now(), 'updated_at' => now()])->save();
            foreach ($data['items'] as $row) {
                StageQueue::query()->where('active', true)->findOrFail($row['stage_queue_id']);
                $catalog = ProdutoVhsys::query()->where('ativo', true)->where('stock_type', 'product')->findOrFail($row['catalog_product_id']);
                $variation = $catalog->variations()->where('status', 'active')->find($row['product_variation_id']);
                abort_unless($variation, 422, 'Selecione uma variação ativa pertencente ao produto escolhido.');
                $firstStage = StageQueueStage::query()->where('stage_queue_id', $row['stage_queue_id'])->where('active', true)
                    ->whereHas('stage', fn ($query) => $query->where('active', true))->orderBy('stage_order')->first();
                abort_unless($firstStage, 422, 'A fila selecionada precisa possuir uma etapa ativa.');
                $item = Products::query()->create([
                    'order_id' => $reference, 'external_item_id' => null, 'external_product_id' => $catalog->id_vhsys,
                    'product_description' => $catalog->nome.' / '.$variation->name, 'product_quantity' => $row['quantity'],
                    'product_image_url' => $catalog->thumbnail_url, 'product_notes' => $row['notes'] ?? null,
                    'product_status' => 'pending', 'stage_queue_id' => $row['stage_queue_id'], 'current_stage_id' => $firstStage->stage_id,
                    'external_additional_info' => ['local_order' => true, 'catalog_product_id' => $catalog->id, 'product_variation_id' => $variation->id, ...($stock ? ['stock_order' => true, 'stock_product_id' => $catalog->id_vhsys] : [])],
                ]);
                $item->variationAllocations()->create(['product_variation_id' => $variation->id, 'quantity' => $row['quantity']]);
                $refurbishment = (bool) ($row['is_refurbishment'] ?? (($data['order_kind'] ?? '') === 'refurbishment'));
                app(RefurbishmentService::class)->configure($item, $refurbishment, $refurbishment && array_key_exists('refurbishment_supply_variation_ids', $row) ? [['product_variation_id' => $variation->id, 'supply_variation_ids' => $row['refurbishment_supply_variation_ids']]] : null);
                ProductionItemQueue::query()->create(['product_id' => $item->id, 'stage_queue_id' => $row['stage_queue_id'], 'current_stage_id' => $firstStage->stage_id, 'position' => 1, 'status' => 'pending']);
            }
            Logs::query()->create(['type' => 'create', 'user_id' => $user->id, 'user' => $user->name, 'message' => "Criou o pedido local {$reference} com ".count($data['items']).' item(ns).']);

            if ($stock && ($data['immediate'] ?? false)) {
                app(OrderProductionService::class)->start($order, request(), []);
            }

            return $order->fresh();
        }, 3);
    }
}
