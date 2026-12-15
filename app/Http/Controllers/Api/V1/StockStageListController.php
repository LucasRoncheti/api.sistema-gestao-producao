<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\LogHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdjustStockStageListItemRequest;
use App\Http\Requests\StoreStockStageListItemRequest;
use App\Http\Requests\StoreStockStageListRequest;
use App\Models\StockMovement;
use App\Models\StockSetting;
use App\Models\StockStageList;
use App\Models\StockStageListItem;
use App\Models\Supply;
use App\Models\SupplyVariation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class StockStageListController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewStageStockLists');

        $query = StockStageList::query()
            ->with(['stage:id,stage_key,stage_name', 'items.supply:id,name,unit_measure,physical_type,physical_type_label,dimension_unit,sheet_height_cm,sheet_width_cm,status,deleted_at', 'items.variation:id,supply_id,name,unit_measure,current_stock,status'])
            ->orderBy('position')->orderBy('id');

        if ($request->user()?->role !== 'admin') {
            $stageId = StockSetting::current()->operatorStageId($request->user());
            $query->where('active', true)->where('stage_id', $stageId);
        }

        return response()->json(['status' => 'success', 'data' => $query->get()]);
    }

    public function store(StoreStockStageListRequest $request): JsonResponse
    {
        $list = StockStageList::query()->create([
            ...$request->validated(),
            'position' => (int) StockStageList::query()->where('stage_id', $request->integer('stage_id'))->max('position') + 1,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        LogHelper::log('create', null, "Criou o bloco de ajuste de estoque {$list->name} para a etapa {$list->stage_id}.");

        return response()->json(['status' => 'success', 'data' => $this->loadList($list)], 201);
    }

    public function update(StoreStockStageListRequest $request, StockStageList $stockStageList): JsonResponse
    {
        $stockStageList->update([...$request->validated(), 'updated_by' => $request->user()->id]);
        LogHelper::log('update', null, "Atualizou o bloco de ajuste de estoque {$stockStageList->name}.");

        return response()->json(['status' => 'success', 'data' => $this->loadList($stockStageList)]);
    }

    public function destroy(Request $request, StockStageList $stockStageList): JsonResponse
    {
        Gate::authorize('configureStock');
        $name = $stockStageList->name;
        $stockStageList->delete();
        LogHelper::log('cancel', null, "Excluiu o bloco de ajuste de estoque {$name}.");

        return response()->json(['status' => 'success', 'message' => 'Bloco excluído.']);
    }

    public function storeItem(StoreStockStageListItemRequest $request, StockStageList $stockStageList): JsonResponse
    {
        $item = $stockStageList->items()->create([
            ...$request->validated(),
            'position' => (int) $stockStageList->items()->max('position') + 1,
        ]);
        LogHelper::log('create', null, "Adicionou o insumo {$item->supply_id} ao bloco de estoque {$stockStageList->name}.");

        return response()->json(['status' => 'success', 'data' => $this->loadList($stockStageList)], 201);
    }

    public function destroyItem(Request $request, StockStageList $stockStageList, StockStageListItem $item): JsonResponse
    {
        Gate::authorize('configureStock');
        $item->delete();
        LogHelper::log('cancel', null, "Removeu um insumo do bloco de estoque {$stockStageList->name}.");

        return response()->json(['status' => 'success', 'data' => $this->loadList($stockStageList)]);
    }

    public function adjust(AdjustStockStageListItemRequest $request, StockStageList $stockStageList, StockStageListItem $item): JsonResponse
    {
        Gate::authorize('adjustStockFromStageList', $stockStageList);
        $data = $request->validated();

        $movement = DB::transaction(function () use ($request, $stockStageList, $item, $data) {
            $lockedList = StockStageList::query()->lockForUpdate()->findOrFail($stockStageList->id);
            Gate::authorize('adjustStockFromStageList', $lockedList);
            abort_unless($lockedList->active, 422, 'Este bloco de ajuste está inativo.');

            $lockedItem = StockStageListItem::query()
                ->where('stock_stage_list_id', $lockedList->id)
                ->lockForUpdate()
                ->findOrFail($item->id);
            $variation = SupplyVariation::query()
                ->where('supply_id', $lockedItem->supply_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->findOrFail($lockedItem->supply_variation_id);
            $supply = Supply::query()->where('status', 'active')->lockForUpdate()->findOrFail($lockedItem->supply_id);
            $previousStock = (float) $variation->current_stock;
            $inputQuantity = (float) $data['new_quantity'];
            $quantityUnit = $data['quantity_unit'] ?? 'stock_unit';
            $newStock = $inputQuantity;

            if ($supply->unit_measure === 'M2') {
                abort_unless($quantityUnit === 'linear_meter', 422, 'Informe o saldo deste insumo em metros lineares.');
                $squareMetersPerLinearMeter = (float) $supply->sheet_height_cm / 100;
                abort_unless($squareMetersPerLinearMeter > 0, 422, 'Cadastre a altura do insumo para ajustar por metro linear.');
                $newStock = round($inputQuantity * $squareMetersPerLinearMeter, 4);
            } else {
                abort_unless($quantityUnit === 'stock_unit', 422, 'Metro linear está disponível apenas para insumos controlados em M2.');
            }

            $variation->update(['current_stock' => $newStock]);
            $supply->update(['current_stock' => $supply->variations()->sum('current_stock')]);
            $collaborator = $request->attributes->get('collaborator');

            $movement = StockMovement::query()->create([
                'item_type' => 'supply',
                'item_id' => $supply->id,
                'supply_variation_id' => $variation->id,
                'movement_type' => 'correction',
                'quantity' => $newStock,
                'input_quantity' => $inputQuantity,
                'input_unit' => $quantityUnit,
                'previous_stock' => $previousStock,
                'new_stock' => $newStock,
                'note' => trim("Ajuste pela etapa {$lockedList->stage_id}, bloco {$lockedList->name}. ".($quantityUnit === 'linear_meter' ? "Saldo informado: {$inputQuantity} m lineares ({$newStock} m²). " : '').($data['note'] ?? '')),
                'user_id' => $request->user()->id,
                'collaborator_id' => $collaborator?->id,
                'collaborator_name' => $collaborator?->name,
                'stock_stage_list_id' => $lockedList->id,
                'stock_stage_list_item_id' => $lockedItem->id,
            ]);

            return $movement;
        });

        return response()->json(['status' => 'success', 'data' => $movement->load(['user', 'collaborator'])]);
    }

    private function loadList(StockStageList $list): StockStageList
    {
        return $list->fresh(['stage:id,stage_key,stage_name', 'items.supply:id,name,unit_measure,physical_type,physical_type_label,dimension_unit,sheet_height_cm,sheet_width_cm,status,deleted_at', 'items.variation:id,supply_id,name,unit_measure,current_stock,status']);
    }
}
