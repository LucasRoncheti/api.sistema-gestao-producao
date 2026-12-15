<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSupplyManufacturingRequest;
use App\Http\Requests\UpdateSupplyCompositionRequest;
use App\Models\StockReservation;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\SupplyComposition;
use App\Services\Stock\SupplyManufacturingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class SupplyManufacturingController extends Controller
{
    public function composition(Supply $supply): JsonResponse
    {
        $items = $supply->manufacturingComponents()
            ->with(['componentSupply.category', 'componentSupply.subcategory', 'componentSupply.variations', 'componentSupplyVariation'])
            ->orderBy('id')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $items->map(fn (SupplyComposition $item) => $this->formatComposition($item)),
        ]);
    }

    public function updateComposition(
        UpdateSupplyCompositionRequest $request,
        Supply $supply,
        SupplyManufacturingService $service
    ): JsonResponse {
        $this->authorizeManagement($request);
        $items = $service->updateComposition($supply, $request->validated('items'), $request->user());

        return response()->json([
            'status' => 'success',
            'message' => 'Composição de fabricação salva com sucesso.',
            'data' => $items->map(fn (SupplyComposition $item) => $this->formatComposition($item)),
        ]);
    }

    public function manufacture(
        StoreSupplyManufacturingRequest $request,
        Supply $supply,
        SupplyManufacturingService $service
    ): JsonResponse {
        $this->authorizeManagement($request);
        $result = $service->manufacture(
            $supply,
            (float) $request->validated('quantity'),
            $request->validated('notes'),
            $request->user()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Fabricação registrada e estoque movimentado com sucesso.',
            'data' => [
                ...$result,
                'supply' => $this->formatSupply($result['supply']),
            ],
        ], 201);
    }

    private function authorizeManagement($request): void
    {
        abort_unless(
            StockSetting::current()->userCanManage($request->user()),
            403,
            'Você pode consultar o estoque, mas não possui permissão para alterá-lo.'
        );
    }

    private function formatComposition(SupplyComposition $item): array
    {
        return [
            'id' => $item->id,
            'output_supply_id' => $item->output_supply_id,
            'component_supply_id' => $item->component_supply_id,
            'component_supply_variation_id' => $item->component_supply_variation_id,
            'quantity_per_unit' => $item->quantity_per_unit,
            'component_supply' => $this->formatSupply($item->componentSupply),
            'component_supply_variation' => $item->componentSupplyVariation,
        ];
    }

    private function formatSupply(Supply $supply): array
    {
        $reservedStock = (float) StockReservation::query()
            ->where('supply_id', $supply->id)
            ->where('status', 'active')
            ->sum('quantity');

        return [
            ...$supply->toArray(),
            'thumbnail_url' => $supply->thumbnail_path
                ? Storage::disk('public')->url($supply->thumbnail_path)
                : null,
            'reserved_stock' => $reservedStock,
            'available_stock' => (float) $supply->current_stock - $reservedStock,
        ];
    }
}
