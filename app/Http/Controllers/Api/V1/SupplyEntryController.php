<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSupplyEntryRequest;
use App\Models\StockMovement;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\SupplyEntry;
use App\Models\SupplyVariation;
use App\Services\Stock\SupplyManufacturingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SupplyEntryController extends Controller
{
    public function store(StoreSupplyEntryRequest $request, Supply $supply, SupplyManufacturingService $manufacturingService): JsonResponse
    {
        abort_unless(
            StockSetting::current()->userCanManage($request->user()),
            403,
            'Você pode consultar o estoque, mas não possui permissão para alterá-lo.'
        );

        $validated = $request->validated();
        if ($request->user()?->role !== 'admin') {
            unset($validated['unit_cost']);
        }

        $result = DB::transaction(function () use ($request, $supply, $validated, $manufacturingService) {
            $lockedSupply = Supply::query()->lockForUpdate()->findOrFail($supply->id);
            abort_if($lockedSupply->status !== 'active', 422, 'Não é possível registrar entrada em um insumo inativo.');
            $variation = isset($validated['variation_id'])
                ? SupplyVariation::query()->where('supply_id', $lockedSupply->id)->where('status', 'active')->lockForUpdate()->findOrFail($validated['variation_id'])
                : null;
            if (! $variation) {
                abort_if($lockedSupply->variations()->where('status', 'active')->count() > 1, 422, 'Selecione a variação que receberá a entrada.');
                $variation = $lockedSupply->variations()->where('is_default', true)->lockForUpdate()->firstOrFail();
            }

            $quantity = (float) $validated['quantity'];
            if ($validated['consume_components'] ?? false) {
                $manufacturing = $manufacturingService->manufacture(
                    $lockedSupply,
                    $variation,
                    $quantity,
                    $validated['notes'] ?? null,
                    $request->user(),
                    'entry'
                );
                $movement = $manufacturing['movement'];
                $lockedSupply = $manufacturing['supply'];
            } else {
                $previousStock = (float) $variation->current_stock;
                $newStock = $previousStock + $quantity;
                $variation->update(['current_stock' => $newStock]);
                $lockedSupply->update(['current_stock' => $lockedSupply->variations()->sum('current_stock')]);

                $movement = StockMovement::query()->create([
                    'item_type' => 'supply',
                    'item_id' => $lockedSupply->id,
                    'supply_variation_id' => $variation->id,
                    'movement_type' => 'entry',
                    'quantity' => $quantity,
                    'previous_stock' => $previousStock,
                    'new_stock' => $newStock,
                    'note' => $validated['notes'] ?? null,
                    'user_id' => $request->user()?->id,
                ]);
            }

            $unitCost = isset($validated['unit_cost'])
                ? (float) $validated['unit_cost']
                : null;

            $entry = SupplyEntry::query()->create([
                ...collect($validated)->except(['quantity', 'unit_cost', 'variation_id', 'consume_components'])->all(),
                'supply_id' => $lockedSupply->id,
                'stock_movement_id' => $movement->id,
                'unit_cost' => $unitCost,
                'total_cost' => $unitCost === null ? null : round($unitCost * $quantity, 2),
            ]);

            $updatedSupply = $lockedSupply->fresh(['category', 'subcategory']);

            return [
                'supply' => [
                    ...$updatedSupply->toArray(),
                    'thumbnail_url' => $updatedSupply->thumbnail_path
                        ? Storage::disk('public')->url($updatedSupply->thumbnail_path)
                        : null,
                ],
                'movement' => $movement->load(['user', 'entry']),
                'entry' => $entry,
            ];
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Entrada de insumo registrada com sucesso.',
            'data' => $result,
        ], 201);
    }
}
