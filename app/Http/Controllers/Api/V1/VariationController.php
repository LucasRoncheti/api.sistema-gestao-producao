<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\LogHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProductVariationStatusRequest;
use App\Models\ProductVariation;
use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\SupplyVariation;
use App\Services\Stock\StockManufacturingQuantityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class VariationController extends Controller
{
    public function supplyIndex(Supply $supply, StockManufacturingQuantityService $manufacturingService): JsonResponse
    {
        $variations = $supply->variations()
            ->withSum(['reservations as reserved_stock' => fn ($query) => $query->where('status', 'active')], 'quantity')
            ->orderByDesc('is_default')->orderBy('name')->get();
        $manufacturing = $manufacturingService->supplyVariationQuantities($variations->pluck('id')->all());

        return response()->json(['status' => 'success', 'data' => $variations->map(fn ($variation) => $this->supplyData($variation, $manufacturing[$variation->id] ?? 0))]);
    }

    public function supplyStore(Request $request, Supply $supply): JsonResponse
    {
        $data = $this->validateSupply($request, $supply);
        $variation = DB::transaction(function () use ($data, $supply) {
            if ($data['is_default'] ?? false) {
                $supply->variations()->update(['is_default' => false]);
            }

            return $supply->variations()->create($data);
        });
        $this->syncSupplyTotal($supply);
        LogHelper::log('create', null, "Criou a variação {$variation->name} do insumo {$supply->name}.");

        return response()->json(['status' => 'success', 'message' => 'Variação criada.', 'data' => $this->supplyData($variation)], 201);
    }

    public function supplyUpdate(Request $request, Supply $supply, SupplyVariation $variation): JsonResponse
    {
        abort_unless($variation->supply_id === $supply->id, 404);
        $data = $this->validateSupply($request, $supply, $variation);
        DB::transaction(function () use ($data, $supply, $variation) {
            if ($data['is_default'] ?? false) {
                $supply->variations()->whereKeyNot($variation->id)->update(['is_default' => false]);
            }
            $variation->update($data);
        });
        $this->syncSupplyTotal($supply);
        LogHelper::log('update', null, "Editou a variação {$variation->name} do insumo {$supply->name}.");

        return response()->json(['status' => 'success', 'message' => 'Variação atualizada.', 'data' => $this->supplyData($variation->refresh())]);
    }

    public function productIndex(ProdutoVhsys $produto): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $produto->variations()->withCount('compositions')->orderByDesc('is_default')->orderBy('name')->get()->map(fn ($variation) => $this->productData($variation))]);
    }

    public function productStore(Request $request, ProdutoVhsys $produto): JsonResponse
    {
        $data = $this->validateProduct($request, $produto);
        $variation = $produto->variations()->create($data);
        LogHelper::log('create', null, "Criou a variação {$variation->name} do produto {$produto->nome}.");

        return response()->json(['status' => 'success', 'message' => 'Variação criada.', 'data' => $this->productData($variation)], 201);
    }

    public function productUpdate(Request $request, ProdutoVhsys $produto, ProductVariation $variation): JsonResponse
    {
        abort_unless($variation->product_id === $produto->id, 404);
        $variation->update($this->validateProduct($request, $produto, $variation));
        LogHelper::log('update', null, "Editou a variação {$variation->name} do produto {$produto->nome}.");

        return response()->json(['status' => 'success', 'message' => 'Variação atualizada.', 'data' => $this->productData($variation->refresh())]);
    }

    public function productStatus(UpdateProductVariationStatusRequest $request, ProdutoVhsys $produto, ProductVariation $variation): JsonResponse
    {
        abort_unless($variation->product_id === $produto->id, 404);
        DB::transaction(function () use ($request, $produto, $variation) {
            $variation->update($request->validated());
            LogHelper::log('update', null, "Alterou o status da variação {$variation->name} do produto {$produto->nome} para {$variation->status}.");
        });

        return response()->json(['status' => 'success', 'data' => $this->productData($variation->refresh())]);
    }

    public function productClone(Request $request, ProdutoVhsys $produto, ProductVariation $variation): JsonResponse
    {
        abort_unless($variation->product_id === $produto->id, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', Rule::unique('product_variations')->where('product_id', $produto->id)], 'sku' => ['nullable', 'string', 'max:120']]);
        $clone = DB::transaction(function () use ($variation, $data) {
            $clone = $variation->replicate(['name', 'sku', 'is_default']);
            $clone->fill([...$data, 'is_default' => false])->save();
            foreach ($variation->compositions as $composition) {
                $clone->compositions()->create($composition->only(['product_id', 'supply_id', 'supply_variation_id', 'quantity', 'piece_quantity', 'height_cm', 'width_cm', 'pieces']));
            }

            return $clone;
        });

        return response()->json(['status' => 'success', 'message' => 'Variação e composição clonadas.', 'data' => $this->productData($clone)], 201);
    }

    public function productDestroy(ProdutoVhsys $produto, ProductVariation $variation): JsonResponse
    {
        abort_unless($variation->product_id === $produto->id, 404);
        DB::transaction(function () use ($variation, $produto) {
            $variation = ProductVariation::query()->lockForUpdate()->findOrFail($variation->id);
            abort_if($variation->is_default, 422, 'A variação padrão não pode ser apagada.');
            abort_if((float) $variation->current_stock !== 0.0, 422, 'Esta variação possui saldo em estoque. Zere o saldo antes de apagar ou desative a variação.');
            $hasHistory = DB::table('production_product_variations')->where('product_variation_id', $variation->id)->exists()
                || DB::table('stock_reservations')->where('product_variation_id', $variation->id)->exists()
                || DB::table('stock_movements')->where('product_variation_id', $variation->id)->exists()
                || DB::table('products')->where('external_additional_info->product_variation_id', $variation->id)->exists();
            abort_if($hasHistory, 422, 'Esta variação possui vínculos com produção ou histórico de estoque. Desative a variação para preservar os registros.');
            $name = $variation->name;
            $variation->delete();
            LogHelper::log('cancel', null, "Apagou a variação {$name} e sua composição do produto {$produto->nome}.");
        });

        return response()->json(['status' => 'success', 'message' => 'Variação apagada.']);
    }

    public function cloneComposition(Request $request, ProdutoVhsys $produto, ProductVariation $variation): JsonResponse
    {
        abort_unless($variation->product_id === $produto->id, 404);
        $data = $request->validate(['source_variation_id' => ['required', 'integer', Rule::exists('product_variations', 'id')->where('product_id', $produto->id)]]);
        $source = ProductVariation::query()->with('compositions')->findOrFail($data['source_variation_id']);
        DB::transaction(function () use ($variation, $source) {
            $variation->compositions()->delete();
            foreach ($source->compositions as $composition) {
                $variation->compositions()->create($composition->only(['product_id', 'supply_id', 'supply_variation_id', 'quantity', 'piece_quantity', 'height_cm', 'width_cm', 'pieces']));
            }
        });

        return response()->json(['status' => 'success', 'message' => 'Composição copiada.']);
    }

    private function validateSupply(Request $request, Supply $supply, ?SupplyVariation $variation = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('supply_variations')->where('supply_id', $supply->id)->ignore($variation?->id)],
            'sku' => ['nullable', 'string', 'max:120'], 'unit_measure' => ['required', 'string', 'max:30'],
            'attributes' => ['nullable', 'array', 'max:30'], 'attributes.*.name' => ['required', 'string', 'max:80'], 'attributes.*.value' => ['required', 'string', 'max:160'],
            'current_stock' => ['required', 'numeric'], 'minimum_stock' => ['required', 'numeric', 'min:0'],
            'status' => ['required', Rule::in(['active', 'inactive'])], 'notes' => ['nullable', 'string', 'max:2000'], 'is_default' => ['sometimes', 'boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);
        if ($request->hasFile('image')) {
            $data['thumbnail_path'] = $request->file('image')->store('stock/supply-variations', 'public');
        }
        unset($data['image']);

        return $data;
    }

    private function validateProduct(Request $request, ProdutoVhsys $produto, ?ProductVariation $variation = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('product_variations')->where('product_id', $produto->id)->ignore($variation?->id)],
            'sku' => ['nullable', 'string', 'max:120'], 'attributes' => ['nullable', 'array', 'max:30'],
            'attributes.*.name' => ['required', 'string', 'max:80'], 'attributes.*.value' => ['required', 'string', 'max:160'],
            'status' => ['required', Rule::in(['active', 'inactive'])], 'notes' => ['nullable', 'string', 'max:2000'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);
        if ($request->hasFile('image')) {
            $data['thumbnail_path'] = $request->file('image')->store('stock/product-variations', 'public');
        }
        unset($data['image']);

        return $data;
    }

    private function syncSupplyTotal(Supply $supply): void
    {
        $supply->update(['current_stock' => $supply->variations()->sum('current_stock')]);
    }

    private function supplyData(SupplyVariation $variation, float $manufacturingQuantity = 0): array
    {
        $reservedStock = (float) ($variation->reserved_stock ?? 0);

        return [...$variation->toArray(), 'reserved_stock' => $reservedStock, 'available_stock' => (float) $variation->current_stock - $reservedStock, 'manufacturing_quantity' => $manufacturingQuantity, 'thumbnail_url' => $variation->thumbnail_path ? Storage::disk('public')->url($variation->thumbnail_path) : null];
    }

    private function productData(ProductVariation $variation): array
    {
        return [...$variation->toArray(), 'thumbnail_url' => $variation->thumbnail_path ? Storage::disk('public')->url($variation->thumbnail_path) : null];
    }
}
