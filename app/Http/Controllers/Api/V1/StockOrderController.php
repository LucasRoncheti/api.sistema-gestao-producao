<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Orders;
use App\Models\Products;
use App\Models\ProductionItemQueue;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\StockReservation;
use App\Models\Supply;
use App\Models\ProdutoVhsys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockOrderController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->role === 'admin' || $request->user()?->role === 'operator', 403);
        return response()->json(['status' => 'success', 'data' => Orders::query()->where('order_type', 'stock')->with('products.stageQueue')->latest('id')->get()]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()?->role === 'admin' || $request->user()?->role === 'operator', 403);
        $data = $request->validate(['output_supply_id' => ['required', 'integer', 'exists:supplies,id'], 'output_supply_variation_id' => ['nullable', 'integer', 'exists:supply_variations,id'], 'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'], 'stage_queue_id' => ['required', 'integer', 'exists:stage_queues,id'], 'notes' => ['nullable', 'string', 'max:2000'], 'immediate' => ['sometimes', 'boolean']]);
        $order = DB::transaction(function () use ($data, $request) {
            $output = Supply::query()->findOrFail($data['output_supply_id']);
            $outputVariation = isset($data['output_supply_variation_id']) ? $output->variations()->findOrFail($data['output_supply_variation_id']) : null;
            if (! $outputVariation) {
                abort_if($output->variations()->where('status', 'active')->count() > 1, 422, 'Selecione a variação do insumo que será fabricada.');
                $outputVariation = $output->variations()->where('is_default', true)->firstOrFail();
            }
            $components = $output->manufacturingComponents()
                ->where('output_supply_variation_id', $outputVariation->id)
                ->get();
            abort_if($output->status !== 'active' || $outputVariation->status !== 'active' || $components->isEmpty(), 422, 'Configure a composição da variação do insumo antes de criar o pedido.');
            $queue = StageQueue::query()->where('active', true)->findOrFail($data['stage_queue_id']);
            [$orderId, $sequence] = $this->nextStockOrderIdentity();
            $immediate = (bool) ($data['immediate'] ?? true);
            $order = Orders::query()->create(['order_id' => $orderId, 'order_type' => 'stock', 'order_sequence' => (string) $sequence, 'client_id' => 0, 'client_name' => 'Estoque', 'order_notes' => $data['notes'] ?? null, 'order_date' => now(), 'order_status' => $immediate ? 'in_progress' : 'pending']);
            $firstStage = StageQueueStage::query()->where('stage_queue_id', $queue->id)->where('active', true)->orderBy('stage_order')->first();
            // A coluna é unsigned; a origem do item é identificada em external_additional_info.
            $externalItemId = ((int) Products::query()->lockForUpdate()->max('external_item_id')) + 1;
            while (Products::query()->where('external_item_id', $externalItemId)->exists()) {
                $externalItemId++;
            }
            $product = Products::query()->create(['order_id' => $orderId, 'product_description' => "{$output->name} / {$outputVariation->name}", 'product_quantity' => $data['quantity'], 'product_status' => $immediate ? 'in_progress' : 'pending', 'stage_queue_id' => $queue->id, 'current_stage_id' => $firstStage?->stage_id, 'external_item_id' => $externalItemId, 'external_additional_info' => ['stock_order' => true, 'output_supply_id' => $output->id, 'output_supply_variation_id' => $outputVariation->id]]);
            ProductionItemQueue::query()->create(['product_id' => $product->id, 'stage_queue_id' => $queue->id, 'current_stage_id' => $firstStage?->stage_id, 'position' => 1, 'status' => 'pending']);
            foreach ($components as $component) {
                StockReservation::query()->create(['production_product_id' => $product->id, 'catalog_product_id' => null, 'supply_id' => $component->component_supply_id, 'supply_variation_id' => $component->component_supply_variation_id, 'quantity' => (float) $component->quantity_per_unit * (float) $data['quantity'], 'status' => 'active', 'reserved_by' => $request->user()?->id, 'reserved_at' => now()]);
            }
            return $order->load('products.stageQueue');
        });
        return response()->json(['status' => 'success', 'message' => ($data['immediate'] ?? true) ? 'Pedido de estoque enviado para a fila.' : 'Pedido de estoque criado como pendente.', 'data' => $order], 201);
    }

    public function storeProduct(Request $request)
    {
        abort_unless(in_array($request->user()?->role, ['admin', 'operator'], true), 403);
        $data = $request->validate(['product_id' => ['required', 'integer', 'exists:produtos_vhsys,id_vhsys'], 'product_variation_id' => ['nullable', 'integer', 'exists:product_variations,id'], 'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'], 'stage_queue_id' => ['required', 'integer', 'exists:stage_queues,id'], 'notes' => ['nullable', 'string', 'max:2000'], 'immediate' => ['sometimes', 'boolean']]);
        return $this->createCatalogOrder($data, $request);
    }

    private function createCatalogOrder(array $data, Request $request)
    {
        return DB::transaction(function () use ($data, $request) {
            $catalog = ProdutoVhsys::query()->where('id_vhsys', $data['product_id'])->firstOrFail();
            $variation = isset($data['product_variation_id']) ? $catalog->variations()->findOrFail($data['product_variation_id']) : null;
            if (! $variation) {
                abort_if($catalog->variations()->where('status', 'active')->count() > 1, 422, 'Selecione a variação do produto.');
                $variation = $catalog->variations()->where('is_default', true)->firstOrFail();
            }
            $variation->load('compositions');
            abort_if($variation->compositions->isEmpty(), 422, 'Configure a composição de insumos desta variação antes de criar o pedido.');
            $queue = StageQueue::query()->where('active', true)->findOrFail($data['stage_queue_id']);
            $immediate = (bool) ($data['immediate'] ?? true);
            [$orderId, $sequence] = $this->nextStockOrderIdentity();
            $order = Orders::query()->create(['order_id' => $orderId, 'order_type' => 'stock', 'order_sequence' => (string) $sequence, 'client_id' => 0, 'client_name' => 'Estoque', 'order_notes' => $data['notes'] ?? null, 'order_date' => now(), 'order_status' => $immediate ? 'in_progress' : 'pending']);
            $firstStage = StageQueueStage::query()->where('stage_queue_id', $queue->id)->where('active', true)->orderBy('stage_order')->first();
            $externalItemId = ((int) Products::query()->lockForUpdate()->max('external_item_id')) + 1;
            $item = Products::query()->create(['order_id' => $orderId, 'product_description' => "{$catalog->nome} / {$variation->name}", 'product_quantity' => $data['quantity'], 'product_status' => $immediate ? 'in_progress' : 'pending', 'stage_queue_id' => $queue->id, 'current_stage_id' => $firstStage?->stage_id, 'external_item_id' => $externalItemId, 'external_product_id' => $catalog->id_vhsys, 'external_additional_info' => ['stock_order' => true, 'stock_product_id' => $catalog->id_vhsys, 'product_variation_id' => $variation->id]]);
            $allocation = $item->variationAllocations()->create(['product_variation_id' => $variation->id, 'quantity' => $data['quantity']]);
            ProductionItemQueue::query()->create(['product_id' => $item->id, 'stage_queue_id' => $queue->id, 'current_stage_id' => $firstStage?->stage_id, 'position' => 1, 'status' => 'pending']);
            foreach ($variation->compositions as $component) StockReservation::query()->create(['production_product_id' => $item->id, 'production_product_variation_id' => $allocation->id, 'catalog_product_id' => $catalog->id, 'product_variation_id' => $variation->id, 'supply_id' => $component->supply_id, 'supply_variation_id' => $component->supply_variation_id, 'quantity' => (float) $component->quantity * (float) $data['quantity'], 'status' => 'active', 'reserved_by' => $request->user()?->id, 'reserved_at' => now()]);
            return response()->json(['status' => 'success', 'message' => 'Pedido de produto para estoque criado.', 'data' => $order->load('products.stageQueue')], 201);
        });
    }

    private function nextStockOrderIdentity(): array
    {
        Orders::query()->orderByDesc('id')->lockForUpdate()->first(['id']);
        $sequence = ((int) Orders::query()
            ->where('order_type', 'stock')
            ->pluck('order_sequence')
            ->map(fn ($value) => (int) $value)
            ->max()) + 1;

        return ['EST-'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT), $sequence];
    }
}
