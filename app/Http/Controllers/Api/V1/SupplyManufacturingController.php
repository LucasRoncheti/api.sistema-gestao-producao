<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSupplyManufacturingRequest;
use App\Http\Requests\UpdateSupplyCompositionRequest;
use App\Models\StockReservation;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\SupplyComposition;
use App\Models\SupplyVariation;
use App\Services\Stock\SupplyManufacturingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SupplyManufacturingController extends Controller
{
    public function composition(Request $request, Supply $supply): JsonResponse
    {
        $outputVariation = $this->resolveOutputVariation($supply, $request->integer('output_supply_variation_id') ?: null);
        $items = $supply->manufacturingComponents()
            ->where('output_supply_variation_id', $outputVariation->id)
            ->with([
                'componentSupply.category',
                'componentSupply.subcategory',
                'componentSupplyVariation',
                'componentSupply.variations' => fn ($query) => $query->withSum(
                    ['reservations as reserved_stock' => fn ($reservations) => $reservations->where('status', 'active')],
                    'quantity'
                ),
            ])
            ->orderByDesc('id')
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
        $outputVariation = $this->resolveOutputVariation($supply, $request->validated('output_supply_variation_id'));
        $items = $service->updateComposition($supply, $outputVariation, $request->validated('items'), $request->user());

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
        $outputVariation = $this->resolveOutputVariation($supply, $request->validated('output_supply_variation_id'));
        $result = $service->manufacture(
            $supply,
            $outputVariation,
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
            'output_supply_variation_id' => $item->output_supply_variation_id,
            'component_supply_id' => $item->component_supply_id,
            'component_supply_variation_id' => $item->component_supply_variation_id,
            'quantity_per_unit' => $item->quantity_per_unit,
            'pieces' => $item->pieces ?? [],
            'component_supply' => $this->formatSupply($item->componentSupply),
            'component_supply_variation' => $this->formatVariation(
                $item->componentSupply->variations->firstWhere('id', $item->component_supply_variation_id)
                    ?? $item->componentSupplyVariation
            ),
        ];
    }

    private function resolveOutputVariation(Supply $supply, ?int $variationId): SupplyVariation
    {
        if ($variationId) {
            return $supply->variations()->where('status', 'active')->findOrFail($variationId);
        }

        return $supply->variations()->where('is_default', true)->firstOrFail();
    }

    private function formatVariation(?SupplyVariation $variation): ?array
    {
        if (! $variation) {
            return null;
        }

        $reservedStock = array_key_exists('reserved_stock', $variation->getAttributes())
            ? (float) $variation->reserved_stock
            : (float) $variation->reservations()->where('status', 'active')->sum('quantity');

        return [
            ...$variation->toArray(),
            'reserved_stock' => $reservedStock,
            'available_stock' => (float) $variation->current_stock - $reservedStock,
        ];
    }

    private function formatSupply(Supply $supply): array
    {
        $reservedStock = (float) StockReservation::query()
            ->where('supply_id', $supply->id)
            ->where('status', 'active')
            ->sum('quantity');

        $data = $supply->toArray();
        if ($supply->relationLoaded('variations')) {
            $data['variations'] = $supply->variations->map(fn (SupplyVariation $variation) => $this->formatVariation($variation));
        }

        return [
            ...$data,
            'thumbnail_url' => $supply->thumbnail_path
                ? Storage::disk('public')->url($supply->thumbnail_path)
                : null,
            'reserved_stock' => $reservedStock,
            'available_stock' => (float) $supply->current_stock - $reservedStock,
        ];
    }
}
