<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Logs;
use App\Models\ProductSupplyComposition;
use App\Models\ProductVariation;
use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\SupplyVariation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProductSupplyCompositionController extends Controller
{
    public function index(Request $request, ProdutoVhsys $produto): JsonResponse
    {
        $variation = $this->variation($produto, $request->integer('product_variation_id'));

        return response()->json(['status' => 'success', 'product_variation_id' => $variation->id, 'data' => $variation->compositions()
            ->with(['supply.category', 'supply.variations', 'supplyVariation'])->orderByDesc('id')->get()->map(fn ($item) => $this->format($item))]);
    }

    public function update(Request $request, ProdutoVhsys $produto): JsonResponse
    {
        $validated = $request->validate([
            'product_variation_id' => ['nullable', 'integer', Rule::exists('product_variations', 'id')->where('product_id', $produto->id)],
            'remove_from_all_supply_ids' => ['sometimes', 'array', 'max:500'],
            'remove_from_all_supply_ids.*' => ['required', 'integer', 'distinct', 'exists:supplies,id'],
            'items' => ['present', 'array', 'max:500'],
            'items.*.supply_id' => ['required', 'integer', 'distinct', Rule::exists('supplies', 'id')->where('status', 'active')],
            'items.*.supply_variation_id' => ['nullable', 'integer', 'distinct', Rule::exists('supply_variations', 'id')->where('status', 'active')],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'items.*.piece_quantity' => ['nullable', 'numeric', 'gt:0', 'decimal:0,4'],
            'items.*.height_cm' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.width_cm' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.pieces' => ['nullable', 'array', 'max:100'],
            'items.*.pieces.*.height_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.pieces.*.width_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.pieces.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'items.*.share_with_all_variations' => ['sometimes', 'boolean'],
            'items.*.use_same_values' => ['sometimes', 'boolean'],
            'items.*.shared_values' => ['nullable', 'array', 'max:100'],
            'items.*.shared_values.*.target_variation_id' => ['required', 'integer', 'distinct', Rule::exists('product_variations', 'id')->where('product_id', $produto->id)],
            'items.*.shared_values.*.supply_variation_id' => ['nullable', 'integer', Rule::exists('supply_variations', 'id')->where('status', 'active')],
            'items.*.shared_values.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'items.*.shared_values.*.pieces' => ['nullable', 'array', 'max:100'],
            'items.*.shared_values.*.pieces.*.height_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.shared_values.*.pieces.*.width_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.shared_values.*.pieces.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
        ]);
        $variation = $this->variation($produto, (int) ($validated['product_variation_id'] ?? 0));

        $ids = collect($validated['items'])->pluck('supply_id')->map(fn ($id) => (int) $id)->all();
        $removeFromAllIds = array_map('intval', $validated['remove_from_all_supply_ids'] ?? []);
        abort_if(array_intersect($ids, $removeFromAllIds) !== [], 422, 'Um insumo não pode ser incluído e removido de todas as variações ao mesmo tempo.');
        $activeCount = Supply::query()->whereIn('id', $ids)->where('status', 'active')->count();
        abort_if($activeCount !== count($ids), 422, 'Um ou mais insumos nao existem ou estao inativos.');
        $supplies = Supply::query()->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($validated['items'] as &$item) {
            $supply = $supplies->get((int) $item['supply_id']);
            $item = $this->normalizeItem($supply, $item);

            if (($item['share_with_all_variations'] ?? false) && ! ($item['use_same_values'] ?? true)) {
                $activeTargetIds = $produto->variations()->where('status', 'active')->whereKeyNot($variation->id)->pluck('id')->map(fn ($id) => (int) $id);
                $sharedValues = collect($item['shared_values'] ?? [])->keyBy('target_variation_id');
                abort_if($activeTargetIds->diff($sharedValues->keys()->map(fn ($id) => (int) $id))->isNotEmpty(), 422, 'Informe os valores deste insumo para todas as variações ativas do produto.');
                $item['shared_values'] = $sharedValues->map(function (array $sharedValue) use ($supply, $item) {
                    return [
                        'target_variation_id' => (int) $sharedValue['target_variation_id'],
                        ...$this->normalizeItem($supply, [...$item, ...$sharedValue, 'shared_values' => []]),
                    ];
                })->values()->all();
            }
        }
        unset($item);

        DB::transaction(function () use ($produto, $variation, $validated, $removeFromAllIds) {
            if ($removeFromAllIds !== []) {
                ProductSupplyComposition::query()->where('product_id', $produto->id)
                    ->whereIn('supply_id', $removeFromAllIds)->delete();
            }
            $variation->compositions()->delete();
            foreach (array_reverse($validated['items']) as $item) {
                $variation->compositions()->create([
                    'product_id' => $produto->id,
                    'supply_id' => (int) $item['supply_id'],
                    'supply_variation_id' => (int) $item['supply_variation_id'],
                    'quantity' => $item['quantity'],
                    'piece_quantity' => $item['piece_quantity'] ?? 1,
                    'height_cm' => $item['height_cm'] ?? null,
                    'width_cm' => $item['width_cm'] ?? null,
                    'pieces' => $item['pieces'] ?? null,
                ]);

                if ($item['share_with_all_variations'] ?? false) {
                    $sharedValues = collect($item['shared_values'] ?? [])->keyBy('target_variation_id');
                    $targets = $produto->variations()->where('status', 'active')->whereKeyNot($variation->id)->get();
                    foreach ($targets as $target) {
                        $shared = ($item['use_same_values'] ?? true)
                            ? $item
                            : $sharedValues->get($target->id);
                        $target->compositions()->updateOrCreate(
                            ['supply_id' => (int) $item['supply_id']],
                            [
                                'product_id' => $produto->id,
                                'supply_variation_id' => (int) $shared['supply_variation_id'],
                                'quantity' => $shared['quantity'],
                                'piece_quantity' => $shared['piece_quantity'] ?? 1,
                                'height_cm' => $shared['height_cm'] ?? null,
                                'width_cm' => $shared['width_cm'] ?? null,
                                'pieces' => $shared['pieces'] ?? null,
                            ]
                        );
                    }
                }
            }

            $user = request()->user();
            Logs::query()->create([
                'type' => 'update',
                'user' => $user?->name ?? 'Desconhecido',
                'user_id' => $user?->id,
                'message' => sprintf('Composicao do produto VHSYS #%d atualizada: %d insumo(s). Removidos de todas as variações: %d insumo(s).', $produto->id_vhsys, count($validated['items']), count($removeFromAllIds)),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Composicao de insumos salva com sucesso.',
            'data' => $variation->compositions()->with(['supply.category', 'supply.variations', 'supplyVariation'])->orderByDesc('id')->get()->map(fn ($item) => $this->format($item)),
        ]);
    }

    public function clone(Request $request, ProdutoVhsys $produto): JsonResponse
    {
        $data = $request->validate(['source_product_id' => ['required', 'integer', 'exists:produtos_vhsys,id_vhsys']]);
        $source = ProdutoVhsys::query()->where('id_vhsys', $data['source_product_id'])->firstOrFail();
        abort_if($source->id_vhsys === $produto->id_vhsys, 422, 'O produto de origem deve ser diferente do produto atual.');
        DB::transaction(function () use ($produto, $source) {
            $targetVariation = $produto->variations()->where('is_default', true)->firstOrFail();
            $sourceVariation = $source->variations()->where('is_default', true)->firstOrFail();
            $targetVariation->compositions()->delete();
            foreach ($sourceVariation->compositions as $item) {
                $targetVariation->compositions()->create(['product_id' => $produto->id, ...$item->only(['supply_id', 'supply_variation_id', 'quantity', 'piece_quantity', 'height_cm', 'width_cm', 'pieces'])]);
            }
        });

        $targetVariation = $produto->variations()->where('is_default', true)->firstOrFail();

        return response()->json(['status' => 'success', 'message' => 'Composição clonada com sucesso.', 'data' => $targetVariation->compositions()->with(['supply.category', 'supplyVariation'])->orderByDesc('id')->get()->map(fn ($item) => $this->format($item))]);
    }

    private function format(ProductSupplyComposition $item): array
    {
        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'supply_id' => $item->supply_id,
            'product_variation_id' => $item->product_variation_id,
            'supply_variation_id' => $item->supply_variation_id,
            'quantity' => $item->quantity,
            'piece_quantity' => $item->piece_quantity,
            'height_cm' => $item->height_cm,
            'width_cm' => $item->width_cm,
            'pieces' => $item->pieces ?: ($item->height_cm && $item->width_cm ? [[
                'height_cm' => (float) $item->height_cm,
                'width_cm' => (float) $item->width_cm,
                'quantity' => (float) ($item->piece_quantity ?: 1),
            ]] : []),
            'supply' => [
                ...$item->supply->toArray(),
                'thumbnail_url' => $item->supply->thumbnail_path ? Storage::disk('public')->url($item->supply->thumbnail_path) : null,
            ],
            'supply_variation' => $item->supplyVariation,
        ];
    }

    private function normalizeItem(Supply $supply, array $item): array
    {
        if (empty($item['supply_variation_id'])) {
            abort_if($supply->variations()->where('status', 'active')->count() > 1, 422, "Selecione uma variação para o insumo {$supply->name}.");
            $item['supply_variation_id'] = $supply->variations()->where('is_default', true)->value('id');
        }
        abort_unless(SupplyVariation::query()->whereKey($item['supply_variation_id'])->where('supply_id', $supply->id)->where('status', 'active')->exists(), 422, 'A variação selecionada não pertence ao insumo informado.');

        if ($supply->unit_measure === 'M2' && ! empty($item['pieces'])) {
            $item['pieces'] = collect($item['pieces'])->map(fn ($piece) => [
                'height_cm' => (float) $piece['height_cm'],
                'width_cm' => (float) $piece['width_cm'],
                'quantity' => (float) $piece['quantity'],
            ])->values()->all();
            $item['quantity'] = round(collect($item['pieces'])->sum(
                fn ($piece) => ($piece['height_cm'] * $piece['width_cm']) / 10000 * $piece['quantity']
            ), 4);
            $item['piece_quantity'] = collect($item['pieces'])->sum('quantity');
            $item['height_cm'] = count($item['pieces']) === 1 ? $item['pieces'][0]['height_cm'] : null;
            $item['width_cm'] = count($item['pieces']) === 1 ? $item['pieces'][0]['width_cm'] : null;
        } elseif ($supply->unit_measure === 'M2' && isset($item['height_cm'], $item['width_cm'])) {
            $item['quantity'] = round(((float) $item['height_cm'] * (float) $item['width_cm']) / 10000 * (float) ($item['piece_quantity'] ?? 1), 4);
        }

        return $item;
    }

    private function variation(ProdutoVhsys $produto, int $variationId): ProductVariation
    {
        $query = $produto->variations();

        return $variationId > 0
            ? $query->findOrFail($variationId)
            : $query->where('is_default', true)->firstOrFail();
    }
}
